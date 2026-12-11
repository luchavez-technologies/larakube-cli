<?php

namespace App\Traits;

use App\Data\ToolInstance;
use App\Enums\ClusterTool;
use App\Enums\DatabaseDriver;
use App\Enums\StorageDriver;
use App\Services\Kubectl;
use App\Services\Redis\RedisLogins;
use App\Services\Storage\StorageLogins;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;

/**
 * The destructive half of removing a tenant from the Commons, shared by
 * plex:leave and plex:evict so both leave identical Commons state.
 */
trait RemovesPlexTenants
{
    /**
     * Dump the tenant database to a local file using the engine's own tool
     * (pg_dump / mysqldump, from the driver). Returns false (and writes no
     * destructive change) if the dump fails or is empty.
     */
    protected function backupTenantDatabase(string $ns, DatabaseDriver $driver, string $db, string $path): bool
    {
        $service = $driver->value;
        $cmd = $driver->commonsBackupCommand($db);
        $code = 0;
        $this->withSpin("Backing up database '{$db}'...", function () use ($ns, $service, $cmd, $path, &$code) {
            $code = Process::run(
                $this->plexKubectl().' exec -n '.escapeshellarg($ns).' deploy/'.$service.' -- '.
                'sh -c '.escapeshellarg($cmd).' > '.escapeshellarg($path),
            )->exitCode();

            return $code === 0;
        });

        return $code === 0 && file_exists($path) && filesize($path) > 0;
    }

    /**
     * Run the engine's drop SQL (DROP DATABASE + DROP login) in the Commons via
     * kubectl exec. SQL + admin client come from the DatabaseDriver enum.
     */
    protected function dropTenantDatabase(string $ns, DatabaseDriver $driver, string $db, string $tenant): bool
    {
        $sql = $driver->commonsDropSql($db, $tenant);
        if ($sql === null) {
            return true; // non-relational engine — nothing to drop.
        }

        $temporaryDirectory = (new TemporaryDirectory)->permission(0700)->deleteWhenDestroyed()->create();
        $tmp = $temporaryDirectory->path().'/drop.sql';
        file_put_contents($tmp, $sql);

        $service = $driver->value;
        $client = $driver->commonsAdminClient();
        $output = [];
        $code = 0;
        $this->withSpin("Dropping database '{$db}' and login '{$tenant}'...", function () use ($ns, $service, $client, $tmp, &$output, &$code) {
            $result = Process::run(
                $this->plexKubectl().' exec -i -n '.escapeshellarg($ns).' deploy/'.$service.' -- '.
                'sh -c '.escapeshellarg($client).' < '.escapeshellarg($tmp),
            );
            $code = $result->exitCode();
            $output = explode("\n", trim($result->output().$result->errorOutput()));

            return $code === 0;
        });

        $temporaryDirectory->delete();

        if ($code !== 0) {
            $this->laraKubeError('Could not drop the tenant database/login from the Commons.');
            foreach (array_slice($output, -4) as $line) {
                $this->laraKubeLine('    '.$line);
            }

            return false;
        }

        return true;
    }

    /**
     * Flush the tenant's Redis logical DB. Best-effort: the index itself is
     * freed by removing the tenant from the registry, so a failure here leaves
     * stale keys behind for the next tenant to inherit, not a lost slot.
     *
     * Skipped when the index still holds keys, because a registry row is not
     * proof of who is actually using an index. A client that connects without
     * SELECT lands on db0 whatever the registry says is allocated there, so a
     * dead tenant's row can name an index a LIVE tool is writing to — and
     * FLUSHDB would then take that tool's data on the way past. The registry
     * row is still removed, so the eviction completes; only the destructive
     * half is withheld.
     *
     * Deliberately NOT tied to the caller's --force, which means "skip the
     * confirmation": not flushing leaves stale keys for the next tenant, while
     * flushing wrongly loses a live tool's data, so the two do not belong
     * behind one flag. $force exists for plex:leave, where the tenant is the
     * caller's own and its keys are expected.
     */
    protected function flushTenantRedis(string $ns, int $redisIndex, bool $force = false): void
    {
        if (! $force && ($keys = $this->redisKeyCount($ns, $redisIndex)) !== 0) {
            $this->laraKubeWarn($keys < 0
                ? "Could not read Redis db {$redisIndex} — not flushing it."
                : "Redis db {$redisIndex} still holds {$keys} keys — not flushing it.");
            $this->line('  <fg=gray>The registry says this tenant owns it, but something is using it. Inspect before reusing:</>');
            $this->line("  <fg=gray>  redis-cli -n {$redisIndex} --scan | head</>");
            $this->line('  <fg=gray>Flush it by hand once you know what is in it.</>');

            return;
        }

        $this->withSpin("Flushing Redis db {$redisIndex}...", fn () => (new RedisLogins($this->plex()))->run("SELECT {$redisIndex}\nFLUSHDB\n"));
    }

    /** Keys currently in a logical DB, or -1 when Redis could not be asked. */
    protected function redisKeyCount(string $ns, int $redisIndex): int
    {
        $result = (new RedisLogins($this->plex()))->run("SELECT {$redisIndex}\nDBSIZE\n");

        if (! $result->ok) {
            return -1;
        }

        // Not a bare array_filter(): it would drop a reply of "0", an empty index.
        $lines = array_values(array_filter(array_map('trim', explode("\n", $result->output)), fn (string $line): bool => $line !== ''));
        $output = (string) end($lines);

        return is_numeric($output) ? (int) $output : -1;
    }

