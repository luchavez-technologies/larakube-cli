<?php

namespace App\Traits;

use App\Apps\Commons\CommonsClaims;
use App\Apps\InstalledApp;
use App\Apps\InstalledDataApps;
use App\Enums\ClusterTool;
use App\Enums\DatabaseDriver;
use App\Http\Integrations\Cloudflare\CloudflareConnector;
use App\Http\Integrations\Cloudflare\Requests\CreateR2BucketRequest;
use App\Services\Kubectl;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Process;
use LaraKube\AppSchema\AppSpec;
use RuntimeException;

/**
 * Backup inventory and off-site destination config.
 *
 * The volume inventory is discovered live from every `larakube-*` namespace's
 * Deployments, resolved back to a ClusterTool + component via
 * ClusterTool::forDeployment() (see backupVolumeTargets()) — the same
 * "read live rather than hardcoded" discipline backupDatabases() already
 * uses, so a newly installed tool is covered without a code change instead
 * of silently not being backed up. What used to be a hardcoded allow-list
 * comment (Prometheus/webmail/Synapse-bulk-media excluded) is now expressed
 * declaratively via each component's ClusterToolComponentData::$backupVolume
 * flag — see ClusterTool::components()'s own docblock for exactly which
 * components opt in and why.
 *
 * The destination is any S3-compatible endpoint (Cloudflare R2, Backblaze B2,
 * DigitalOcean Spaces, AWS). It must NOT be the cluster's own SeaweedFS — that lives on the
 * same block device as everything it would be backing up, so a disk or droplet
 * loss takes the data and the backups together. See
 * docs/decisions/0010-backup-strategy.md.
 */
trait InteractsWithBackup
{
    use ReadsClusterSecrets;

    /** On a rented space's namespace: its renter backs it up, so the server-wide backup doesn't. */
    public const string RENTER_BACKED_UP_LABEL = 'larakube.app/backed-up-by';

    /** Where the destination config Secret lives. */
    protected function backupNamespace(): string
    {
        return 'larakube-shared';
    }

    /**
     * Volumes whose contents cannot be rebuilt from anything else, discovered
     * live: every Deployment across every `larakube-*` namespace that
     * ClusterTool::forDeployment() resolves to a component with
     * backupVolume: true. Excluded — by that component simply not opting in,
     * not by omission from a hardcoded list — on purpose:
     *   - the Prometheus PVC — metrics history, ~1.1G, rebuildable by waiting
     *     (not a ClusterTool component at all, so forDeployment() never
     *     matches it — nothing to opt out of)
     *   - Synapse's media_store and site-packages — media is mirrored to
     *     object storage and pip re-installs on every pod start; only the
     *     59-byte signing key matters (CHAT's synapse component's
     *     backupPath is scoped to that one file, not the whole /data mount)
     *
     * @return array<int, array{name: string, namespace: string, deployment: string, container: string, paths: list<string>, kind?: strin, sqlite?: list<string>, claim?: string, mountPath?: string, subPath?: string, selector?: string}>
     */
    protected function backupVolumeTargets(string $kubectl): array
    {
        $skip = $this->renterBackedUpNamespaces($kubectl);
        if ($skip !== []) {
            return array_values(array_filter($this->allBackupVolumeTargets($kubectl), fn (array $t): bool => ! in_array($t['namespace'], $skip, true)));
        }

        return $this->allBackupVolumeTargets($kubectl);
    }

    /**
     * The volumes installed app packages list under `backup: volumes:`, guest spaces included.
     *
     * Each entry names a claim; the claim is found on the live workload, so the archive is taken
     * from whichever container really mounts it, at the paths the package lists (or the whole
     * mount when it lists none). `backup: volumes:` also sets each volume's size, so an entry
     * marked `rebuildable: true` (metrics, logs, caches) is sized but not backed up. With
     * $withMount, every target found running also names its claim, mount path and subPath.
     *
     * @return list<array{name: string, namespace: string, deployment: string, container: string, paths: list<string>, kind: string, sqlite?: list<string>, claim?: string, mountPath?: string, subPath?: string, selector?: string}>
     */
    protected function dataAppVolumeTargets(string $kubectl, bool $withMount = false): array
    {
        $targets = [];

        foreach ($this->installedDataAppsForBackup($kubectl) as $app) {
            $spec = $app->appSpec();
            if ($spec === null) {
                continue;
            }

            foreach ((array) ($spec->backup['volumes'] ?? []) as $volume) {
                if (! is_array($volume) || ($volume['rebuildable'] ?? false) === true) {
                    continue;
                }

                $claimKey = (string) ($volume['claim'] ?? '');
                if ($claimKey === '') {
                    continue;
                }

                $component = (string) ($volume['component'] ?? '');
                $pvc = $spec->tokenName($claimKey, $app->instance());
                $workload = $spec->resourceStem($app->instance(), $component !== '' ? $component : null);
                $declared = array_values(array_filter(
                    array_map('strval', (array) ($volume['paths'] ?? [])),
                    fn (string $path): bool => str_starts_with($path, '/'),
                ));

                $mount = $this->findClaimMount($kubectl, $app->namespace(), $workload, $pvc);

                if ($mount === null) {
                    // Not running as expected. Still listed, so the run names it as missing
                    // instead of quietly leaving it out of every backup.
                    $targets[] = [
                        'name' => $pvc,
                        'namespace' => $app->namespace(),
                        'deployment' => $workload,
                        'container' => $component !== '' ? $component : $spec->primaryComponentName(),
                        'paths' => $declared !== [] ? $declared : ['/data'],
                        'kind' => 'deploy',
                    ];

                    continue;
                }

                $root = rtrim($mount['mountPath'], '/');
                $paths = array_values(array_filter(
                    $declared,
                    fn (string $path): bool => $path === $root || str_starts_with($path, $root.'/'),
                ));

                // One `tar -C dirname` covers every path, so they must share a directory.
                if ($paths === [] || count(array_unique(array_map('dirname', $paths))) > 1) {
                    $paths = [$mount['mountPath']];
                }

                $target = [
                    'name' => $pvc,
                    'namespace' => $app->namespace(),
                    'deployment' => $workload,
                    'container' => $mount['container'],
                    'paths' => $paths,
                    'kind' => $mount['kind'],
                ];

                // Live SQLite databases are copied with SQLite's online backup in a helper pod
                // (SqliteSnapshot). A StatefulSet names its claim per pod, so it keeps plain tar.
                $databases = array_values(array_filter(
                    array_map('strval', (array) ($volume['sqlite'] ?? [])),
                    fn (string $db): bool => ! str_contains($db, '..')
                        && array_filter($paths, fn (string $p): bool => str_starts_with($db, rtrim($p, '/').'/')) !== [],
                ));
                if ($databases !== [] && $mount['kind'] === 'deploy' && $mount['selector'] !== '') {
                    $target += [
                        'sqlite' => $databases,
                        'claim' => $pvc,
                        'mountPath' => $root,
                        'subPath' => $mount['subPath'],
                        'selector' => $mount['selector'],
                    ];
                }

                // A renter's backup mounts the claim itself instead of reaching into the app's pod.
                if ($withMount) {
                    $target += ['claim' => $pvc, 'mountPath' => $root, 'subPath' => $mount['subPath']];
                }

                $targets[] = $target;
            }
        }

        return $targets;
    }

