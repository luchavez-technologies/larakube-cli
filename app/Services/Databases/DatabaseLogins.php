<?php

namespace App\Services\Databases;

use App\Enums\DatabaseDriver;
use App\Services\Kubectl;
use App\Services\PlexService;
use App\Traits\SyncsClusterSecrets;
use Closure;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;

/**
 * The one place that creates, delivers, rotates and checks a database login on the Commons
 * (ADR 0052). Each login has one owner, recorded in a ConfigMap next to the database, and only
 * the owner sets its password: OpenBao when it is installed, otherwise a Kubernetes Secret.
 * Every change ends with a real login using the password the app was given. Nothing falls back
 * to a password of its own when a step fails: the result names the step and the fix instead.
 */
final class DatabaseLogins
{
    use SyncsClusterSecrets;

    public const RECORD = 'larakube-database-logins';

    /** How often OpenBao rotates a login on a server. Local clusters only rotate on demand. */
    public const SERVER_ROTATION = '168h';

    /** A year: OpenBao needs a period, and a sleeping laptop must never wake to a rotated password. */
    public const LOCAL_ROTATION = '8760h';

    /** The OpenBao helpers come from command traits; this service has no options, so its input is empty. */
    protected InputInterface $input;

    /** @var list<string> What the OpenBao helpers reported, for the failure reason. */
    private array $notes = [];

    public function __construct(
        private readonly PlexService $plex,
        private readonly bool $localCluster,
    ) {
        $this->input = new ArrayInput([]);
    }

    /** Create or repair a login, deliver it, and prove it works. Safe to run any number of times. */
    public function ensure(DatabaseLogin $login): LoginResult
    {
        $record = $this->record($login);
        $owner = $record !== null ? LoginOwner::from($record['owner']) : null;

        if ($owner === null) {
            $owner = $this->openBaoInstalled() ? LoginOwner::OPENBAO : LoginOwner::CLUSTER;
        }

        $result = $owner === LoginOwner::OPENBAO ? $this->ensureWithOpenBao($login) : $this->ensureWithCluster($login);

        if ($result->ok) {
            $this->saveRecord($login, $owner);
        }

        return $result;
    }

    /** Read-only: does the password every delivery holds actually log in? */
    public function check(DatabaseLogin $login): LoginResult
    {
        $record = $this->record($login);
        if ($record === null) {
            return LoginResult::failed(null, 'record', "No login is recorded for '{$login->role}'.", $this->fixCommand($login));
        }

        return $this->verify($login, LoginOwner::from($record['owner']));
    }

    /** Change the password now, through the owner, then deliver and check it. */
    public function rotate(DatabaseLogin $login): LoginResult
    {
        $record = $this->record($login);
        if ($record === null) {
            return $this->ensure($login);
        }

        $owner = LoginOwner::from($record['owner']);

        if ($owner === LoginOwner::CLUSTER) {
            $this->kube()->putSecret(PlexService::NAMESPACE, $this->ownerSecret($login), ['password' => $this->newPassword()]);

            return $this->ensureWithCluster($login);
        }

        if (($ready = $this->openBaoReady($login)) !== null) {
            return $ready;
        }

        if (! $this->rotateStaticRole($this->plex->kubectl(), $login->staticRole())) {
            return $this->openBaoFailure('rotate', "OpenBao could not rotate '{$login->staticRole()}'", $login);
        }

        return $this->deliverWithOpenBao($login) ?? $this->verify($login, LoginOwner::OPENBAO);
    }

    /** The login recorded for this engine and role, rebuilt from its record, or null when there is none. */
    public function recorded(DatabaseDriver $driver, string $role): ?DatabaseLogin
    {
        $record = $this->recordAt($driver->value.'.'.$role);
        if ($record === null) {
            return null;
        }

        return new DatabaseLogin(
            driver: $driver,
            database: (string) ($record['database'] ?? $role),
            role: $role,
            deliveries: array_map(fn (array $d) => new LoginDelivery(
                namespace: (string) $d['namespace'],
                secret: (string) ($d['secret'] ?? 'database-login'),
                passwordKey: (string) ($d['password_key'] ?? 'DB_PASSWORD'),
                databaseUrl: (bool) ($d['database_url'] ?? false),
            ), array_values(array_filter((array) ($record['deliveries'] ?? []), 'is_array'))),
            openBaoRole: isset($record['static_role']) ? (string) $record['static_role'] : null,
        );
    }