    /**
     * Delete the tenant's bucket from the Commons object store. Best-effort,
     * and a no-op when the recorded backend isn't a StorageDriver we know.
     */
    protected function deleteTenantBucket(string $ns, string $s3Service, string $bucket): void
    {
        $driver = StorageDriver::tryFrom($s3Service);

        if ($driver === null) {
            return;
        }

        $kube = Kubectl::fromPrefix($this->plexKubectl());
        $this->withSpin("Deleting object-storage bucket '{$bucket}'...", function () use ($kube, $ns, $s3Service, $driver, $bucket) {
            $last = null;
            foreach ($driver->commonsBucketDeleteSteps($bucket) as $args) {
                $last = $kube->exec($ns, 'deploy/'.$s3Service, $args);
            }

            return $last?->ok ?? true;
        });

        // The app's own key opened only this bucket, so it goes with it.
        (new StorageLogins($this->plex()))->revoke($driver, $bucket);
    }

    /**
     * Whether the tenant's database is actually present in the Commons engine.
     *
     * Returns null for "cannot tell" — the engine ships no catalogue query, or
     * the query itself failed. Callers must read null as "assume it is there",
     * so a genuinely broken dump still blocks a destructive run; only a
     * definite false means there is nothing to back up.
     */
    protected function tenantDatabaseExists(string $ns, DatabaseDriver $driver, string $db): ?bool
    {
        $list = $driver->commonsListDatabasesCommand();

        if ($list === '') {
            return null;
        }

        $result = Process::run(
            $this->plexKubectl().' exec -n '.escapeshellarg($ns).' deploy/'.$driver->value.' -- '.
            'sh -c '.escapeshellarg($list),
        );

        if (! $result->successful()) {
            return null;
        }

        $names = array_filter(array_map('trim', explode("\n", trim($result->output()))));

        return in_array($db, $names, true);
    }

    /**
     * Human-readable list of what a registry entry still holds, for the
     * "this is what eviction destroys" confirmation.
     *
     * $dbExists === false rewrites the database line rather than dropping it:
     * the entry is still being destroyed, and silently omitting the database
     * would read as "we deleted it" to anyone reviewing the output later.
     *
     * @param  array<string, mixed>  $entry
     * @return array<int, string>
     */
    protected function describeTenantAllocation(array $entry, string $tenant, ?bool $dbExists = null): array
    {
        $lines = [];
        $dbDriver = DatabaseDriver::tryFrom($entry['db_service'] ?? 'postgres') ?? DatabaseDriver::POSTGRESQL;

        if (! empty($entry['db'])) {
            $lines[] = $dbExists === false
                ? "{$dbDriver->getLabel()} login \"{$tenant}\" — its database \"{$entry['db']}\" is ALREADY GONE"
                : "{$dbDriver->getLabel()} database \"{$entry['db']}\" and login \"{$tenant}\" (all data)";
        }
        if (($entry['redis_index'] ?? null) !== null) {
            $lines[] = "Valkey logical DB {$entry['redis_index']} (flushed, then freed for reuse)";
        }
        if (! empty($entry['s3_bucket'])) {
            $lines[] = "Object-storage bucket \"{$entry['s3_bucket']}\" (all objects)";
        }

        $lines[] = 'the tenant entry in the Commons registry';

        return $lines;
    }

    /**
     * The registered Cluster Tool instance that owns $tenant, or null.
     *
     * The namespace guard below can only see PROJECT tenants: `namespace` is
     * written by plex:join and by nothing else, so for a Cluster Tool's
     * database, bucket or Redis tenant it is absent, the guard answers
     * "cannot tell", and the eviction proceeds over a live tool.
     *
     * This asks the other way round — every instance the tool registry knows
     * about, for the Commons resources it claims — so a tenant belonging to
     * something installed is recognised by ownership rather than by a name
     * pattern. A pre-rename tenant no current instance claims is not matched,
     * which is what keeps the leftovers of a naming migration evictable.
     */
    protected function tenantOwner(string $tenant): ?ToolInstance
    {
        $kubectl = $this->plexKubectl();

        foreach (ClusterTool::cases() as $tool) {
            foreach (ToolInstance::registered($kubectl, $tool) as $names) {
                $claimed = array_merge(
                    $names->commonsDatabases(),
                    $names->commonsBuckets(),
                    $names->commonsRedisTenants(),
                );

                if (in_array($tenant, $claimed, true)) {
                    return $names;
                }
            }
        }

        return null;
    }

    /**
     * Whether a tenant's recorded namespace still holds workloads — the only
     * evidence available that something might still be USING this tenant once
     * its project directory is gone.
     *
     * Registry entries written before `namespace` was recorded return null
     * ("cannot tell"), which callers must not read as "safe to evict".
     */
    protected function tenantNamespaceInUse(?string $namespace): ?bool
    {
        if ($namespace === null || $namespace === '') {
            return null;
        }

        $result = Process::run(
            $this->plexKubectl().' get deploy -n '.escapeshellarg($namespace).' -o name --ignore-not-found',
        );

        if (! $result->successful()) {
            return null; // namespace gone (or unreadable) — not proof of use.
        }

        return trim($result->output()) !== '';
    }
}