    /**
     * The Secrets of installed app packages that a restored app can't be rebuilt without.
     *
     * A package's `secrets:` are random values made once (n8n's encryption key, signing keys).
     * Data written with them can't be read with new ones, so they are backed up with the data.
     *
     * An app's connections are kept too: its sign-on and email settings and the settings its
     * owner added. They live outside the app's data, so without them a restored or moved app comes
     * back with its data and none of its connections. These are `optional`: an app that was never
     * connected has none, which is not a failed backup.
     *
     * @return list<array{name: string, namespace: string, optional: bool}>
     */
    protected function backupSecretTargets(string $kubectl): array
    {
        $targets = [];
        $skip = $this->renterBackedUpNamespaces($kubectl);

        foreach ($this->installedDataAppsForBackup($kubectl) as $app) {
            $spec = $app->appSpec();
            if ($spec === null || in_array($app->namespace(), $skip, true)) {
                continue;
            }

            if ($app->hasGeneratedSecrets()) {
                $targets[] = [
                    'name' => $spec->credentialsSecretName($app->instance()),
                    'namespace' => $app->namespace(),
                    'optional' => false,
                ];
            }

            foreach ($this->connectionSecretRoles($spec) as $role) {
                $targets[] = [
                    'name' => $spec->tokenName($role, $app->instance()),
                    'namespace' => $app->namespace(),
                    'optional' => true,
                ];
            }
        }

        return $targets;
    }

    /**
     * The connection Secrets an app can have, by the token each is named with: sign-on and email
     * when its package can be connected to them, and its owner's own settings always.
     *
     * @return list<string>
     */
    protected function connectionSecretRoles(AppSpec $spec): array
    {
        return [
            ...array_values(array_filter(['oidc', 'smtp'], fn (string $capability): bool => isset($spec->wiring[$capability]))),
            'custom',
        ];
    }

    /**
     * Rented spaces whose renter backs them up into their own storage. The server-wide backup
     * leaves their volumes, app keys and databases alone, so restoring an older server backup
     * can't roll a renter's newer data back.
     *
     * @return list<string>
     */
    protected function renterBackedUpNamespaces(string $kubectl): array
    {
        $out = Process::timeout(60)->run(
            "{$kubectl} get namespace -l ".self::RENTER_BACKED_UP_LABEL.'=renter -o jsonpath={.items[*].metadata.name}',
        );

        return $out->successful() ? array_values(array_filter(preg_split('/\s+/', trim($out->output())) ?: [])) : [];
    }

    /**
     * The Commons databases of apps in renter-covered spaces, which the server backup skips.
     *
     * @return list<string>
     */
    protected function renterBackedUpDatabases(string $kubectl): array
    {
        $skip = $this->renterBackedUpNamespaces($kubectl);
        if ($skip === []) {
            return [];
        }

        $databases = [];
        foreach ($this->installedDataAppsForBackup($kubectl) as $app) {
            if (! in_array($app->namespace(), $skip, true)) {
                continue;
            }
            foreach ($app->bindings() as $key => $binding) {
                if (($binding['source'] ?? 'commons') === 'commons') {
                    array_push($databases, ...array_values(CommonsClaims::databases((string) $key, $binding)));
                }
            }
        }

        return array_values(array_unique($databases));
    }