    // The OpenBao helpers were written for commands. Here their messages become the failure reason.

    protected function laraKubeError(string $message): void
    {
        $this->notes[] = $message;
    }

    protected function laraKubeWarn(string $message): void
    {
        $this->notes[] = $message;
    }

    protected function laraKubeInfo(string $message): void {}

    protected function line(string $message): void {}

    protected function withSpin(string $label, Closure $callback): mixed
    {
        return $callback();
    }

    protected function option(string $key): mixed
    {
        return null;
    }

    protected function hasOption(string $key): bool
    {
        return false;
    }

    private function ensureWithOpenBao(DatabaseLogin $login): LoginResult
    {
        if (($ready = $this->openBaoReady($login)) !== null) {
            return $ready;
        }

        $sql = $this->plex->runLoginSql($login->driver, $login->database, $login->role, null, $login->withVector);
        if ($sql !== null && ! $sql->successful()) {
            return LoginResult::failed(LoginOwner::OPENBAO, 'database', $this->lastLine($sql->errorOutput().$sql->output()));
        }

        $kubectl = $this->plex->kubectl();
        $exists = $this->staticRoleExists($kubectl, $login->staticRole());
        if ($exists === null) {
            return $this->openBaoFailure('static-role', "Could not ask OpenBao about '{$login->staticRole()}'", $login);
        }

        // Registering a new static role makes OpenBao set the password in the database straight
        // away. OpenBao is the only writer from here on: the CLI never sets this password itself.
        if (! $exists && ! $this->registerStaticRole($kubectl, $login->staticRole(), 'plex-'.$login->driver->value, $login->role, $this->rotationPeriod())) {
            return $this->openBaoFailure('static-role', "OpenBao could not take over '{$login->role}'", $login);
        }

        if (($failed = $this->deliverWithOpenBao($login)) !== null) {
            return $failed;
        }

        $verified = $this->verify($login, LoginOwner::OPENBAO);
        if ($verified->ok) {
            return $verified;
        }

        // The database and OpenBao disagree, e.g. the Commons was rebuilt after the role was
        // registered. Repair through the owner: OpenBao sets a fresh password and it is re-delivered.
        if (! $this->rotateStaticRole($kubectl, $login->staticRole())) {
            return $this->openBaoFailure('rotate', "OpenBao could not reset '{$login->staticRole()}'", $login);
        }

        return $this->deliverWithOpenBao($login) ?? $this->verify($login, LoginOwner::OPENBAO);
    }

    private function ensureWithCluster(DatabaseLogin $login): LoginResult
    {
        $kube = $this->kube();
        $password = $kube->secretValue(PlexService::NAMESPACE, $this->ownerSecret($login), 'password');

        if ($password === null || $password === '') {
            $password = $this->newPassword();
            if (! $kube->putSecret(PlexService::NAMESPACE, $this->ownerSecret($login), ['password' => $password])->ok) {
                return LoginResult::failed(LoginOwner::CLUSTER, 'owner-secret', 'Could not save the password in '.PlexService::NAMESPACE.'/'.$this->ownerSecret($login).'.');
            }
        }

        $sql = $this->plex->runLoginSql($login->driver, $login->database, $login->role, $password, $login->withVector);
        if ($sql !== null && ! $sql->successful()) {
            return LoginResult::failed(LoginOwner::CLUSTER, 'database', $this->lastLine($sql->errorOutput().$sql->output()));
        }

        foreach ($login->deliveries as $delivery) {
            $values = [$delivery->passwordKey => $password];
            if ($delivery->databaseUrl) {
                $values['DATABASE_URL'] = (string) $login->driver->connectionUrl($login->role, $password, $login->host(), $login->database);
            }

            if (! $this->writeSecretKeys($delivery, $values)) {
                return LoginResult::failed(LoginOwner::CLUSTER, 'deliver', "Could not write {$delivery->namespace}/{$delivery->secret}.");
            }
        }

        return $this->verify($login, LoginOwner::CLUSTER);
    }

