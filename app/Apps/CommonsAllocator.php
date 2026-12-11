<?php

namespace App\Apps;

use App\Enums\DatabaseDriver;
use App\Enums\StorageDriver;
use App\Services\Databases\DatabaseLogin;
use App\Services\Databases\DatabaseLogins;
use App\Services\Databases\LoginDelivery;
use App\Services\Databases\LoginResult;
use App\Services\Kubectl;
use App\Services\PlexService;
use App\Services\Storage\StorageLogin;
use App\Services\Storage\StorageLogins;
use Closure;
use RuntimeException;

/**
 * Creates what a data app declares under `requires` on the Plex Commons: a database login
 * (through DatabaseLogins, ADR 0052), a Redis index, and a bucket with its own S3 key
 * (through StorageLogins, never the Commons admin key). Databases and Redis are named
 * AppSpec::commonsTenant(), the same `<slug>_<instance>` the built-in commands use, so
 * installing over a live install finds its data. Safe to run any number of times.
 */
final class CommonsAllocator
{
    /** The Commons services a data app can be given, and the database engine behind each. */
    private const DATABASES = ['postgres' => DatabaseDriver::POSTGRESQL, 'mysql' => DatabaseDriver::MYSQL];

    /** @var Closure(Kubectl): PlexService */
    private readonly Closure $plexFor;

    /** @var Closure(PlexService, DatabaseLogin, bool): LoginResult */
    private readonly Closure $ensureLogin;

    /** @var Closure(PlexService, StorageLogin): LoginResult */
    private readonly Closure $ensureStorageLogin;

    /**
     * @param  (Closure(Kubectl): PlexService)|null  $plexFor
     * @param  (Closure(PlexService, DatabaseLogin, bool): LoginResult)|null  $ensureLogin
     * @param  (Closure(PlexService, StorageLogin): LoginResult)|null  $ensureStorageLogin
     */
    public function __construct(?Closure $plexFor = null, ?Closure $ensureLogin = null, ?Closure $ensureStorageLogin = null)
    {
        $this->plexFor = $plexFor ?? static fn (Kubectl $kubectl): PlexService => new PlexService($kubectl->context);
        $this->ensureLogin = $ensureLogin ?? static fn (PlexService $plex, DatabaseLogin $login, bool $local): LoginResult => (new DatabaseLogins($plex, $local))->ensure($login);
        $this->ensureStorageLogin = $ensureStorageLogin ?? static fn (PlexService $plex, StorageLogin $login): LoginResult => (new StorageLogins($plex))->ensure($login);
    }

    /**
     * The bindings with every Commons service the app requires filled in. Services bound to an
     * external provider, and bindings the caller already supplied, are left as they are.
     *
     * @param  array<string, array<string, mixed>>  $bindings
     * @return array<string, array<string, mixed>>
     */
    public function allocate(Kubectl $kubectl, AppSpec $spec, string $namespace, string $instance, array $bindings, bool $localCluster): array
    {
        $wanted = $this->commonsServices($spec, $bindings);
        if ($wanted === []) {
            return $bindings;
        }

        $plex = ($this->plexFor)($kubectl);
        $commons = $plex->commonsSpec();
        $offered = $commons === null ? [] : $plex->enabledCommonsServices($commons);
        $tenant = $spec->commonsTenant($instance);

        foreach ($wanted as $service => $optional) {
            $storage = $service === 's3' ? $this->storageDriver($offered) : null;

            if ($service === 's3' ? $storage === null : ! in_array($service, $offered, true)) {
                if ($optional) {
                    continue;
                }

                throw new RuntimeException($commons === null
                    ? "{$spec->name} needs the Plex Commons ({$service}). Install Plex Commons on this server first."
                    : "{$spec->name} needs {$service} on the Plex Commons, which doesn't offer it yet. Add it on the Plex Commons page first.");
            }

            $bindings[$service] = match ($service) {
                'postgres', 'mysql' => $this->databaseLogin($plex, $spec, self::DATABASES[$service], $namespace, $instance, $tenant, $localCluster),
                'redis' => $this->redisIndex($plex, $tenant),
                's3' => $this->storageLogin($plex, $spec, $storage, $namespace, $instance),
            } + ($bindings[$service] ?? []);
        }

        return $bindings;
    }