    /**
     * Which installed app each backed-up item belongs to, keyed "<kind>:<name>".
     *
     * `role` is what the item is to its app, in the app's own terms: the binding a database or
     * bucket came from, a volume's claim in the package, or `keys`. Names differ from one install
     * to the next, roles don't, so a restore into another install matches items by role.
     *
     * @return array<string, array{app: string, instance: string, namespace: string, role: string}>
     */
    protected function backupItemOwners(string $kubectl): array
    {
        $owners = [];

        foreach ($this->installedDataAppsForBackup($kubectl) as $app) {
            $owner = ['app' => $app->slug(), 'instance' => $app->instance(), 'namespace' => $app->namespace()];

            foreach ($app->bindings() as $key => $binding) {
                if (! is_array($binding) || ($binding['source'] ?? 'commons') !== 'commons') {
                    continue;
                }

                foreach (CommonsClaims::databases((string) $key, $binding) as $role => $database) {
                    $owners["database:{$database}"] = $owner + ['role' => $role];
                }

                $buckets = array_values(array_unique(array_filter(array_map('strval', (array) ($binding['buckets'] ?? [$binding['bucket'] ?? ''])))));
                foreach ($buckets as $index => $bucket) {
                    $owners["bucket:{$bucket}"] = $owner + ['role' => "{$key}#{$index}"];
                }
            }

            $spec = $app->appSpec();
            if ($spec === null) {
                continue;
            }

            foreach ((array) ($spec->backup['volumes'] ?? []) as $volume) {
                $claim = is_array($volume) ? (string) ($volume['claim'] ?? '') : '';
                if ($claim !== '' && ($volume['rebuildable'] ?? false) !== true) {
                    $owners['volume:'.$spec->tokenName($claim, $app->instance())] = $owner + ['role' => $claim];
                }
            }

            if ($app->hasGeneratedSecrets()) {
                $owners['secret:'.$spec->credentialsSecretName($app->instance())] = $owner + ['role' => 'keys'];
            }

            foreach ($this->connectionSecretRoles($spec) as $role) {
                $owners['secret:'.$spec->tokenName($role, $app->instance())] = $owner + ['role' => $role];
            }
        }

        return $owners;
    }

    /**
     * Shell that sets OWNER to the JSON fields naming the app an item belongs to, or to nothing.
     *
     * @param  array<string, array{app: string, instance: string, role: string}>  $owners  from backupItemOwners()
     * @return list<string>
     */
    protected function ownerLookup(array $owners): array
    {
        $safe = fn (string $value): bool => preg_match('/^[A-Za-z0-9._#-]+$/', $value) === 1;
        $lines = ['  OWNER=""', '  case "$KIND:$NAME" in'];

        foreach ($owners as $item => $owner) {
            if (! $safe(str_replace(':', '', (string) $item)) || ! $safe($owner['app']) || ! $safe($owner['instance']) || ! $safe($owner['role'])) {
                continue;
            }

            $lines[] = "    '{$item}') OWNER=',\"app\":\"{$owner['app']}\",\"instance\":\"{$owner['instance']}\",\"role\":\"{$owner['role']}\"' ;;";
        }

        $lines[] = '  esac';

        return count($lines) === 3 ? ['  OWNER=""'] : $lines;
    }

    /** @return list<InstalledApp> */
    protected function installedDataAppsForBackup(string $kubectl): array
    {
        return app(InstalledDataApps::class)->all($kubectl);
    }

    /**
     * Where a workload mounts a claim: the container, the mount path, and whether the workload
     * is a Deployment or a StatefulSet (claim templates included).
     *
     * @return array{container: string, mountPath: string, subPath: string, kind: string, selector: string}|null
     */
    protected function findClaimMount(string $kubectl, string $namespace, string $workload, string $pvc): ?array
    {
        $spec = $this->fetchWorkloadSpec($kubectl, $namespace, $workload);
        if ($spec === null) {
            return null;
        }

        $kind = ($spec['kind'] ?? '') === 'StatefulSet' ? 'statefulset' : 'deploy';
        $claims = $this->extractWorkloadClaims($spec, $workload);
        $volumeName = null;
        foreach ($claims as $name => $claim) {
            if ($claim === $pvc || $name === $pvc) {
                $volumeName = $name;
                break;
            }
        }

        if ($volumeName === null) {
            return null;
        }

        $pod = is_array($spec['spec']['template']['spec'] ?? null) ? $spec['spec']['template']['spec'] : [];
        foreach ($pod['containers'] ?? [] as $container) {
            foreach ($container['volumeMounts'] ?? [] as $mount) {
                if (($mount['name'] ?? null) === $volumeName && (string) ($mount['mountPath'] ?? '') !== '') {
                    $labels = (array) ($spec['spec']['selector']['matchLabels'] ?? []);
                    $selector = implode(',', array_map(fn ($k, $v): string => "{$k}={$v}", array_keys($labels), $labels));

                    return [
                        'container' => (string) $container['name'],
                        'mountPath' => (string) $mount['mountPath'],
                        'subPath' => (string) ($mount['subPath'] ?? ''),
                        'kind' => $kind,
                        'selector' => $selector,
                    ];
                }
            }
        }

        return null;
    }

    /**
     * Whether a workload is scaled to zero (paused). A paused app has no pod to archive from, so
     * a run skips it and says so rather than failing the whole backup.
     */
    protected function workloadPaused(string $kubectl, string $namespace, string $workload, string $kind = 'deploy'): bool
    {
        $replicas = trim(Process::timeout(60)->run(
            "{$kubectl} get {$kind} {$workload} -n {$namespace} -o jsonpath=".escapeshellarg('{.spec.replicas}'),
        )->output());

        return $replicas === '0';
    }

    /** Every namespace this CLI manages, the live scope backupVolumeTargets() enumerates Deployments within.
     *
     * @return list<string>
     */
    protected function larakubeNamespaces(string $kubectl): array
    {
        $result = Kubectl::fromPrefix($kubectl)->raw(
            ['get', 'namespace', '-o', 'jsonpath={.items[*].metadata.name}'], timeoutSeconds: 30,
        );

        // A failed call must not read as "this cluster has no namespaces".
        // Empty output is what a timeout or a transient API error produces, and
        // silently treating that as zero namespaces makes discovery return only
        // the one hardcoded target — which `backup:schedule` then bakes into the
        // CronJob and reports as a success.
        if (! $result->ok) {
            throw new RuntimeException('Could not list namespaces on this cluster, so the backup targets cannot be discovered.');
        }

        $out = trim($result->output);

        if ($out === '') {
            return [];
        }

        return array_values(array_filter(explode(' ', $out), fn (string $ns) => str_starts_with($ns, 'larakube-')));
    }

