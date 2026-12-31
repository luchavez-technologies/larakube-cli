<?php

namespace App\Apps\Commons;

use App\Enums\DatabaseDriver;
use App\Services\Databases\DatabaseLogin;
use App\Services\Databases\DatabaseLogins;
use App\Services\Databases\LoginDelivery;
use App\Services\Databases\LoginResult;
use App\Services\Kubectl;
use App\Services\PlexService;
use Closure;
use RuntimeException;

/**
 * A database of its own and a login of its own on the Commons Postgres, MySQL or MariaDB, through
 * DatabaseLogins (ADR 0052). Under `requires.database` the password goes to the app's own
 * `<name>-database` Secret (DB_PASSWORD and DATABASE_URL). Under the older `requires.postgres`
 * or `requires.mysql` it goes to the credentials Secret as `db-password`, which published
 * packages already read.
 */
final class DatabaseHandler implements CommonsHandler
{
    /** @var Closure(PlexService, DatabaseLogin, bool): LoginResult */
    private readonly Closure $ensure;

    /** @param  (Closure(PlexService, DatabaseLogin, bool): LoginResult)|null  $ensure */
    public function __construct(?Closure $ensure = null)
    {
        $this->ensure = $ensure ?? static fn (PlexService $plex, DatabaseLogin $login, bool $local): LoginResult => (new DatabaseLogins($plex, $local))->ensure($login);
    }

    public function allocate(CommonsRequest $request): array
    {
        $driver = DatabaseDriver::from($request->service);
        $tenant = $request->tenant();
        $own = $request->key === 'database';
        $secret = $own ? $request->secret('database') : $request->secret('credentials');
        $passwordKey = $own ? 'DB_PASSWORD' : 'db-password';

        $login = new DatabaseLogin(
            driver: $driver,
            database: $tenant,
            role: $tenant,
            deliveries: [new LoginDelivery(namespace: $request->namespace, secret: $secret, passwordKey: $passwordKey, databaseUrl: $own)],
        );

        $result = ($this->ensure)($request->plex, $login, $request->localCluster);
        if (! $result->ok) {
            throw CommonsRequest::failure("The {$driver->getLabel()} login for '{$tenant}'", $result);
        }

        $request->plex->registerTenantDatabase($tenant, $driver);
        $this->grantRoles($request, $driver, $tenant);
        $this->grantCreateDb($request, $driver, $tenant);
        $extra = $this->createExtra($request, $driver, $tenant);

        return [
            'source' => 'commons',
            'engine' => $driver->value,
            'database' => $tenant,
            'user' => $tenant,
            'host' => $login->host(),
            'port' => (string) $driver->dbPort(),
            'credentials_secret' => $secret,
            'password_secret_name' => $secret,
            'password_secret_key' => $passwordKey,
        ] + ($extra === [] ? [] : ['extra' => $extra]);
    }

    /**
     * `requires.database.extra`: more databases the app's own login owns, by the name the package
     * gives each. Safe to run again: one that exists is left as it is.
     *
     * @return array<string, string>
     */
    private function createExtra(CommonsRequest $request, DatabaseDriver $driver, string $tenant): array
    {
        $names = $request->key === 'database' ? $request->spec->extraDatabases() : [];
        if ($names !== [] && $driver !== DatabaseDriver::POSTGRESQL) {
            throw new RuntimeException("requires.{$request->key}.extra needs Postgres; the Commons chose {$driver->getLabel()}.");
        }

        $extra = [];
        foreach ($names as $name) {
            $database = $request->spec->commonsExtraDatabase($request->instance, $name);
            $result = $request->plex->runLoginSql($driver, $database, $tenant, null);
            if ($result === null || ! $result->successful()) {
                throw new RuntimeException("Creating the database '{$database}' failed: ".trim((string) ($result?->errorOutput() ?: $result?->output())));
            }
            $request->plex->registerTenantDatabase($database, $driver);
            $extra[$name] = $database;
        }

        return $extra;
    }

    /**
     * `requires.database.roles`: shared Postgres roles some apps' own migrations expect (Windmill's
     * windmill_admin and windmill_user). Each is created without login when missing and granted to
     * the app's login. A role that can log in is never granted, so no package can be handed another
     * tenant's login; the validator already limits names to `<slug>_…`.
     */
    private function grantRoles(CommonsRequest $request, DatabaseDriver $driver, string $tenant): void
    {
        $roles = (array) ($request->spec->requires[$request->key]['roles'] ?? []);
        if ($roles === []) {
            return;
        }
        if ($driver !== DatabaseDriver::POSTGRESQL) {
            throw new RuntimeException("requires.{$request->key}.roles needs Postgres; the Commons chose {$driver->getLabel()}.");
        }

        $sql = [];
        foreach ($roles as $role) {
            $role = (string) $role;
            $sql[] = "DO \$\$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = '{$role}') THEN CREATE ROLE \"{$role}\" NOLOGIN; END IF; "
                ."IF (SELECT rolcanlogin OR rolsuper FROM pg_roles WHERE rolname = '{$role}') THEN RAISE EXCEPTION 'role {$role} can log in, so it is not granted'; END IF; END \$\$;";
            $sql[] = "GRANT \"{$role}\" TO \"{$tenant}\";";
        }

        $result = Kubectl::fromPrefix($request->plex->kubectl())->exec(
            PlexService::NAMESPACE,
            'deploy/'.$driver->value,
            ['sh', '-c', $driver->commonsAdminClient()],
            stdin: implode("\n", $sql),
        );

        if (! $result->ok) {
            throw new RuntimeException('Granting the Postgres roles '.implode(', ', $roles)." to '{$tenant}' failed: ".trim($result->error ?: $result->output));
        }
    }

    /**
     * `requires.postgres.createdb`: grant CREATEDB to the tenant role when an app's startup init
     * unconditionally runs `CREATE DATABASE` (for example Zitadel's schema bootstrap).
     */
    private function grantCreateDb(CommonsRequest $request, DatabaseDriver $driver, string $tenant): void
    {
        if (! (bool) ($request->spec->requires[$request->key]['createdb'] ?? false)) {
            return;
        }
        if ($driver !== DatabaseDriver::POSTGRESQL) {
            throw new RuntimeException("requires.{$request->key}.createdb needs Postgres; the Commons chose {$driver->getLabel()}.");
        }

        $result = Kubectl::fromPrefix($request->plex->kubectl())->exec(
            PlexService::NAMESPACE,
            'deploy/'.$driver->value,
            ['sh', '-c', $driver->commonsAdminClient()],
            stdin: "ALTER ROLE \"{$tenant}\" CREATEDB;\n",
        );

        if (! $result->ok) {
            throw new RuntimeException("Granting CREATEDB to '{$tenant}' failed: ".trim($result->error ?: $result->output));
        }
    }
}