    /**
     * The Commons services this app needs allocated, mapped to whether each is optional.
     *
     * @param  array<string, array<string, mixed>>  $bindings
     * @return array<string, bool>
     */
    private function commonsServices(AppSpec $spec, array $bindings): array
    {
        $wanted = [];

        foreach ($spec->requires as $service => $requirement) {
            $source = (string) ($bindings[$service]['source'] ?? $requirement['source'] ?? 'commons');
            if ($source !== 'commons') {
                continue;
            }

            $optional = (bool) ($requirement['optional'] ?? false);

            // The caller already chose where this lives (for example Cloud adopting a live install).
            if (isset($bindings[$service]['database']) || isset($bindings[$service]['db_index']) || isset($bindings[$service]['bucket'])) {
                continue;
            }

            if (isset(self::DATABASES[$service]) || $service === 'redis' || $service === 's3') {
                $wanted[$service] = $optional;
            }
        }

        return $wanted;
    }

    /** @return array<string, mixed> */
    private function databaseLogin(PlexService $plex, AppSpec $spec, DatabaseDriver $driver, string $namespace, string $instance, string $tenant, bool $localCluster): array
    {
        $login = new DatabaseLogin(
            driver: $driver,
            database: $tenant,
            role: $tenant,
            deliveries: [new LoginDelivery(
                namespace: $namespace,
                secret: $spec->tokenName('credentials', $instance),
                passwordKey: 'db-password',
            )],
        );

        $result = ($this->ensureLogin)($plex, $login, $localCluster);
        if (! $result->ok) {
            $fix = $result->fix !== null ? " Fix: {$result->fix}" : '';

            throw new RuntimeException("The {$driver->getLabel()} login for '{$tenant}' isn't working ({$result->failedStep}): {$result->reason}{$fix}");
        }

        $plex->registerTenantDatabase($tenant, $driver);

        return ['source' => 'commons', 'database' => $tenant, 'user' => $tenant];
    }

    /** @return array<string, mixed> */
    private function redisIndex(PlexService $plex, string $tenant): array
    {
        $index = $plex->allocateRedisIndex($tenant);
        if ($index === null) {
            throw new RuntimeException("The Plex Commons has no free Redis index left for '{$tenant}'.");
        }

        return ['source' => 'commons', 'db_index' => $index];
    }

    /**
     * The app's own bucket and an S3 key allowed on it alone, delivered to its own Secret.
     *
     * @return array<string, mixed>
     */
    private function storageLogin(PlexService $plex, AppSpec $spec, StorageDriver $driver, string $namespace, string $instance): array
    {
        $bucket = $spec->commonsBucket($instance);

        $created = $plex->createBucket($driver, $bucket);
        if (! $created->successful()) {
            $output = trim($created->errorOutput().$created->output());
            $lines = explode("\n", $output);

            throw new RuntimeException("Could not create the storage bucket '{$bucket}' on the Plex Commons: ".end($lines));
        }

        $plex->registerTenantStorage($bucket, $driver);

        $secret = $spec->tokenName('storage', $instance);
        $result = ($this->ensureStorageLogin)($plex, new StorageLogin($driver, $bucket, $namespace, $secret));
        if (! $result->ok) {
            $fix = $result->fix !== null ? " Fix: {$result->fix}" : '';

            throw new RuntimeException("The storage key for '{$bucket}' isn't working ({$result->failedStep}): {$result->reason}{$fix}");
        }

        $endpoints = $plex->s3Endpoints($driver);

        return [
            'source' => 'commons',
            'bucket' => $bucket,
            'host' => $driver->value.'.'.PlexService::NAMESPACE.'.svc.cluster.local',
            'port' => (string) $driver->port(),
            'internal_url' => $endpoints['internal'],
            'public_url' => $endpoints['public'],
            'credentials_secret' => $secret,
        ];
    }

    /**
     * The Commons storage backend a data app's bucket goes on: the first one the Commons runs.
     *
     * @param  list<string>  $offered
     */
    private function storageDriver(array $offered): ?StorageDriver
    {
        foreach (StorageDriver::cases() as $driver) {
            if (in_array($driver->commonsServiceName(), $offered, true)) {
                return $driver;
            }
        }

        return null;
    }
}