    /** Null when every delivery's ExternalSecret has synced the current password. */
    private function deliverWithOpenBao(DatabaseLogin $login): ?LoginResult
    {
        $kubectl = $this->plex->kubectl();

        foreach ($login->deliveries as $delivery) {
            $esName = $delivery->secret.'-db';
            $before = $this->externalSecretRefreshTime($kubectl, $delivery->namespace, $esName);

            if (! $this->writeSecretKeys($delivery, [])) {
                return LoginResult::failed(LoginOwner::OPENBAO, 'deliver', "Could not create {$delivery->namespace}/{$delivery->secret}.");
            }

            $manifest = view('k8s.openbao.eso-db-static', [
                'namespace' => $delivery->namespace,
                'openbaoServer' => $this->openBaoServerUrl($kubectl),
                'secretName' => $delivery->secret,
                'roleName' => $login->staticRole(),
                'passwordKey' => $delivery->passwordKey,
                'databaseUrlTemplate' => $delivery->databaseUrl ? $login->driver->connectionUrlTemplate($login->host(), $login->database) : null,
            ])->render();

            $applied = $this->kube()->apply($manifest, $delivery->namespace);
            if (! $applied->ok) {
                return LoginResult::failed(LoginOwner::OPENBAO, 'deliver', $this->lastLine($applied->error ?: $applied->output));
            }

            $this->forceExternalSecretReconcile($kubectl, $delivery->namespace, $esName);

            if (! $this->waitForExternalSecretSynced($kubectl, $delivery->namespace, $esName, $before, 60)) {
                $reason = trim($this->kube()->raw(['get', 'externalsecret', $esName, '-n', $delivery->namespace, '-o', 'jsonpath={.status.conditions[?(@.type=="Ready")].message}'])->output);

                return LoginResult::failed(
                    LoginOwner::OPENBAO,
                    'sync',
                    "The password did not sync into {$delivery->namespace}/{$delivery->secret}".($reason !== '' ? ": {$reason}" : '.'),
                    $kubectl." describe externalsecret {$esName} -n {$delivery->namespace}",
                );
            }
        }

        return null;
    }

    /** Log in with exactly what each delivery holds. DATABASE_URL must carry the same password. */
    private function verify(DatabaseLogin $login, LoginOwner $owner): LoginResult
    {
        $kube = $this->kube();

        foreach ($login->deliveries as $delivery) {
            $where = "{$delivery->namespace}/{$delivery->secret}";
            $password = $kube->secretValue($delivery->namespace, $delivery->secret, $delivery->passwordKey);

            if ($password === null || $password === '') {
                return LoginResult::failed($owner, 'check', "{$where} has no {$delivery->passwordKey}.", $this->fixCommand($login));
            }

            if ($delivery->databaseUrl) {
                $url = (string) $kube->secretValue($delivery->namespace, $delivery->secret, 'DATABASE_URL');
                if (rawurldecode((string) parse_url($url, PHP_URL_PASS)) !== $password) {
                    return LoginResult::failed($owner, 'check', "{$where} has a DATABASE_URL whose password doesn't match {$delivery->passwordKey}.", $this->fixCommand($login));
                }
            }

            $attempt = $this->plex->canLogIn($login->driver, $login->database, $login->role, $password);
            if (! $attempt->ok) {
                return LoginResult::failed($owner, 'check', "The password in {$where} doesn't log in to '{$login->database}': ".$this->lastLine($attempt->error ?: $attempt->output), $this->fixCommand($login));
            }
        }

        return LoginResult::ok($owner);
    }

    /** Null when OpenBao is unsealed and its database engine can manage this login. */
    private function openBaoReady(DatabaseLogin $login): ?LoginResult
    {
        $kubectl = $this->plex->kubectl();
        $ns = $this->secretsNamespace();

        if (! $this->secretsBackendReady($kubectl, $ns)) {
            return LoginResult::failed(LoginOwner::OPENBAO, 'openbao', 'OpenBao is installed but has not been set up yet.', 'larakube openbao:init');
        }

        $seal = $this->openBaoApi($kubectl, 'GET', '/v1/sys/seal-status');
        if ($seal === null) {
            return LoginResult::failed(
                LoginOwner::OPENBAO,
                'openbao',
                'OpenBao isn\'t answering'.($this->lastSecretsBackendError ? ": {$this->lastSecretsBackendError}" : '.'),
                'OpenBao may still be starting. Wait a minute, then run the same command again.',
            );
        }

        if (($seal['sealed'] ?? false) === true && ! $this->unsealOpenBao($kubectl, $ns)) {
            return LoginResult::failed(LoginOwner::OPENBAO, 'openbao', 'OpenBao is sealed and could not be unsealed automatically.', 'larakube secrets:unseal');
        }

        $engine = 'plex-'.$login->driver->value;
        $token = $this->readOpenBaoBootstrapSecret($kubectl, $ns, 'root-token');

        $ready = $this->mountDatabaseEngine($kubectl)
            && ($this->openBaoApi($kubectl, 'GET', "/v1/database/config/{$engine}", null, $token) !== null
                || (($root = $this->readDatabaseRootPassword($kubectl, $login->driver->value)) !== null
                    && $this->writeDatabaseEngineConfig($kubectl, $login->driver->value, $root)))
            && $this->ensureKubernetesAuthEnabled($kubectl)
            && $this->ensureDbStaticCredsReaderRole($kubectl);

        return $ready ? null : $this->openBaoFailure('openbao', "OpenBao's database engine could not be set up for {$login->driver->getLabel()}", $login);
    }

