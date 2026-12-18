<?php

namespace App\Services\Storage;

use App\Data\KubectlResult;
use App\Enums\StorageDriver;
use App\Services\Databases\LoginOwner;
use App\Services\Databases\LoginResult;
use App\Services\Kubectl;
use App\Services\PlexService;
use Illuminate\Support\Sleep;

/**
 * Per-app S3 keys on the Commons, so an app can reach its own bucket and no one else's
 * (the shared plex-admin key stays with the Commons tools). Same rules as database logins
 * (ADR 0052): one owner, the keys only in Secrets, and every change ends with a real request.
 *
 * The owner is the `plex-s3-keys` Secret next to the storage backend, holding
 * `<bucket>.access` and `<bucket>.secret`, plus `<bucket>.buckets` listing any further buckets
 * the same key may use (one per line) for an app with several. A re-run reuses what is there.
 *   - Garage imports the key and allows it on the bucket, live.
 *   - SeaweedFS builds its identities from that Secret when it starts, so a new key takes
 *     effect after one restart. It restarts only when the check shows the key isn't loaded.
 */
final class StorageLogins
{
    public const OWNER_SECRET = 'plex-s3-keys';

    /** Signs the check request. curl has done SigV4 since 7.75. */
    public const CHECK_IMAGE = 'curlimages/curl:8.24.0';

    public function __construct(private readonly PlexService $plex) {}