    /** @return list<string> */
    protected function namespaceDeploymentNames(string $kubectl, string $namespace): array
    {
        $result = Kubectl::fromPrefix($kubectl)->raw(
            ['get', 'deployment', '-n', $namespace, '-o', 'jsonpath={.items[*].metadata.name}'], timeoutSeconds: 30,
        );

        // As above: a namespace that could not be read is not an empty one, and
        // quietly dropping it loses every backup target inside it.
        if (! $result->ok) {
            throw new RuntimeException("Could not list deployments in '{$namespace}', so its backup targets cannot be discovered.");
        }

        $out = trim($result->output);

        return $out === '' ? [] : explode(' ', $out);
    }

    /**
     * Which database engine the Plex Commons is actually running.
     *
     * Read from the plex-commons ConfigMap rather than assumed: Postgres is the
     * common choice but MySQL and MariaDB are equally supported, and a backup
     * that only works on one of them is not a backup for the others.
     */
    protected function commonsDatabaseDriver(string $kubectl, string $plexNamespace = 'larakube-plex'): ?DatabaseDriver
    {
        $raw = Kubectl::fromPrefix($kubectl)->raw(
            ['get', 'configmap', 'plex-commons', '-n', $plexNamespace, '-o', 'jsonpath={.data.commons\.json}'], timeoutSeconds: 30,
        )->output;

        $decoded = json_decode(trim($raw), true);
        $services = is_array($decoded) ? ($decoded['services'] ?? []) : [];

        foreach ($services as $name => $config) {
            if (($config['enabled'] ?? false) !== true) {
                continue;
            }

            $driver = DatabaseDriver::tryFrom((string) $name);

            if ($driver !== null && $driver->hasCommonsDumpCommand()) {
                return $driver;
            }
        }

        return null;
    }

    /**
     * Every non-system database in the Commons, whichever engine it runs.
     *
     * Read live rather than hardcoded so a newly installed tool is covered
     * without a code change — the failure mode of a static list is a database
     * silently not backed up.
     *
     * @return array<int, string>
     */
    protected function backupDatabases(string $kubectl, string $plexNamespace = 'larakube-plex'): array
    {
        $driver = $this->commonsDatabaseDriver($kubectl, $plexNamespace);

        if ($driver === null) {
            return [];
        }

        $service = $driver->commonsServiceName();

        $out = Kubectl::fromPrefix($kubectl)->exec(
            $plexNamespace, "deploy/{$service}", ['sh', '-c', $driver->commonsListDatabasesCommand()],
            container: $service, timeoutSeconds: 60,
        )->output;

        return array_values(array_filter(array_map('trim', explode("\n", $out))));
    }

    /**
     * The off-site destination, or null when `backup:init` has not run.
     *
     * @return array{endpoint: string, bucket: string, access_key: string, secret_key: string, passphrase: string, region: string}|null
     */
    protected function readBackupConfig(string $kubectl, string $ns): ?array
    {
        $read = fn (string $key): ?string => $this->readClusterSecretKey($kubectl, $ns, 'larakube-backup-config', $key);

        $bucket = $read('bucket');

        if ($bucket === null || $bucket === '') {
            return null;
        }

        return [
            'endpoint' => $read('endpoint') ?? '',
            'bucket' => $bucket,
            'access_key' => $read('access-key') ?? '',
            'secret_key' => $read('secret-key') ?? '',
            'passphrase' => $read('passphrase') ?? '',
            // "auto" is what R2 requires and what B2/Spaces tolerate, so it is
            // the safest default for a destination we cannot introspect.
            'region' => $read('region') ?? 'auto',
        ];
    }

    /**
     * Environment for every `aws` invocation against the destination.
     *
     * The two checksum settings are not optional. From aws-cli 2.23 the client
     * sends `x-amz-checksum-crc32` on uploads by default, which Cloudflare R2
     * and Backblaze B2 reject — the failure surfaces as an opaque
     * signature or "not implemented" error at the moment you most want the
     * backup to work. `when_required` restores the pre-2.23 behaviour.
     *
     * @param  array<string, string>  $config
     * @return array<string, string>
     */
    protected function backupAwsEnv(array $config): array
    {
        $region = ($config['region'] ?? '') !== ''
            ? $config['region']
            : $this->defaultBackupRegion((string) ($config['endpoint'] ?? ''));

        return [
            'AWS_ACCESS_KEY_ID' => $config['access_key'],
            'AWS_SECRET_ACCESS_KEY' => $config['secret_key'],
            // R2 wants "auto"; AWS S3 wants a real region such as us-east-1.
            'AWS_DEFAULT_REGION' => $region,
            'AWS_REQUEST_CHECKSUM_CALCULATION' => 'when_required',
            'AWS_RESPONSE_CHECKSUM_VALIDATION' => 'when_required',
        ];
    }

    /**
     * Default region for a backup endpoint when none was explicitly supplied.
     */
    protected function defaultBackupRegion(string $endpoint): string
    {
        $host = strtolower((string) parse_url($endpoint, PHP_URL_HOST));

        if ($host === 'amazonaws.com' || str_ends_with($host, '.amazonaws.com')) {
            return 'us-east-1';
        }

        return 'auto';
    }

