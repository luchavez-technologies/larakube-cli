<?php

namespace App\Services\Redis;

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
 * Valkey's default login stays open until every Commons tool has a login of its own.
 */
final class RedisLogins
{
    public const OWNER_SECRET = 'plex-redis-users';

    public function __construct(private readonly PlexService $plex) {}

    /** Create or repair an app's login, deliver it, and prove it works. Safe to run any number of times. */
    public function ensure(RedisLogin $login): LoginResult
    {
        if (! $this->valkeyReadsUsers()) {
            return LoginResult::failed(LoginOwner::CLUSTER, 'owner', 'This Commons Valkey predates per-app logins.', 'larakube plex:init (it keeps existing data), then run this command again.');
        }

        $kube = $this->kube();
        $password = $kube->secretValue(PlexService::NAMESPACE, self::OWNER_SECRET, "{$login->username}.password");

        if ($password === null || $password === '') {
            $password = bin2hex(random_bytes(24));
        }

        $values = ["{$login->username}.password" => $password, "{$login->username}.db" => (string) $login->index];
        if (! $kube->patchSecret(PlexService::NAMESPACE, self::OWNER_SECRET, $values)->ok
            && ! $kube->putSecret(PlexService::NAMESPACE, self::OWNER_SECRET, $values, ['app.kubernetes.io/managed-by' => 'larakube'])->ok) {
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

        return $this->verify($login);
    }

    /** Remove an app's login from Valkey and the owner Secret. Safe to run when it's already gone. */
    public function revoke(string $username): void
    {
        $this->valkey("ACL DELUSER {$username}\n");
        $this->kube()->patchSecret(PlexService::NAMESPACE, self::OWNER_SECRET, ["{$username}.password" => null, "{$username}.db" => null]);
    }

    /** Whether the running Valkey builds its ACL file from the owner Secret. */
    public function valkeyReadsUsers(): bool
    {
        $volumes = $this->kube()->raw(['get', 'deploy', 'redis', '-n', PlexService::NAMESPACE, '-o', 'jsonpath={.spec.template.spec.volumes[*].secret.secretName}'])->output;

        return in_array(self::OWNER_SECRET, preg_split('/\s+/', trim($volumes)) ?: [], true);
    }

    /** @return array<string, string> */
    private function delivered(RedisLogin $login, string $password): array
    {
        if ($login->redisUrl) {
            return ['REDIS_URL' => 'redis://'.rawurlencode($login->username).':'.rawurlencode($password).'@redis.'.PlexService::NAMESPACE.'.svc.cluster.local:6379'];
        }

        return ['REDIS_USERNAME' => $login->username, 'REDIS_PASSWORD' => $password];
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
        $replies = array_values(array_filter(array_map('trim', explode("\n", $attempt->output))));

        if (! $attempt->ok || $replies !== ['OK', 'OK', 'OK']) {
            return LoginResult::failed(LoginOwner::CLUSTER, 'check', "The login in {$where} can't use index {$login->index}: ".$this->lastLine($attempt->error.$attempt->output), $this->fix());
        }

        return LoginResult::ok(LoginOwner::CLUSTER);
    }

    /** Commands on stdin, so no password reaches a command line. */
    private function valkey(string $commands): KubectlResult
    {
        return $this->kube()->exec(PlexService::NAMESPACE, 'deploy/redis', ['valkey-cli'], $commands, 'redis', 30);
    }

    private function fix(): string
    {
        return 'Run the command that set up this login again (larakube plex:join <environment> for a project).';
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