    /** Create or repair an app's key, deliver it, and prove it works. Safe to run any number of times. */
    public function ensure(StorageLogin $login): LoginResult
    {
        $kube = $this->kube();

        // A SeaweedFS from an older build is updated in place: its files stay on its volume, and other
        // apps lose S3 for the few seconds it restarts, as when a bucket is made public.
        if ($login->driver === StorageDriver::SEAWEEDFS
            && (! $this->seaweedReadsKeys() || ($login->extraBuckets !== [] && ! $this->seaweedReadsBucketLists()))) {
            $updated = $this->plex->reapplyService('seaweedfs');
            if ($updated !== null) {
                return LoginResult::failed(LoginOwner::CLUSTER, 'owner', "This server's shared storage couldn't be updated for per-app keys: {$updated}", 'larakube plex:update --service=seaweedfs, then install again.');
            }
        }

        $keys = $this->ownerKeys($login->bucket);
        if ($keys === null) {
            $keys = ['access' => 'GK'.bin2hex(random_bytes(12)), 'secret' => bin2hex(random_bytes(32))];
            if (! $this->saveOwnerKeys($login->bucket, $keys)) {
                return LoginResult::failed(LoginOwner::CLUSTER, 'owner', 'Could not save the key in '.PlexService::NAMESPACE.'/'.self::OWNER_SECRET.'.');
            }
        }

        if (! $this->saveBucketList($login)) {
            return LoginResult::failed(LoginOwner::CLUSTER, 'owner', 'Could not save the key\'s buckets in '.PlexService::NAMESPACE.'/'.self::OWNER_SECRET.'.');
        }

        if ($login->driver === StorageDriver::GARAGE && ($failed = $this->grantOnGarage($login, $keys)) !== null) {
            return $failed;
        }

        $kube->apply((string) json_encode(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => $login->namespace]]));
        if (! $kube->putSecret($login->namespace, $login->secret, [
            'AWS_ACCESS_KEY_ID' => $keys['access'],
            'AWS_SECRET_ACCESS_KEY' => $keys['secret'],
        ], ['app.kubernetes.io/managed-by' => 'larakube'])->ok) {
            return LoginResult::failed(LoginOwner::CLUSTER, 'deliver', "Could not write {$login->namespace}/{$login->secret}.");
        }

        if ($this->canReach($login, $keys)) {
            return LoginResult::ok(LoginOwner::CLUSTER);
        }

        // SeaweedFS reads identities only at start: load the new key with one restart.
        if ($login->driver === StorageDriver::SEAWEEDFS) {
            $kube->rolloutRestart(PlexService::NAMESPACE, 'seaweedfs');
            $ready = $kube->rolloutStatus(PlexService::NAMESPACE, 'seaweedfs', 240);
            if (! $ready->ok) {
                return LoginResult::failed(LoginOwner::CLUSTER, 'grant', 'SeaweedFS did not come back after loading the new key: '.$this->lastLine($ready->error.$ready->output), $this->fix());
            }

            // Ready isn't answering: the S3 port opens a few seconds after the pod reports ready.
            for ($attempt = 0; $attempt < 6; $attempt++) {
                if ($this->canReach($login, $keys)) {
                    return LoginResult::ok(LoginOwner::CLUSTER);
                }

                Sleep::sleep(5);
            }
        }

        $buckets = implode("', '", $login->buckets());

        return LoginResult::failed(LoginOwner::CLUSTER, 'check', "The key in {$login->namespace}/{$login->secret} can't list the bucket(s) '{$buckets}'.", $this->fix());
    }

    /** Remove an app's key from the backend and the owner Secret. Safe to run when it's already gone. */
    public function revoke(StorageDriver $driver, string $bucket): void
    {
        $keys = $this->ownerKeys($bucket);
        if ($keys === null) {
            return;
        }

        if ($driver === StorageDriver::GARAGE) {
            $this->garage(['key', 'delete', '--yes', $keys['access']]);
        }

        $this->kube()->patchSecret(PlexService::NAMESPACE, self::OWNER_SECRET, ["{$bucket}.access" => null, "{$bucket}.secret" => null, "{$bucket}.buckets" => null]);

        if ($driver === StorageDriver::SEAWEEDFS) {
            $this->kube()->rolloutRestart(PlexService::NAMESPACE, 'seaweedfs');
        }
    }

    /** Whether the running SeaweedFS's identity builder reads `<bucket>.buckets`, for keys with several buckets. */
    public function seaweedReadsBucketLists(): bool
    {
        $args = $this->kube()->raw(['get', 'deploy', 'seaweedfs', '-n', PlexService::NAMESPACE, '-o', 'jsonpath={.spec.template.spec.initContainers[*].args}'])->output;

        return str_contains($args, '.buckets');
    }

    /** Whether the running SeaweedFS mounts the owner Secret it builds identities from. */
    public function seaweedReadsKeys(): bool
    {
        $volumes = $this->kube()->raw(['get', 'deploy', 'seaweedfs', '-n', PlexService::NAMESPACE, '-o', 'jsonpath={.spec.template.spec.volumes[*].secret.secretName}'])->output;

        return in_array(self::OWNER_SECRET, preg_split('/\s+/', trim($volumes)) ?: [], true);
    }

    /** @param  array{access: string, secret: string}  $keys */
    private function grantOnGarage(StorageLogin $login, array $keys): ?LoginResult
    {
        if (! $this->garage(['key', 'info', $keys['access']])->ok) {
            $import = $this->garage(['key', 'import', '--yes', '-n', $login->bucket, $keys['access'], $keys['secret']]);
            if (! $import->ok) {
                return LoginResult::failed(LoginOwner::CLUSTER, 'grant', 'Garage refused the key: '.$this->lastLine($import->error.$import->output), $this->fix());
            }
        }

        foreach ($login->buckets() as $bucket) {
            $allow = $this->garage(['bucket', 'allow', '--read', '--write', $bucket, '--key', $keys['access']]);
            if (! $allow->ok) {
                return LoginResult::failed(LoginOwner::CLUSTER, 'grant', "Garage didn't allow the key on '{$bucket}': ".$this->lastLine($allow->error.$allow->output), $this->fix());
            }
        }

        return null;
    }

    /**
     * A signed listing of each of the key's buckets from one one-shot pod, with the keys on stdin
     * so they never appear in the pod spec.
     *
     * @param  array{access: string, secret: string}  $keys
     */
    private function canReach(StorageLogin $login, array $keys): bool
    {
        $base = 'http://'.$login->driver->commonsServiceName().'.'.PlexService::NAMESPACE.'.svc.cluster.local:'.$login->driver->port().'/';
        $urls = array_map(fn (string $bucket): string => $base.$bucket.'?list-type=2&max-keys=1', $login->buckets());
        $script = 'IFS= read -r KEY; IFS= read -r SECRET; for URL in "$@"; do curl -fsS -o /dev/null --aws-sigv4 "aws:amz:us-east-1:s3" --user "$KEY:$SECRET" "$URL" || exit 1; done';

        return $this->kube()->raw([
            'run', 's3-check-'.bin2hex(random_bytes(3)), '-n', PlexService::NAMESPACE,
            '--rm', '-i', '--restart=Never', '--quiet', '--image='.self::CHECK_IMAGE,
            '--command', '--', 'sh', '-c', $script, 'sh', ...$urls,
        ], $keys['access']."\n".$keys['secret']."\n", 180)->ok;
    }

    /** @return array{access: string, secret: string}|null */
    private function ownerKeys(string $bucket): ?array
    {
        $kube = $this->kube();
        $access = $kube->secretValue(PlexService::NAMESPACE, self::OWNER_SECRET, "{$bucket}.access");
        $secret = $kube->secretValue(PlexService::NAMESPACE, self::OWNER_SECRET, "{$bucket}.secret");

        return $access && $secret ? ['access' => $access, 'secret' => $secret] : null;
    }

    /** @param  array{access: string, secret: string}  $keys */
    private function saveOwnerKeys(string $bucket, array $keys): bool
    {
        $values = ["{$bucket}.access" => $keys['access'], "{$bucket}.secret" => $keys['secret']];
        $kube = $this->kube();

        return $kube->patchSecret(PlexService::NAMESPACE, self::OWNER_SECRET, $values)->ok
            || $kube->putSecret(PlexService::NAMESPACE, self::OWNER_SECRET, $values, ['app.kubernetes.io/managed-by' => 'larakube'])->ok;
    }

    /** Record the further buckets this key may use, or clear the list when there are none. */
    private function saveBucketList(StorageLogin $login): bool
    {
        $list = $login->extraBuckets === [] ? null : implode("\n", $login->extraBuckets);
        $kube = $this->kube();

        if ($list === null && $kube->secretValue(PlexService::NAMESPACE, self::OWNER_SECRET, "{$login->bucket}.buckets") === null) {
            return true;
        }

        return $kube->patchSecret(PlexService::NAMESPACE, self::OWNER_SECRET, ["{$login->bucket}.buckets" => $list])->ok;
    }

    /** @param  list<string>  $args */
    private function garage(array $args): KubectlResult
    {
        return $this->kube()->exec(PlexService::NAMESPACE, 'deploy/garage', ['/garage', ...$args], timeoutSeconds: 60);
    }

    private function fix(): string
    {
        return 'Run the command that set up this bucket again (larakube plex:join for a project).';
    }

    private function kube(): Kubectl
    {
        return Kubectl::fromPrefix($this->plex->kubectl());
    }

    private function lastLine(string $text): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));

        return $lines === [] ? 'no reason was given' : (string) end($lines);
    }
}
