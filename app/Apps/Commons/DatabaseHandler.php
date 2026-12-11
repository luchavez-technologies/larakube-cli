<?php

namespace App\Apps\Commons;

use App\Enums\DatabaseDriver;
use App\Services\Databases\DatabaseLogin;
use App\Services\Databases\DatabaseLogins;
use App\Services\Databases\LoginDelivery;
use App\Services\Databases\LoginResult;
use App\Services\PlexService;
use Closure;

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
        ];
    }
}
