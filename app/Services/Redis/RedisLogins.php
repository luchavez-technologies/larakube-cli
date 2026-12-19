<?php

namespace App\Services\Redis;

use App\Apps\Commons\CommonsClaims;
use App\Data\KubectlResult;
use App\Services\Databases\LoginOwner;
use App\Services\Databases\LoginResult;
use App\Services\Kubectl;
use App\Services\PlexService;

/**
 * Per-app Valkey logins on the Commons, so an app can use its own index and no one else's.
 * Same rules as database logins (ADR 0052): one owner, the password only in Secrets, and
 * every change ends with a real login.
 *
 * The owner is the `plex-redis-users` Secret next to Valkey, holding `<user>.password` and
 * `<user>.db`. Valkey's init container builds its ACL file from it on start, and a new or
 * changed login is also applied live with ACL SETUSER, so nothing restarts.
 *
 * App logins get every command except admin ones, on their index only (Valkey 9.1's `db=`).
 * The `larakube` admin login (password in plex-admin) is for the LaraKube CLI and the metrics
 * exporter. Valkey's open default login is switched off once every tenant with a Redis index
 * has a login of its own, and back on when one without a login arrives, so it never locks out
 * an app that still connects without a password.
 */
final class RedisLogins
{
    public const OWNER_SECRET = 'plex-redis-users';

    public const ADMIN_USER = 'larakube';

    public const ADMIN_PASSWORD_KEY = 'REDIS_ADMIN_PASSWORD';

    /** Owner Secret key the Valkey init container reads: `off` keeps the default login off on start. */
    public const DEFAULT_KEY = '_default';

    public function __construct(private readonly PlexService $plex) {}