    /**
     * Read the newest entry from `~/.larakube/backup-recovery.txt` (or `$path`).
     *
     * @return array{endpoint: string, bucket: string, access_key: string, secret_key: string, passphrase: string, region: string}|null
     */
    protected function readRecoveryCard(?string $path = null): ?array
    {
        $file = $path ?: home_path('.larakube/backup-recovery.txt');

        if (! is_file($file) || ! is_readable($file)) {
            return null;
        }

        $raw = (string) @file_get_contents($file);

        if (trim($raw) === '') {
            return null;
        }

        $blocks = preg_split('/^\s*─{4,}\s*$/mu', $raw) ?: [$raw];
        $latest = (string) end($blocks);

        $extract = static function (string $block, string $label): string {
            if (preg_match('/^\s*'.preg_quote($label, '/').'\s+(.+?)\s*$/m', $block, $matches) === 1) {
                return trim($matches[1]);
            }

            return '';
        };

        $card = [
            'endpoint' => $extract($latest, 'endpoint'),
            'bucket' => $extract($latest, 'bucket'),
            'region' => $extract($latest, 'region'),
            'access_key' => $extract($latest, 'access key'),
            'secret_key' => $extract($latest, 'secret key'),
            'passphrase' => $extract($latest, 'passphrase'),
        ];

        if ($card['endpoint'] === '' && $card['bucket'] === '' && $card['secret_key'] === '' && $card['passphrase'] === '') {
            return null;
        }

        return $card;
    }

    /**
     * The Cloudflare account ID embedded in an R2 endpoint, or null when the
     * endpoint is not R2. Saves asking for something the user already supplied:
     * R2 endpoints are always https://<account-id>.r2.cloudflarestorage.com.
     */
    protected function r2AccountId(string $endpoint): ?string
    {
        $host = (string) parse_url($endpoint, PHP_URL_HOST);

        if (! str_ends_with($host, '.r2.cloudflarestorage.com')) {
            return null;
        }

        $id = strstr($host, '.', true);

        return is_string($id) && preg_match('/^[0-9a-f]{32}$/', $id) === 1 ? $id : null;
    }

    /**
     * Create an R2 bucket. Idempotent — an existing bucket is success, because
     * re-running `backup:init` against a configured destination is normal.
     *
     * @return array{ok: bool, message: string}
     */
    protected function createR2Bucket(string $accountId, string $bucket, string $token): array
    {
        $response = CloudflareConnector::make($token)->send(CreateR2BucketRequest::make($accountId, $bucket));

        $body = $response->json();

        if (Arr::get($body, 'success') === true) {
            return ['ok' => true, 'message' => "Created R2 bucket '{$bucket}'."];
        }

        $errors = $body['errors'] ?? [];
        $codes = array_column($errors, 'code');
        $text = implode('; ', array_filter(array_column($errors, 'message')));

        // 10004 is R2's "bucket already exists". Not a failure for us.
        if (in_array(10004, $codes, true) || str_contains(strtolower($text), 'already exists')) {
            return ['ok' => true, 'message' => "R2 bucket '{$bucket}' already exists — reusing it."];
        }

        if ($response->status() === 403 || in_array(10000, $codes, true)) {
            return ['ok' => false, 'message' => 'The token lacks R2 permission. It needs Account · Workers R2 Storage · Edit.'];
        }

        return ['ok' => false, 'message' => $text !== '' ? $text : "Cloudflare returned HTTP {$response->status()}."];
    }

    /**
     * Guard against the most seductive wrong answer: pointing backups at the
     * cluster's own SeaweedFS. It is on the same block device as every volume
     * it would be protecting, so it survives exactly the failures that do not
     * matter and none of the ones that do.
     */
    protected function backupDestinationIsOnCluster(string $endpoint): bool
    {
        return str_contains($endpoint, '.svc.cluster.local')
            || str_contains($endpoint, 'seaweedfs')
            || str_contains($endpoint, 'localhost')
            || str_contains($endpoint, '127.0.0.1');
    }

    /**
     * Everything for one run lives under its own prefix, inside the destination's root:
     * `larakube/` for the server-wide backup, the space's own name for a renter's, so a
     * shared bucket never mixes them and one's pruning never touches the other's runs.
     */
    protected function backupRunPrefix(string $stamp, string $root = 'larakube'): string
    {
        return "{$root}/{$stamp}/";
    }

    /** @param  array<string, string>  $config */
    protected function backupRoot(array $config): string
    {
        return $config['root'] ?? 'larakube';
    }

    /**
     * The manifest is the commit marker, and it is written LAST.
     *
     * Splitting one archive into ~19 objects gives up the property that a
     * backup either lands whole or not at all — a crash mid-upload leaves a
     * prefix holding some of them. Treating a run as real only once its
     * manifest exists restores that: an interrupted run is invisible to
     * backup:list and refused by backup:restore.
     *
     * Do not "optimise" this into being written first.
     */
    protected function manifestKey(string $stamp, string $root = 'larakube'): string
    {
        return $this->backupRunPrefix($stamp, $root).'manifest.json';
    }

    /**
     * Every run at the destination, from ONE listing.
     *
     * Deliberately not a request per prefix: the listing carries object sizes
     * too, so `backup:list` and the restore picker can both be served without
     * downloading anything.
     *
     * Runs without a manifest are returned with complete=false rather than
     * hidden here — backup:prune needs to see them to clean them up.
     *
     * @param  array<string, string>  $config
     * @return array<string, array{stamp: string, taken: string, bytes: int, objects: array<string, int>, complete: bool}>
     */
    protected function listBackupRuns(array $config): array
    {
        $out = Process::timeout(300)->env($this->backupAwsEnv($config))->run(
            'aws --endpoint-url '.escapeshellarg($config['endpoint'])
            .' s3 ls --recursive '.escapeshellarg("s3://{$config['bucket']}/{$this->backupRoot($config)}/"),
        )->output();

        $runs = [];

        foreach (array_filter(array_map('trim', explode("\n", $out))) as $line) {
            $parts = preg_split('/\s+/', $line, 4);

            if ($parts === false || count($parts) < 4) {
                continue;
            }

            [$date, $time, $bytes, $key] = $parts;

            // <root>/<stamp>/<object>. Anything else is from the old
            // single-archive layout, or something we did not write.
            if (! preg_match('#^'.preg_quote($this->backupRoot($config), '#').'/([^/]+)/(.+)$#', $key, $m)) {
                continue;
            }

            [, $stamp, $object] = $m;

            $runs[$stamp] ??= ['stamp' => $stamp, 'taken' => "{$date} {$time}", 'bytes' => 0, 'objects' => [], 'complete' => false];
            $runs[$stamp]['objects'][$object] = (int) $bytes;
            $runs[$stamp]['bytes'] += (int) $bytes;

            if ($object === 'manifest.json') {
                $runs[$stamp]['complete'] = true;
                // The manifest is written last, so its timestamp is when the
                // run finished — the honest "taken" time for a job that spans
                // an hour.
                $runs[$stamp]['taken'] = "{$date} {$time}";
            }
        }

        ksort($runs);

        return $runs;
    }

