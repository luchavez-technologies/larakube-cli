<?php

namespace App\Commands\Plex;

use App\Data\ConfigData;
use App\Enums\DatabaseDriver;
use App\Enums\StorageDriver;
use App\Services\Kubectl;
use App\Services\Redis\RedisLogin;
use App\Services\Redis\RedisLogins;
use App\Services\Storage\StorageLogin;
use App\Traits\InteractsWithPlex;
use App\Traits\InteractsWithProjectConfig;
use App\Traits\LaraKubeOutput;
use App\Traits\RemovesPlexTenants;
use App\Traits\ResolvesEnvironmentContext;
use Illuminate\Support\Facades\Process;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

use LaravelZero\Framework\Commands\Command;
use Spatie\TemporaryDirectory\TemporaryDirectory;

class PlexLeaveCommand extends Command
{
    use InteractsWithPlex, InteractsWithProjectConfig, LaraKubeOutput, RemovesPlexTenants, ResolvesEnvironmentContext;

    protected $signature = 'plex:leave
        {environment? : Environment to remove from the Commons — "local" (default) or a cloud environment. Omit to be prompted.}
        {--context= : Target a specific kube-context (defaults to the environment\'s saved target, or the current context for local)}
        {--service=* : Specific service(s) to disconnect (e.g. postgres, redis, seaweedfs). Omit to disconnect all.}
        {--backup= : Path for the pre-drop pg_dump backup (default: ./<tenant>-commons-<env>.sql)}
        {--no-backup : Skip the safety backup before dropping (dangerous)}
        {--restore : Phase 2 — copy Commons data into the now-live self-hosted pod(s), then finish leaving}
        {--force : Skip the name confirmation}';

    protected $description = 'Remove this project from the shared Commons (drops its tenant database/role)';

    /**
     * Leaving is two phases, because the self-hosted pod(s) don't even exist
     * yet when you first decide to leave (they were dropped from the
     * manifests when you joined):
     *
     *   1. `plex:leave {env}` — clears the plex/managed markers + regenerates
     *      manifests so self-hosted service(s) come back. Touches NOTHING on
     *      the Commons side yet. Tells you to redeploy.
     *   2. `plex:leave {env} --restore` (after redeploying) — verifies the
     *      self-hosted pod(s) are actually Ready, copies the Commons data
     *      INTO them, and only once that succeeds does the destructive
     *      Commons-side drop/flush/delete + registry removal happen. Same
     *      "never destroy the source until the copy is verified" rule
     *      plex:migrate follows, just in the opposite direction.
     */
    public function handle(): int
    {
        $this->renderHeader();
        $this->laraKubeInfo('LaraKube Plex — Leave the Commons');

        if (! $this->isLaraKubeProject()) {
            return 1;
        }

        $projectPath = getcwd();
        $config = $this->getProjectConfig($projectPath);
        if (! $config) {
            return 1;
        }

        $env = $this->resolvePlexEnvironment($config);
        if ($env === 'local') {
            $this->laraKubeWarn('You are leaving Plex in a local environment.');
            $this->line('  <fg=gray>Its Commons data outlives <fg=yellow>larakube down</>; <fg=yellow>larakube down --full</> or <fg=yellow>--vols</> evicts it.</>');
            $this->newLine();

            if (! $this->option('force') && ! $this->option('no-interaction') && ! confirm('Continue anyway?', false)) {
                return 0;
            }
        }

        $appName = $config->getName();
        $tenant = $this->plexTenantIdentifier($appName, $env);

        // Target the env's own Commons context (no switching); fall back to the
        // current context if no deploy target is recorded. --context always wins.
        $context = $this->contextOverrideOr($config, $env);
        $this->plexContext = $context;

        if (! $this->plexContextReachable()) {
            $this->laraKubeError('The '.($context ? "context '{$context}'" : 'current context').' is unreachable.');

            return 1;
        }

        // Tenant must be registered in this Commons.
        $registry = $this->getRegistry();
        if (! isset($registry['tenants'][$tenant])) {
            $this->laraKubeInfo("'{$tenant}' is not a tenant of this Commons — nothing to do.");

            return 0;
        }

        $entry = $registry['tenants'][$tenant];
        $db = $entry['db'] ?? null;
        $redisIndex = $entry['redis_index'] ?? null;
        $s3Bucket = $entry['s3_bucket'] ?? null;
        $s3Service = $entry['s3_service'] ?? 'seaweedfs';
        // Which engine holds the tenant DB — legacy entries predate db_service,
        // so default to Postgres (the only Commons backend back then).
        $dbDriver = DatabaseDriver::tryFrom($entry['db_service'] ?? 'postgres') ?? DatabaseDriver::POSTGRESQL;
        $namespace = $config->getNamespace($env);
        $storage = $config->getObjectStorage();

        $plexServices = $config->getPlex($env);
        $serviceOption = array_filter((array) $this->option('service'));

        $targetServices = [];
        if (! empty($serviceOption)) {
            foreach ($serviceOption as $svc) {
                $normalized = strtolower(trim((string) $svc));
                $normalized = match ($normalized) {
                    'database', 'db', 'postgresql' => $entry['db_service'] ?? 'postgres',
                    'cache' => 'redis',
                    'storage', 's3' => $entry['s3_service'] ?? 'seaweedfs',
                    'search' => 'meilisearch',
                    default => $normalized,
                };
                $targetServices[] = $normalized;
            }
            $targetServices = array_values(array_unique($targetServices));
        } elseif (count($plexServices) > 1 && ! $this->option('force') && ! $this->option('no-interaction') && ! (bool) $this->option('restore')) {
            $options = ['all' => 'All services ('.implode(', ', $plexServices).')'];
            foreach ($plexServices as $svc) {
                $options[$svc] = ucfirst($svc).' only';
            }
            $chosen = select(
                label: 'Which Commons service(s) would you like to disconnect?',
                options: $options,
                default: 'all',
            );
            if ($chosen !== 'all') {
                $targetServices = [$chosen];
            } else {
                $targetServices = $plexServices;
            }
        } else {
            $targetServices = $plexServices;
        }

        $leaveDb = in_array($dbDriver->value, $targetServices, true) || in_array('database', $targetServices, true) || in_array('postgres', $targetServices, true) || in_array('mysql', $targetServices, true) || in_array('mariadb', $targetServices, true)
            ? $db
            : null;

        $leaveRedis = in_array('redis', $targetServices, true) || in_array('cache', $targetServices, true)
            ? $redisIndex
            : null;

        $leaveS3 = in_array('seaweedfs', $targetServices, true) || in_array('storage', $targetServices, true) || in_array('s3', $targetServices, true)
            ? $s3Bucket
            : null;

        // The project's files already moved to an outside bucket (storage:connect): there is no pod of its
        // own to copy them back to, and the outside bucket must stay connected.
        if ($leaveS3 !== null && $config->storesFilesOutside($env)) {
            if ($leaveDb !== null || $leaveRedis !== null) {
                $this->laraKubeError("This project's files are in an outside bucket. Remove their old copy by itself: larakube plex:leave {$env} --service=storage");

                return 1;
            }

            return $this->removeOldFiles($config, $env, $tenant, $appName, $registry, $s3Service, $leaveS3);
        }

        $this->line("  <fg=gray>Tenant:</> <fg=cyan>{$tenant}</>  <fg=gray>env:</> <fg=cyan>{$env}</>  <fg=gray>context:</> <fg=cyan>".($context ?: 'current').'</>');
        if (count($targetServices) < count($plexServices)) {
            $this->line('  <fg=gray>Disconnecting service(s):</> <fg=yellow>'.implode(', ', $targetServices).'</>');
        }

        // Like plex:join's "migrate now?" — if the self-hosted service(s) are
        // ALREADY back and Ready (you already ran step 1 + redeployed, maybe
        // in an earlier run), proactively offer to finish right now instead
        // of requiring you to remember the --restore flag exists.
        $shouldRestore = (bool) $this->option('restore');

        if (! $shouldRestore) {
            $targets = array_values(array_filter([
                $leaveDb ? $dbDriver->value : null,
                $leaveS3 && $storage !== null ? $storage->value : null,
            ]));

            if (! empty($targets) && $this->allSelfHostedReady($targets, $namespace)) {
                $this->laraKubeInfo('Self-hosted service(s) already look up and Ready.');
                $shouldRestore = confirm('Restore the Commons data now and finish leaving?', true);
            }
        }

        return $shouldRestore
            ? $this->finishLeaving($config, $env, $tenant, $appName, $namespace, $registry, $leaveDb, $dbDriver, $leaveRedis, $leaveS3, $s3Service, $targetServices)
            : $this->prepareToLeave($config, $projectPath, $env, $tenant, $appName, $leaveDb, $dbDriver, $leaveRedis, $leaveS3, $targetServices);
    }

    /**
     * Phase 1: warn what leaving will eventually do, then clear the
     * plex/managed markers and regenerate manifests so the self-hosted
     * service(s) come back. The Commons itself is untouched.
     *
     * @param  list<string>  $targetServices
     */
    protected function prepareToLeave(
        ConfigData $config,
        string $projectPath,
        string $env,
        string $tenant,
        string $appName,
        ?string $db,
        DatabaseDriver $dbDriver,
        ?int $redisIndex,
        ?string $s3Bucket,
        array $targetServices = [],
    ): int {
        $this->laraKubeWarn('Leaving will eventually PERMANENTLY drop this tenant\'s service(s) from the Commons:');
        if ($db) {
            $this->laraKubeLine("    • {$dbDriver->getLabel()} database \"{$db}\" and login \"{$tenant}\" (all data)");
        }
        if ($redisIndex !== null) {
            $this->laraKubeLine("    • Redis logical DB {$redisIndex} (flushed)");
        }
        if ($s3Bucket) {
            $this->laraKubeLine("    • Object-storage bucket \"{$s3Bucket}\" (all objects)");
        }
        $remainingServices = array_diff($config->getPlex($env), $targetServices);
        if (empty($remainingServices)) {
            $this->laraKubeLine('    • the tenant entry in the Commons registry');
        } else {
            $this->laraKubeLine('    • (retaining remaining Commons services: '.implode(', ', $remainingServices).')');
        }
        $this->laraKubeLine('  ...but NOT yet. This step only brings the self-hosted service(s) back; the');
        $this->laraKubeLine('  Commons is only touched (and only after copying its data back) in step 2.');
        $this->laraKubeNewLine();

        if (! $this->option('force')) {
            $confirm = text(label: "To confirm, type the app name '{$appName}':", required: true);
            if ($confirm !== $appName) {
                $this->laraKubeError('Name mismatch. Leave aborted.');

                return 1;
            }
        }

        $this->clearPlexMarkers($projectPath, $config, $env, $targetServices);

        $this->laraKubeNewLine();
        $this->laraKubeInfo('Regenerating manifests so the self-hosted service(s) come back...');
        if ($this->callSilent('heal', ['--force' => true]) !== 0) {
            $this->laraKubeWarn('Could not auto-regenerate manifests. Run `larakube heal --force` yourself.');
        }

        $this->laraKubeNewLine();
        $this->laraKubeInfo('✅ Step 1 done — nothing on the Commons has been touched yet.');
        $this->line('  Next:');
        $this->line('    1. '.($env === 'local'
            ? '<fg=yellow>larakube up</>'
            : "<fg=yellow>larakube cloud:deploy {$env}</>").' — bring the self-hosted service(s) back online.');
        $this->line("    2. Once it's Ready: <fg=yellow>larakube plex:leave {$env} --restore</> — copies the Commons data back, then finishes leaving.");

        return 0;
    }

    /**
     * Phase 2: verify the self-hosted pod(s) exist and are Ready, copy the
     * Commons data INTO them, then (only once that succeeds) do the
     * destructive Commons-side drop/flush/delete + registry removal.
     */
    protected function finishLeaving(
        ConfigData $config,
        string $env,
        string $tenant,
        string $appName,
        string $namespace,
        array $registry,
        ?string $db,
        DatabaseDriver $dbDriver,
        ?int $redisIndex,
        ?string $s3Bucket,
        string $s3Service,
        array $targetServices = [],
    ): int {
        $ns = $this->plexNamespace();
        $storage = $config->getObjectStorage();

        // Nowhere to restore into unless the self-hosted pod(s) are actually
        // up — verify before touching anything.
        $targets = array_filter([
            $db ? $dbDriver->value : null,
            $s3Bucket && $storage !== null ? $storage->value : null,
        ]);

        foreach ($targets as $podName) {
            if (! $this->deployReady($podName, $namespace)) {
                $this->laraKubeError("Self-hosted '{$podName}' isn't Ready yet in '{$namespace}'.");
                $this->laraKubeLine('  Redeploy first ('.($env === 'local' ? 'larakube up' : "larakube cloud:deploy {$env}").') and wait for it to come up, then retry.');

                return 1;
            }
        }

        if ($this->appStillDeployed($config, $env)) {
            $this->laraKubeWarn("Heads up: '{$appName}' still appears deployed in '{$namespace}'.");
            $this->laraKubeLine('  Its pods may still be pointed at the Commons mid-restore — consider tearing it down first.');
            $this->laraKubeNewLine();
        }

        if (! $this->option('force')) {
            $this->laraKubeWarn('This will copy the Commons data back, then PERMANENTLY drop this tenant from the Commons.');
            $confirm = text(label: "To confirm, type the app name '{$appName}':", required: true);
            if ($confirm !== $appName) {
                $this->laraKubeError('Name mismatch. Leave aborted.');

                return 1;
            }
        }

        // 1. Restore the database Commons -> self-hosted.
        if ($db && ! $this->restoreDatabaseToSelfHosted($namespace, $ns, $dbDriver, $db)) {
            $this->laraKubeError('Restoring the database into the self-hosted pod failed — aborting before touching the Commons.');

            return 1;
        }

        // 2. Restore object storage Commons -> self-hosted.
        if ($s3Bucket && $storage !== null && ! $this->restoreStorageToSelfHosted($namespace, $ns, $storage, $s3Bucket)) {
            $this->laraKubeError('Restoring object storage into the self-hosted pod failed — aborting before touching the Commons.');

            return 1;
        }

        if ($db || $s3Bucket) {
            $this->laraKubeInfo('Commons data copied back to the self-hosted service(s).');
        }

        // 3. Safety backup of the Commons copy before dropping it — an
        //    independent artifact even after the restore above.
        if ($db && ! $this->option('no-backup')) {
            $backupPath = $this->option('backup') ?: getcwd()."/{$tenant}-commons-{$env}.sql";
            if (! $this->backupTenantDatabase($ns, $dbDriver, $db, $backupPath)) {
                $this->laraKubeError('Backup failed — aborting before any destructive change. Re-run with --no-backup to skip (dangerous).');

                return 1;
            }
            $this->line("  <fg=gray>Backed up to</> {$backupPath}");
        }

        // 4. Drop the tenant's database + login from its Commons engine.
        if ($db && ! $this->dropTenantDatabase($ns, $dbDriver, $db, $tenant)) {
            return 1;
        }

        // 5. Flush the tenant's Redis logical DB (best-effort — index is freed
        //    by the registry removal regardless).
        //
        //    Forced, unlike plex:evict: this tenant belongs to the project
        //    running the command and its contents were mirrored back in step 4,
        //    so keys being present is the expected state rather than evidence
        //    of a squatter. Leaving them would hand the next tenant a dirty
        //    index.
        if ($redisIndex !== null) {
            $this->flushTenantRedis($ns, $redisIndex, force: true);
            // Its login opened only this index, so it goes too.
            (new RedisLogins($this->plex()))->revoke($tenant);
        }

        // 6. Delete the tenant's S3 bucket from the Commons (best-effort) —
        //    now that its contents are safely mirrored back.
        if ($s3Bucket) {
            $this->deleteTenantBucket($ns, $s3Service, $s3Bucket);
        }

        // The app's pods load these Secrets last, so left behind they would keep
        // overriding the self-hosted credentials with the dropped Commons ones.
        $leftovers = array_values(array_filter([
            $db ? 'database-login' : null,
            $s3Bucket ? StorageLogin::DELIVERY_SECRET : null,
            $redisIndex !== null ? RedisLogin::DELIVERY_SECRET : null,
        ]));
        if ($leftovers !== []) {
            Kubectl::fromPrefix($this->plexKubectl())->raw(['delete', 'secret', ...$leftovers, '-n', $namespace, '--ignore-not-found']);
        }

        // 7. Update or remove the tenant from the Commons registry.
        if ($db) {
            unset($registry['tenants'][$tenant]['db'], $registry['tenants'][$tenant]['db_service']);
        }
        if ($redisIndex !== null) {
            unset($registry['tenants'][$tenant]['redis_index']);
        }
        if ($s3Bucket) {
            unset($registry['tenants'][$tenant]['s3_bucket'], $registry['tenants'][$tenant]['s3_service']);
        }

        $hasRemaining = ! empty($registry['tenants'][$tenant]['db'])
            || isset($registry['tenants'][$tenant]['redis_index'])
            || ! empty($registry['tenants'][$tenant]['s3_bucket']);

        if (! $hasRemaining) {
            $this->saveRegistry($this->registryRemove($registry, $tenant));
            $this->line("  <fg=gray>Removed</> {$tenant} <fg=gray>from the Commons registry.</>");
        } else {
            $this->saveRegistry($registry);
            $this->line("  <fg=gray>Updated</> {$tenant} <fg=gray>in the Commons registry (remaining services preserved).</>");
        }

        $this->printNext($env, $appName);

        return 0;
    }

    /**
     * Whether every given self-hosted deployment already has a Ready replica
     * — used to proactively offer --restore's behavior the moment it's
     * actually possible, without requiring the flag to be remembered.
     *
     * @param  array<int, string>  $podNames
     */
    protected function allSelfHostedReady(array $podNames, string $namespace): bool
    {
        foreach ($podNames as $podName) {
            if (! $this->deployReady($podName, $namespace)) {
                return false;
            }
        }

        return true;
    }

    /** Whether a deployment has at least one Ready replica in the namespace. */
    protected function deployReady(string $podName, string $namespace): bool
    {
        $ready = trim(Process::run(
            $this->plexKubectl().' get deploy '.escapeshellarg($podName).
            ' -n '.escapeshellarg($namespace).' -o jsonpath='.escapeshellarg('{.status.readyReplicas}'),
        )->output());

        return $ready !== '' && (int) $ready >= 1;
    }

    /**
     * Copy the Commons tenant database into the self-hosted pod's own
     * "laravel" database — dump from Commons to a local staging file (also
     * doubles as an artifact if anything goes wrong), then restore into the
     * self-hosted pod. Mirrors plex:migrate's dump/restore, reversed.
     */
    protected function restoreDatabaseToSelfHosted(string $namespace, string $ns, DatabaseDriver $driver, string $db): bool
    {
        $dumpTemporaryDirectory = (new TemporaryDirectory)->permission(0700)->deleteWhenDestroyed()->create();
        $dumpFile = $dumpTemporaryDirectory->path().'/dump.sql';
        $dumpCode = 0;

        $this->withSpin("Dumping tenant database '{$db}' from the Commons...", function () use ($ns, $driver, $db, $dumpFile, &$dumpCode) {
            $dumpCode = Process::run(
                $this->plexKubectl().' exec -n '.escapeshellarg($ns).' deploy/'.$driver->value.
                ' -- sh -c '.escapeshellarg($driver->commonsBackupCommand($db)).
                ' > '.escapeshellarg($dumpFile),
            )->exitCode();

            return $dumpCode === 0;
        });

        if ($dumpCode !== 0 || ! file_exists($dumpFile) || filesize($dumpFile) === 0) {
            $dumpTemporaryDirectory->delete();

            return false;
        }

        $restoreCode = 0;
        $this->withSpin("Restoring into the self-hosted {$driver->getLabel()}...", function () use ($namespace, $driver, $dumpFile, &$restoreCode) {
            $restoreCode = Process::run(
                $this->plexKubectl().' exec -i -n '.escapeshellarg($namespace).' deploy/'.$driver->value.
                ' -- sh -c '.escapeshellarg($driver->selfHostedRestoreCommand()).
                ' < '.escapeshellarg($dumpFile),
            )->exitCode();

            return $restoreCode === 0;
        });

        $dumpTemporaryDirectory->delete();

        return $restoreCode === 0;
    }

    /**
     * Pull a Commons tenant bucket's contents back into the self-hosted
     * "laravel" bucket. Backends without a migrate path (isMigratable()
     * false) can't be automated — warns and lets leaving continue rather
     * than blocking on a backend we have no way to copy.
     */
    protected function restoreStorageToSelfHosted(string $namespace, string $ns, StorageDriver $storage, string $bucket): bool
    {
        if (! $storage->isMigratable()) {
            $this->laraKubeWarn("'{$storage->getLabel()}' has no restore path yet — pull bucket '{$bucket}' back manually before it's dropped from the Commons.");

            return true;
        }

        $creds = $this->readCommonsS3Credentials();
        if ($creds === null) {
            $this->laraKubeError('Commons S3 credentials (plex-admin) not found.');

            return false;
        }

        $commonsHost = "{$storage->commonsServiceName()}.{$ns}.svc.cluster.local:{$storage->port()}";
        $cmd = $storage->commonsToSelfHostedMirrorCommand($bucket, $commonsHost, $creds['access'], $creds['secret']);

        if ($cmd === null) {
            return false;
        }

        $code = 0;
        $this->withSpin("Mirroring bucket '{$bucket}' back to the self-hosted {$storage->getLabel()}...", function () use ($namespace, $storage, $cmd, &$code) {
            $code = Process::run(
                $this->plexKubectl().' exec -n '.escapeshellarg($namespace).' deploy/'.$storage->value.
                ' -- sh -c '.escapeshellarg($cmd),
            )->exitCode();

            return $code === 0;
        });

        return $code === 0;
    }

    /**
     * Whether the app still has deployments in its env namespace (a hint to tear
     * the app down before dropping the data it points at).
     */
    protected function appStillDeployed(ConfigData $config, string $env): bool
    {
        return trim(Process::run(
            $this->plexKubectl().' get deploy -n '.escapeshellarg($config->getNamespace($env)).' -o name',
        )->output()) !== '';
    }

    /**
     * Drop the env's plex marker and remove the Commons services from its managed
     * list, so a later heal/regenerate stops treating them as Commons-backed.
     *
     * @param  list<string>  $leavingServices
     */
    protected function clearPlexMarkers(string $projectPath, ConfigData $config, string $env, array $leavingServices = []): void
    {
        $plexServices = $config->getPlex($env);
        if (empty($plexServices)) {
            return;
        }

        if (empty($leavingServices)) {
            $leavingServices = $plexServices;
        }

        $data = $config->toArray();
        $data['environments'][$env]['managed'] = array_values(array_diff(
            $data['environments'][$env]['managed'] ?? [],
            $leavingServices,
        ));
        $data['environments'][$env]['plex'] = array_values(array_diff(
            $data['environments'][$env]['plex'] ?? [],
            $leavingServices,
        ));
        ConfigData::from($data)->saveToFile($projectPath);

        $this->line('  <fg=gray>Cleared plex/managed markers in .larakube.json for:</> '.implode(', ', $leavingServices));
    }

    protected function printNext(string $env, string $appName): void
    {
        $this->laraKubeNewLine();
        $this->laraKubeInfo("✅ '{$appName}' has left the Commons.");
        $this->line('  The app is fully self-hosted again, with its Commons data restored.');
    }

    /**
     * Delete the copy of the files a project left on the Commons when it moved to an outside bucket.
     *
     * @param  array<string, mixed>  $registry
     */
    private function removeOldFiles(ConfigData $config, string $env, string $tenant, string $appName, array $registry, string $s3Service, string $bucket): int
    {
        $this->laraKubeWarn("This PERMANENTLY deletes the old bucket \"{$bucket}\" and every file in it. The bucket the app uses now is not touched.");
        if (! $this->option('force') && text(label: "To confirm, type the app name '{$appName}':", required: true) !== $appName) {
            $this->laraKubeError('Name mismatch. Nothing was deleted.');

            return 1;
        }

        $this->deleteTenantBucket($this->plexNamespace(), $s3Service, $bucket);
        Kubectl::fromPrefix($this->plexKubectl())->raw(['delete', 'secret', StorageLogin::DELIVERY_SECRET, '-n', $config->getNamespace($env), '--ignore-not-found']);

        unset($registry['tenants'][$tenant]['s3_bucket'], $registry['tenants'][$tenant]['s3_service']);
        $left = $registry['tenants'][$tenant];
        $this->saveRegistry(empty($left['db']) && ! isset($left['redis_index']) ? $this->registryRemove($registry, $tenant) : $registry);
        $this->laraKubeInfo("✅ The old files of '{$appName}' are gone from the shared storage.");

        return 0;
    }
}