    /** Create or repair an app's login, deliver it, and prove it works. Safe to run any number of times. */
    public function ensure(RedisLogin $login): LoginResult
    {
        if (! $this->valkeyReadsUsers()) {
            $others = $this->otherValkeyTenants($login->username);
            if ($others !== []) {
                return LoginResult::failed(LoginOwner::CLUSTER, 'owner', 'This server\'s shared Valkey needs an update before apps can have their own logins. Updating it restarts Valkey, which clears the cached data, sessions and queued jobs of '.count($others).' other '.(count($others) === 1 ? 'app' : 'apps').' using it ('.implode(', ', $others).').', 'larakube plex:update --service=redis when a short interruption is fine, then install again.');
            }

            $upgraded = $this->plex->reapplyService('redis');
            if ($upgraded !== null) {
                return LoginResult::failed(LoginOwner::CLUSTER, 'owner', "This server's shared Valkey couldn't be updated for per-app logins: {$upgraded}", 'larakube plex:update --service=redis, then install again.');
            }
        }

        $kube = $this->kube();
        $password = $kube->secretValue(PlexService::NAMESPACE, self::OWNER_SECRET, "{$login->username}.password");

        if ($password === null || $password === '') {
            $password = bin2hex(random_bytes(24));
        }

        $values = [
            "{$login->username}.password" => $password,
            "{$login->username}.db" => (string) $login->index,
            "{$login->username}.namespace" => $login->namespace,
            "{$login->username}.secret" => $login->secret,
            "{$login->username}.selector" => $login->podSelector,
        ];
        if (! $kube->patchSecret(PlexService::NAMESPACE, self::OWNER_SECRET, $values)->ok
            && ! $kube->putSecret(PlexService::NAMESPACE, self::OWNER_SECRET, array_filter($values, static fn (?string $value): bool => $value !== null), ['app.kubernetes.io/managed-by' => 'larakube'])->ok) {
            return LoginResult::failed(LoginOwner::CLUSTER, 'owner', 'Could not save the login in '.PlexService::NAMESPACE.'/'.self::OWNER_SECRET.'.');
        }

        // `reset` first, so a re-run replaces the login instead of adding to it.
        $set = $this->valkey("ACL SETUSER {$login->username} reset on >{$password} ~* &* +@all -@admin db={$login->index}\n");
        if (! $set->ok || ! str_contains($set->output, 'OK')) {
            return LoginResult::failed(LoginOwner::CLUSTER, 'grant', 'Valkey refused the login: '.$this->lastLine($set->error.$set->output), $this->fix());
        }

        $kube->apply((string) json_encode(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => $login->namespace]]));
        if (! $kube->putSecret($login->namespace, $login->secret, $this->delivered($login, $password), ['app.kubernetes.io/managed-by' => 'larakube'])->ok) {
            return LoginResult::failed(LoginOwner::CLUSTER, 'deliver', "Could not write {$login->namespace}/{$login->secret}.");
        }

        $verified = $this->verify($login);
        if ($verified->ok) {
            $this->syncDefault();
        }

        return $verified;
    }

    /** Remove an app's login from Valkey and the owner Secret. Safe to run when it's already gone. */
    public function revoke(string $username): void
    {
        $this->valkey("ACL DELUSER {$username}\n");
        $this->kube()->patchSecret(PlexService::NAMESPACE, self::OWNER_SECRET, ["{$username}.password" => null, "{$username}.db" => null, "{$username}.namespace" => null, "{$username}.secret" => null, "{$username}.selector" => null]);
        $this->syncDefault();
    }

    /**
     * Switch the open default login off when no tenant still needs it and the admin login works,
     * or back on otherwise. Applied live and recorded in the owner Secret for restarts. Safe to
     * call at any time: an app whose pods don't use their login yet keeps the default open.
     *
     * @return list<string> tenants that still need the default login
     */
    public function syncDefault(): array
    {
        $missing = $this->tenantsNeedingDefault();
        $admin = $this->adminPassword();

        if ($missing === [] && $admin !== null) {
            // Make sure the admin login exists and answers before anything is locked.
            $result = $this->valkey('ACL SETUSER '.self::ADMIN_USER." reset on >{$admin} ~* &* +@all\nAUTH ".self::ADMIN_USER." {$admin}\nACL SETUSER default off\n");
            $replies = $this->replies($result->output);

            if ($result->ok && array_slice($replies, -3) === ['OK', 'OK', 'OK']) {
                $this->saveOwner([self::DEFAULT_KEY => 'off']);

                return [];
            }
        }

        $this->valkey("ACL SETUSER default on nopass ~* &* +@all\n");
        $this->saveOwner([self::DEFAULT_KEY => null]);

        return $missing;
    }

    /**
     * Commands on the Commons Valkey as the admin login (or the default login while it is open),
     * on stdin. Returns the replies to $commands only.
     */
    public function run(string $commands): KubectlResult
    {
        return $this->valkey($commands);
    }

    /**
     * Tenants holding a Redis index that may still connect without a password: no login of their
     * own yet, or a login their pods don't run with yet (plex:join gives the login before
     * `larakube up` rolls the pods out with it).
     *
     * @return list<string>
     */
    public function tenantsNeedingDefault(): array
    {
        $raw = $this->kube()->raw(['get', 'secret', self::OWNER_SECRET, '-n', PlexService::NAMESPACE, '--ignore-not-found', '-o', 'json'])->output;
        $data = (array) (json_decode($raw, true)['data'] ?? []);

        $missing = [];
        foreach ($this->plex->registry()['tenants'] ?? [] as $tenant => $allocation) {
            if (! is_int($allocation['redis_index'] ?? null)) {
                continue;
            }

            $namespace = base64_decode((string) ($data["{$tenant}.namespace"] ?? ''), true);
            $secret = base64_decode((string) ($data["{$tenant}.secret"] ?? ''), true);
            $selector = base64_decode((string) ($data["{$tenant}.selector"] ?? ''), true);
            $secret = is_string($secret) && $secret !== '' ? $secret : RedisLogin::DELIVERY_SECRET;
            $selector = is_string($selector) && $selector !== '' ? $selector : null;

            if (! isset($data["{$tenant}.password"]) || ! is_string($namespace) || $namespace === '' || ! $this->podsUseLogin($namespace, $secret, $selector)) {
                $missing[] = (string) $tenant;
            }
        }

        return $missing;
    }

    /** Whether the running Valkey builds its ACL file from the owner Secret. */
    public function valkeyReadsUsers(): bool
    {
        $volumes = $this->kube()->raw(['get', 'deploy', 'redis', '-n', PlexService::NAMESPACE, '-o', 'jsonpath={.spec.template.spec.volumes[*].secret.secretName}'])->output;

        return in_array(self::OWNER_SECRET, preg_split('/\s+/', trim($volumes)) ?: [], true);
    }

    /**
     * Commons tenants other than $username with a Valkey index that something still uses: the
     * apps a Valkey restart would affect. An entry no installed app or tool claims, and whose
     * recorded namespace runs nothing, was left by a removed app and affects no one.
     *
     * @return list<string>
     */
    private function otherValkeyTenants(string $username): array
    {
        $others = [];
        $claimed = null;
        foreach ($this->plex->registry()['tenants'] ?? [] as $tenant => $allocation) {
            if ((string) $tenant === $username || ! is_int($allocation['redis_index'] ?? null)) {
                continue;
            }

            $claimed ??= CommonsClaims::claimed($this->kube());
            if (in_array((string) $tenant, $claimed, true) || $this->namespaceRuns($allocation['namespace'] ?? null)) {
                $others[] = (string) $tenant;
            }
        }

        return $others;
    }

    /** Whether a tenant's recorded namespace still runs a Deployment. No namespace recorded runs nothing. */
    private function namespaceRuns(mixed $namespace): bool
    {
        if (! is_string($namespace) || $namespace === '') {
            return false;
        }

        $result = $this->kube()->raw(['get', 'deploy', '-n', $namespace, '-o', 'name', '--ignore-not-found']);

        // Unreadable is not proof that nothing runs there.
        return ! $result->ok || trim($result->output) !== '';
    }

    /**
     * Whether every app pod runs with the delivered login: it loads $secret and started after
     * that Secret was created. A project's app pods are the ones in its namespace that load its
     * own `laravel-secrets` (a Vite pod doesn't); a data app's are the ones $selector matches.
     * Workloads load the login as optional, so a pod started while it was missing (`larakube
     * down` deletes the namespace) runs without a password until it restarts. CronJobs are
     * checked by their template, since their next pod starts fresh.
     */
    private function podsUseLogin(string $namespace, string $secret = RedisLogin::DELIVERY_SECRET, ?string $selector = null): bool
    {
        $kube = $this->kube();
        $created = trim($kube->raw(['get', 'secret', $secret, '-n', $namespace, '--ignore-not-found', '-o', 'jsonpath={.metadata.creationTimestamp}'])->output);
        if ($created === '') {
            return false;
        }

        $result = $kube->raw(['get', 'pods,cronjobs', '-n', $namespace, ...($selector !== null ? ['-l', $selector] : []), '-o', 'json']);
        if (! $result->ok) {
            return false;
        }

        foreach ((array) (json_decode($result->output, true)['items'] ?? []) as $item) {
            $isPod = ($item['kind'] ?? '') === 'Pod';
            if ($isPod && ! in_array($item['status']['phase'] ?? '', ['Pending', 'Running'], true)) {
                continue;
            }

            $podSpec = $isPod ? ($item['spec'] ?? []) : ($item['spec']['jobTemplate']['spec']['template']['spec'] ?? []);
            $secrets = [];
            foreach ($podSpec['containers'] ?? [] as $container) {
                foreach ($container['envFrom'] ?? [] as $source) {
                    $secrets[] = $source['secretRef']['name'] ?? null;
                }
                foreach ($container['env'] ?? [] as $variable) {
                    $secrets[] = $variable['valueFrom']['secretKeyRef']['name'] ?? null;
                }
            }

            if ($selector === null && ! in_array('laravel-secrets', $secrets, true)) {
                continue;
            }

            if (! in_array($secret, $secrets, true)) {
                return false;
            }

            // RFC 3339 UTC timestamps from the API compare correctly as strings.
            if ($isPod && strcmp((string) ($item['metadata']['creationTimestamp'] ?? ''), $created) < 0) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, string> */
    private function delivered(RedisLogin $login, string $password): array
    {
        $separate = ['REDIS_USERNAME' => $login->username, 'REDIS_PASSWORD' => $password];

        // A data app gets both forms and its index in the URL: package manifests read either.
        if ($login->podSelector !== null) {
            return $separate + ['REDIS_URL' => 'redis://'.rawurlencode($login->username).':'.rawurlencode($password).'@redis.'.PlexService::NAMESPACE.'.svc.cluster.local:6379/'.$login->index];
        }

        if ($login->redisUrl) {
            return ['REDIS_URL' => 'redis://'.rawurlencode($login->username).':'.rawurlencode($password).'@redis.'.PlexService::NAMESPACE.'.svc.cluster.local:6379'];
        }

        return $separate;
    }

    /** Log in with what the app was given, on its own index, and write a key that expires. */
    private function verify(RedisLogin $login): LoginResult
    {
        $kube = $this->kube();
        $where = "{$login->namespace}/{$login->secret}";

        if ($login->redisUrl) {
            $url = (string) $kube->secretValue($login->namespace, $login->secret, 'REDIS_URL');
            $username = rawurldecode((string) parse_url($url, PHP_URL_USER));
            $password = rawurldecode((string) parse_url($url, PHP_URL_PASS));
        } else {
            $username = (string) $kube->secretValue($login->namespace, $login->secret, 'REDIS_USERNAME');
            $password = (string) $kube->secretValue($login->namespace, $login->secret, 'REDIS_PASSWORD');
        }

        if ($username !== $login->username || $password === '') {
            return LoginResult::failed(LoginOwner::CLUSTER, 'check', "{$where} doesn't hold the login for '{$login->username}'.", $this->fix());
        }

        $attempt = $this->valkey("AUTH {$username} {$password}\nSELECT {$login->index}\nSET larakube:login-check 1 EX 30\n");
        $replies = $this->replies($attempt->output);

        if (! $attempt->ok || $replies !== ['OK', 'OK', 'OK']) {
            return LoginResult::failed(LoginOwner::CLUSTER, 'check', "The login in {$where} can't use index {$login->index}: ".$this->lastLine($attempt->error.$attempt->output), $this->fix());
        }

        return LoginResult::ok(LoginOwner::CLUSTER);
    }

    /**
     * Commands on stdin, so no password reaches a command line. Logs in as the admin first when
     * its password exists, and leaves that reply out. A failed admin login (one Valkey hasn't
     * loaded yet) leaves the connection on the default login, which is open in that case.
     */
    private function valkey(string $commands): KubectlResult
    {
        $admin = $this->adminPassword();
        $prefix = $admin !== null ? 'AUTH '.self::ADMIN_USER." {$admin}\n" : '';
        $result = $this->kube()->exec(PlexService::NAMESPACE, 'deploy/redis', ['valkey-cli'], $prefix.$commands, 'redis', 30);

        if ($prefix === '') {
            return $result;
        }

        $lines = explode("\n", ltrim($result->output, "\n"));
        array_shift($lines);

        return new KubectlResult($result->ok, implode("\n", $lines), $result->error);
    }

    private function adminPassword(): ?string
    {
        $password = $this->kube()->secretValue(PlexService::NAMESPACE, 'plex-admin', self::ADMIN_PASSWORD_KEY);

        return $password !== null && $password !== '' ? $password : null;
    }

    /** @param  array<string, string|null>  $values */
    private function saveOwner(array $values): void
    {
        $kube = $this->kube();
        if (! $kube->patchSecret(PlexService::NAMESPACE, self::OWNER_SECRET, $values)->ok) {
            $kube->putSecret(PlexService::NAMESPACE, self::OWNER_SECRET, array_filter($values, fn (?string $v): bool => $v !== null), ['app.kubernetes.io/managed-by' => 'larakube']);
        }
    }

    /** @return list<string> */
    private function replies(string $output): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", $output)), fn (string $line): bool => $line !== ''));
    }

    private function fix(): string
    {
        return 'Run the command that set up this login again (larakube plex:join for a project).';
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