    /**
     * The newest run that actually finished.
     *
     * @param  array<string, string>  $config
     */
    protected function latestCompleteRun(array $config): ?string
    {
        $complete = array_filter($this->listBackupRuns($config), fn (array $r) => $r['complete']);

        return $complete === [] ? null : (string) array_key_last($complete);
    }

    /**
     * Read one run's manifest.
     *
     * Unencrypted on purpose: it is the commit marker, so it has to be cheap to
     * read, and `backup:list` should not need the passphrase. It holds names and
     * sizes only — no data and no credentials — and the tool names it exposes
     * are already visible in the cluster's DNS.
     *
     * @param  array<string, string>  $config
     * @return array{version: int, taken_at: string, engine: string, items: array<int, array{kind: string, name: string, object: string, bytes: int}>}|null
     */
    protected function fetchManifest(array $config, string $stamp): ?array
    {
        $out = Process::timeout(120)->env($this->backupAwsEnv($config))->run(
            'aws --endpoint-url '.escapeshellarg($config['endpoint'])
            .' s3 cp '.escapeshellarg("s3://{$config['bucket']}/".$this->manifestKey($stamp, $this->backupRoot($config))).' -',
        )->output();

        $decoded = json_decode(trim($out), true);

        return is_array($decoded) && isset($decoded['items']) && is_array($decoded['items'])
            ? $decoded
            : null;
    }

    /**
     * Size of a produced artifact, 0 when absent.
     *
     * A command that exits 0 having written nothing is a real failure mode —
     * `kubectl exec` can succeed while the pod's tar writes to a path that does
     * not exist — so a missing file must read as "empty", not raise.
     */
    protected function sizeOf(string $path): int
    {
        return file_exists($path) ? (int) filesize($path) : 0;
    }

    protected function humanBytes(int $bytes): string
    {
        foreach (['B', 'KB', 'MB', 'GB'] as $unit) {
            if ($bytes < 1024) {
                return round($bytes, 1).$unit;
            }
            $bytes /= 1024;
        }

        return round($bytes, 1).'TB';
    }

    /**
     * The PVC behind a backup target, and where its owning pod mounts it.
     *
     * Restoring a volume means writing into the claim while nothing else has it
     * open, so the helper pod has to mount the claim at the SAME path the real
     * pod uses. The archive was made with `tar -C dirname(path) basename(path)`,
     * which captures the mount point itself as the leading component — extract
     * anywhere else and you get /data/data/… instead of /data/….
     *
     * Longest-prefix wins because a pod can mount a Secret *inside* its data
     * volume (Synapse mounts homeserver.yaml under /data), and only the
     * PVC-backed mount is restorable.
     *
     * Fetch a Deployment or StatefulSet spec JSON, falling back from deploy to
     * statefulset when the preferred kind is not found.
     *
     * @return array<string, mixed>|null
     */
    protected function fetchWorkloadSpec(string $kubectl, string $namespace, string $name, string $kind = 'deploy'): ?array
    {
        $kube = Kubectl::fromPrefix($kubectl);
        $spec = $kube->raw(['get', $kind, $name, '-n', $namespace, '-o', 'json'], timeoutSeconds: 60)->json();

        if (! is_array($spec) && $kind === 'deploy') {
            $spec = $kube->raw(['get', 'statefulset', $name, '-n', $namespace, '-o', 'json'], timeoutSeconds: 60)->json();
        }

        return is_array($spec) ? $spec : null;
    }

    /**
     * Map volume names to PVC claim names for Deployments and StatefulSets
     * (including volumeClaimTemplates -> `<tpl>-<sts>-0`).
     *
     * @param  array<string, mixed>  $spec
     * @return array<string, string>
     */
    protected function extractWorkloadClaims(array $spec, string $name): array
    {
        $pod = is_array($spec['spec']['template']['spec'] ?? null) ? $spec['spec']['template']['spec'] : [];
        $claims = [];

        foreach ($pod['volumes'] ?? [] as $volume) {
            if (($volume['persistentVolumeClaim']['claimName'] ?? '') !== '') {
                $claims[(string) $volume['name']] = (string) $volume['persistentVolumeClaim']['claimName'];
            }
        }

        foreach ($spec['spec']['volumeClaimTemplates'] ?? [] as $template) {
            $tplName = (string) ($template['metadata']['name'] ?? '');
            if ($tplName !== '' && ! isset($claims[$tplName])) {
                $claims[$tplName] = "{$tplName}-{$name}-0";
            }
        }

        return $claims;
    }

