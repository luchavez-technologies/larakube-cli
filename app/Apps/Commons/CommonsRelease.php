<?php

namespace App\Apps\Commons;

use App\Enums\DatabaseDriver;
use App\Enums\StorageDriver;
use App\Services\Databases\DatabaseLogins;
use App\Services\Kubectl;
use App\Services\PlexService;
use App\Services\Redis\RedisLogins;
use App\Services\Storage\StorageLogins;

/**
 * Gives back the Commons resources a removed data app held: its database and login, its Valkey
 * index and login, and its buckets and key, then frees their registry entries. Without this, a
 * removed app's entry outlives it and stands in for an app that no longer exists.
 */
final class CommonsRelease
{
    public function __construct(private readonly PlexService $plex) {}

    /**
     * Release each named tenant the Commons registry records. Safe to run again: a tenant
     * already released is not in the registry, so it is skipped.
     *
     * @param  list<string>  $tenants  from CommonsClaims::fromBindings()
     * @return array{released: list<string>, failed: array<string, string>}
     */
    public function release(array $tenants): array
    {
        $entries = $this->plex->registry()['tenants'] ?? [];
        $released = [];
        $failed = [];

        foreach ($tenants as $tenant) {
            $entry = $entries[$tenant] ?? null;
            if (! is_array($entry)) {
                continue;
            }

            $problem = $this->releaseOne($tenant, $entry);
            if ($problem !== null) {
                $failed[$tenant] = $problem;

                continue;
            }

            $this->plex->unregisterTenant($tenant);
            $released[] = $tenant;
        }

        return ['released' => $released, 'failed' => $failed];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return string|null why the tenant wasn't released, or null when it was
     */
    private function releaseOne(string $tenant, array $entry): ?string
    {
        $kube = Kubectl::fromPrefix($this->plex->kubectl());

        if (is_string($entry['db'] ?? null) && $entry['db'] !== '') {
            // Entries from before db_service recorded it are Postgres, the only engine then.
            $driver = DatabaseDriver::tryFrom((string) ($entry['db_service'] ?? 'postgres')) ?? DatabaseDriver::POSTGRESQL;
            $sql = $driver->commonsDropSql($entry['db'], $tenant);
            if ($sql !== null) {
                $dropped = $kube->exec(PlexService::NAMESPACE, 'deploy/'.$driver->value, ['sh', '-c', $driver->commonsAdminClient()], $sql);
                if (! $dropped->ok) {
                    $lines = array_values(array_filter(array_map('trim', explode("\n", $dropped->error.$dropped->output))));

                    return "its {$driver->getLabel()} database couldn't be dropped: ".(string) end($lines);
                }
            }

            // Its rotation record goes too, so nothing rotates a login that no longer exists.
            $kube->patchConfigMap(PlexService::NAMESPACE, DatabaseLogins::RECORD, ["{$driver->value}.{$tenant}" => null]);
        }

        if (is_int($entry['redis_index'] ?? null)) {
            $redis = new RedisLogins($this->plex);
            // Index 0 is where a client that never selects an index lands, so another app may
            // write there too: it's flushed only when empty, as plex:evict does.
            if ($entry['redis_index'] !== 0 || $this->redisKeys($redis, 0) === 0) {
                $redis->run("SELECT {$entry['redis_index']}\nFLUSHDB\n");
            }
            $redis->revoke($tenant);
        }

        if (is_string($entry['s3_bucket'] ?? null) && $entry['s3_bucket'] !== '') {
            $driver = StorageDriver::tryFrom((string) ($entry['s3_service'] ?? 'seaweedfs'));
            if ($driver !== null) {
                foreach ($driver->commonsBucketDeleteSteps($entry['s3_bucket']) as $args) {
                    $kube->exec(PlexService::NAMESPACE, 'deploy/'.$driver->value, $args);
                }
                (new StorageLogins($this->plex))->revoke($driver, $entry['s3_bucket']);
            }
        }

        return null;
    }

    /** Keys in a Valkey index, or -1 when Valkey couldn't be asked. */
    private function redisKeys(RedisLogins $redis, int $index): int
    {
        $result = $redis->run("SELECT {$index}\nDBSIZE\n");
        $lines = array_values(array_filter(array_map('trim', explode("\n", $result->output)), fn (string $line): bool => $line !== ''));
        $last = (string) end($lines);

        return $result->ok && is_numeric($last) ? (int) $last : -1;
    }
}