    private function openBaoInstalled(): bool
    {
        return $this->isSecretsInstalled($this->plex->kubectl(), $this->secretsNamespace());
    }

    /** @param  array<string, string>  $values */
    private function writeSecretKeys(LoginDelivery $delivery, array $values): bool
    {
        $kube = $this->kube();
        // During `larakube new` the login is set up before the app's first `up` creates its namespace.
        $kube->apply((string) json_encode(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => $delivery->namespace]]));
        $exists = trim($kube->raw(['get', 'secret', $delivery->secret, '-n', $delivery->namespace, '--ignore-not-found', '-o', 'name'])->output) !== '';

        if (! $exists) {
            return $kube->putSecret($delivery->namespace, $delivery->secret, $values, ['app.kubernetes.io/managed-by' => 'larakube'])->ok;
        }

        return $values === [] || $kube->patchSecret($delivery->namespace, $delivery->secret, $values)->ok;
    }

    /** @return array<string, mixed>|null */
    private function record(DatabaseLogin $login): ?array
    {
        return $this->recordAt($login->key());
    }

    /** @return array<string, mixed>|null */
    private function recordAt(string $key): ?array
    {
        $raw = $this->kube()->raw(['get', 'configmap', self::RECORD, '-n', PlexService::NAMESPACE, '--ignore-not-found', '-o', 'json'])->output;
        $data = json_decode($raw, true)['data'][$key] ?? null;
        $record = is_string($data) ? json_decode($data, true) : null;

        return is_array($record) && in_array($record['owner'] ?? null, ['openbao', 'cluster'], true) ? $record : null;
    }

    private function saveRecord(DatabaseLogin $login, LoginOwner $owner): void
    {
        $value = (string) json_encode([
            'owner' => $owner->value,
            'engine' => $login->driver->value,
            'database' => $login->database,
            'role' => $login->role,
            'static_role' => $owner === LoginOwner::OPENBAO ? $login->staticRole() : null,
            'deliveries' => array_map(fn (LoginDelivery $d) => $d->toArray(), $login->deliveries),
        ], JSON_UNESCAPED_SLASHES);

        $kube = $this->kube();
        if (! $kube->patchConfigMap(PlexService::NAMESPACE, self::RECORD, [$login->key() => $value])->ok) {
            $kube->putConfigMap(PlexService::NAMESPACE, self::RECORD, [$login->key() => $value]);
        }
    }

    private function openBaoFailure(string $step, string $what, DatabaseLogin $login): LoginResult
    {
        $detail = $this->lastSecretsBackendError ?? end($this->notes) ?: null;

        return LoginResult::failed(LoginOwner::OPENBAO, $step, $what.($detail ? ": {$detail}" : '.'), $this->fixCommand($login));
    }

    private function fixCommand(DatabaseLogin $login): string
    {
        return 'Run the command that set up this login again (larakube plex:join for a project, or the app\'s :init).';
    }

    private function rotationPeriod(): string
    {
        return $this->localCluster ? self::LOCAL_ROTATION : self::SERVER_ROTATION;
    }

    private function ownerSecret(DatabaseLogin $login): string
    {
        return 'login-'.str_replace(['_', '.'], '-', $login->driver->value.'-'.$login->role);
    }

    private function newPassword(): string
    {
        return bin2hex(random_bytes(16));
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