    /**
     * @param  array<string, mixed>  $target
     * @return array{claim: string, mountPath: string, subPath?: string}|null
     */
    protected function resolveVolumeClaim(string $kubectl, array $target): ?array
    {
        $spec = $this->fetchWorkloadSpec(
            $kubectl,
            (string) $target['namespace'],
            (string) $target['deployment'],
            (string) ($target['kind'] ?? 'deploy'),
        );

        if ($spec === null) {
            return null;
        }

        $pod = is_array($spec['spec']['template']['spec'] ?? null) ? $spec['spec']['template']['spec'] : [];
        $claims = $this->extractWorkloadClaims($spec, (string) $target['deployment']);

        $best = null;
        $targetPath = (string) ($target['paths'][0] ?? '');

        foreach ($pod['containers'] ?? [] as $container) {
            if (($container['name'] ?? '') !== $target['container']) {
                continue;
            }

            foreach ($container['volumeMounts'] ?? [] as $mount) {
                $path = (string) ($mount['mountPath'] ?? '');
                $claim = $claims[$mount['name'] ?? ''] ?? null;

                if ($claim === null || ! str_starts_with($targetPath.'/', rtrim($path, '/').'/')) {
                    continue;
                }

                if ($best === null || strlen($path) > strlen($best['mountPath'])) {
                    $entry = ['claim' => $claim, 'mountPath' => $path];
                    $subPath = (string) ($mount['subPath'] ?? '');
                    if ($subPath !== '') {
                        $entry['subPath'] = $subPath;
                    }
                    $best = $entry;
                }
            }
        }

        return $best;
    }

    /**
     * Discover every PVC-backed mount on a workload (Deployment or StatefulSet),
     * together with any nested non-PVC subpaths (ConfigMap/Secret/emptyDir)
     * shadowed underneath each mount.
     *
     * @return list<array{pvc: string, mountPath: string, subPath: string, container: string, excludedSubpaths: list<string>}>
     */
    protected function discoverWorkloadPvcMounts(
        string $kubectl,
        string $namespace,
        string $name,
        ?string $containerName = null,
        string $kind = 'deploy',
    ): array {
        $spec = $this->fetchWorkloadSpec($kubectl, $namespace, $name, $kind);

        if ($spec === null) {
            return [];
        }

        $pod = is_array($spec['spec']['template']['spec'] ?? null) ? $spec['spec']['template']['spec'] : [];
        $claims = $this->extractWorkloadClaims($spec, $name);
        $mounts = [];

        foreach ($pod['containers'] ?? [] as $container) {
            $cName = (string) ($container['name'] ?? '');
            if ($containerName !== null && $containerName !== '' && $cName !== $containerName) {
                continue;
            }

            $allContainerMounts = is_array($container['volumeMounts'] ?? null) ? $container['volumeMounts'] : [];

            foreach ($allContainerMounts as $mount) {
                $volName = (string) ($mount['name'] ?? '');
                $pvc = $claims[$volName] ?? null;
                $mountPath = (string) ($mount['mountPath'] ?? '');

                if ($pvc === null || $mountPath === '') {
                    continue;
                }

                $normalizedRoot = rtrim($mountPath, '/').'/';
                $excluded = [];

                foreach ($allContainerMounts as $other) {
                    $otherVol = (string) ($other['name'] ?? '');
                    $otherPath = (string) ($other['mountPath'] ?? '');
                    if ($otherPath === '' || isset($claims[$otherVol]) || $otherPath === $mountPath) {
                        continue;
                    }

                    if (str_starts_with($otherPath, $normalizedRoot)) {
                        $excluded[] = ltrim(substr($otherPath, strlen($normalizedRoot)), '/');
                    }
                }

                $mounts[] = [
                    'pvc' => $pvc,
                    'mountPath' => $mountPath,
                    'subPath' => (string) ($mount['subPath'] ?? ''),
                    'container' => $cName,
                    'excludedSubpaths' => array_values(array_unique(array_filter($excluded, fn (string $s): bool => $s !== ''))),
                ];
            }
        }

        return $mounts;
    }

    /**
     * Restore a `.tar.gz` archive into a PVC via a throwaway alpine pod,
     * scaling the owning workload to 0 first (unless already paused at 0) and
     * restoring its original replica count in `finally`.
     *
     * @param  array{
     *   kind?: string,
     *   mode?: 'pvc-root'|'live-mounts',
     *   podName?: string,
     *   replicas?: int,
     *   claim: string,
     *   mountPath?: string,
     *   subPath?: string,
     *   extractDir?: string,
     * }  $options
     */
    protected function restorePvcArchive(
        string $kubectl,
        string $namespace,
        string $workloadName,
        string $archivePath,
        array $options,
    ): bool {
        $kind = (string) ($options['kind'] ?? 'deploy');
        $mode = (string) ($options['mode'] ?? 'live-mounts');
        $pod = (string) ($options['podName'] ?? "larakube-restore-{$workloadName}");
        $replicas = (int) ($options['replicas'] ?? 1);
        $claim = (string) $options['claim'];
        $subPath = (string) ($options['subPath'] ?? '');

        if ($mode === 'pvc-root') {
            $containerMount = ['name' => 'data', 'mountPath' => '/pvc'];
            $extractDir = $subPath !== '' ? '/pvc/'.ltrim($subPath, '/') : '/pvc';
        } else {
            $mountPath = (string) ($options['mountPath'] ?? '/data');
            $containerMount = ['name' => 'data', 'mountPath' => $mountPath];
            if ($subPath !== '') {
                $containerMount['subPath'] = $subPath;
            }
            $extractDir = (string) ($options['extractDir'] ?? $mountPath);
        }

        if ($replicas > 0) {
            $stopped = Process::timeout(300)->run(
                "{$kubectl} scale {$kind}/{$workloadName} -n {$namespace} --replicas=0",
            )->successful() && Process::timeout(300)->run(
                // Without this the claim can still be attached when the helper pod
                // tries to mount it, and ReadWriteOnce means the helper never starts.
                "{$kubectl} wait --for=delete pod -l app={$workloadName} -n {$namespace} --timeout=180s",
            )->successful();

            if (! $stopped) {
                return false;
            }
        }

        try {
            $overrides = json_encode([
                'spec' => [
                    'containers' => [[
                        'name' => 'restore',
                        'image' => 'alpine:3.20',
                        'command' => ['sleep', '600'],
                        'volumeMounts' => [$containerMount],
                    ]],
                    'volumes' => [['name' => 'data', 'persistentVolumeClaim' => ['claimName' => $claim]]],
                ],
            ], JSON_THROW_ON_ERROR);

            $started = Process::timeout(300)->run(
                "{$kubectl} run {$pod} -n {$namespace} --image=alpine:3.20 --restart=Never "
                .'--overrides='.escapeshellarg($overrides),
            )->successful() && Process::timeout(300)->run(
                "{$kubectl} wait --for=condition=Ready pod/{$pod} -n {$namespace} --timeout=180s",
            )->successful();

            if (! $started) {
                return false;
            }

            if ($mode === 'pvc-root' && $subPath !== '') {
                Process::timeout(60)->run(
                    "{$kubectl} exec {$pod} -n {$namespace} -- mkdir -p ".escapeshellarg($extractDir),
                );
            }

            // A restore puts the volume back as it was: what the archive covers is cleared
            // first, so files created since the backup don't survive it. Directories are
            // emptied rather than removed, because one of them may be the mount point.
            $clear = $this->archiveTopLevel($archivePath);
            if ($clear === null) {
                return false;
            }
            if ($clear !== []) {
                $script = 'set -e; cd '.escapeshellarg($extractDir).'; for p in "$@"; do '
                    .'if [ -d "$p" ] && [ ! -L "$p" ]; then find "$p" -mindepth 1 -delete; else rm -f "$p"; fi; done';
                if (! Process::timeout(600)->run(
                    "{$kubectl} exec {$pod} -n {$namespace} -- sh -c ".escapeshellarg($script).' sh '.implode(' ', array_map('escapeshellarg', $clear)),
                )->successful()) {
                    return false;
                }
            }

            return Process::timeout(1800)->run(
                "{$kubectl} exec -i {$pod} -n {$namespace} -- tar xzf - -C ".escapeshellarg($extractDir)
                .' < '.escapeshellarg($archivePath),
            )->successful();
        } finally {
            // Always, even when the untar failed: a running service left at 0
            // replicas because a restore errored is an outage this command caused.
            Process::timeout(300)->run("{$kubectl} delete pod {$pod} -n {$namespace} --ignore-not-found");
            if ($replicas > 0) {
                Process::timeout(300)->run(
                    "{$kubectl} scale {$kind}/{$workloadName} -n {$namespace} --replicas={$replicas}",
                );
            }
        }
    }

    /**
     * The top-level names in a volume archive, read in full so a damaged archive is caught
     * before anything on the volume is cleared. Null when the archive can't be read.
     *
     * @return list<string>|null
     */
    protected function archiveTopLevel(string $archivePath): ?array
    {
        $listing = Process::timeout(600)->run('tar tzf '.escapeshellarg($archivePath));
        if (! $listing->successful()) {
            return null;
        }

        $names = [];
        foreach (preg_split('/\R/', $listing->output()) ?: [] as $entry) {
            $top = explode('/', (string) preg_replace('#^(\./)+#', '', trim($entry)))[0];
            if ($top === '' || $top === '..') {
                continue;
            }
            $names[$top] = true;
        }

        return array_map('strval', array_keys($names));
    }

    /**
     * Every volume target, renter-covered spaces included.
     *
     * @return array<int, array{name: string, namespace: string, deployment: string, container: string, paths: list<string>, kind?: string, sqlite?: list<string>, claim?: string, mountPath?: string, subPath?: string, selector?: string}>
     */
    private function allBackupVolumeTargets(string $kubectl): array
    {
        $targets = [
            // The object store itself. Holds chat media, git LFS, notes, sheets,
            // signed documents and screen recordings — archived whole because
            // SeaweedFS stores volume files, not a browsable tree. Plex Commons
            // infrastructure, not a ClusterTool, so it can never be discovered
            // via ClusterTool::forDeployment() — kept as the one explicit entry.
            ['name' => 'seaweedfs', 'namespace' => 'larakube-plex', 'deployment' => 'seaweedfs', 'container' => 'seaweedfs', 'paths' => ['/data']],
        ];

        foreach ($this->larakubeNamespaces($kubectl) as $namespace) {
            foreach ($this->namespaceDeploymentNames($kubectl, $namespace) as $deploymentName) {
                $match = ClusterTool::forDeployment($deploymentName);

                if ($match === null || ! $match['component']->backupVolume) {
                    continue;
                }

                $targets[] = [
                    // The Deployment's own name — which already IS
                    // {category}-{app}-{instance} under ADR 0021, so the archive
                    // inherits the convention instead of restating it through a
                    // component key ('secrets-openbao-…', not 'secrets-app').
                    //
                    // It is also the discovery key itself, so it cannot collide:
                    // the name is a key, not a label — backup:run writes every
                    // target to "{work}/vol-{name}.tar.gz", and two targets
                    // sharing a name means the second silently overwrites the
                    // first and one instance's data never reaches the archive.
                    'name' => $deploymentName,
                    'namespace' => $namespace,
                    'deployment' => $deploymentName,
                    'container' => $match['component']->container ?? $deploymentName,
                    'paths' => $match['component']->backupPaths,
                ];
            }
        }

        foreach ($this->dataAppVolumeTargets($kubectl) as $target) {
            $duplicate = collect($targets)->contains(fn (array $t): bool => $t['namespace'] === $target['namespace']
                && $t['deployment'] === $target['deployment']
                && $t['container'] === $target['container']
                && $t['paths'] === $target['paths']);

            if (! $duplicate) {
                $targets[] = $target;
            }
        }

        return $targets;
    }
}
