<?php

namespace App\Commands\Backup;

use App\Services\GuestBackup;
use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Support\SqliteSnapshot;
use App\Traits\DeploysClusterTool;
use App\Traits\EmitsJsonOutput;
use App\Traits\InteractsWithBackup;
use App\Traits\InteractsWithClusterContext;
use App\Traits\LaraKubeOutput;
use App\Traits\ReadsCommandOptions;
use App\Traits\RequiresFlagsWhenNonInteractive;
use App\Traits\ResolvesToolEnvironment;
use App\Traits\StreamsProcessOutput;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use LaravelZero\Framework\Commands\Command;

/**
 * Take a full backup and ship it off the cluster.
 *
 * Runs from the operator's machine rather than as an in-cluster CronJob, on
 * purpose: a Pod would have to mount six ReadWriteOnce volumes belonging to six
 * different tools, which only works while everything is on one node and couples
 * the backup to every tool's storage layout. Streaming out through `kubectl
 * exec` needs no mounts, no privileged pod, and no image carrying pg_dump, tar
 * and an S3 client at once.
 *
 * Everything is encrypted before it leaves, because the destination is somebody
 * else's disk.
 */
class BackupRunCommand extends Command
{
    use DeploysClusterTool, EmitsJsonOutput, InteractsWithBackup, InteractsWithClusterContext, LaraKubeOutput, ReadsCommandOptions, RequiresFlagsWhenNonInteractive, ResolvesToolEnvironment, StreamsProcessOutput;

    protected $signature = 'backup:run
        {environment=local : Environment whose cluster to back up}
        {--keep-local=     : Also leave the unencrypted archive in this directory}
        {--guest=          : Guest token of a rented space: back up that space only, into its own storage}
        {--context=        : Target a specific kube-context}
        {--json            : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Back up every database and irreplaceable volume, encrypted, off-site';

    public function handle(): int
    {
        if ($this->flag('json')) {
            $this->enableJsonMode();
        }

        $this->renderHeader();

        $env = (string) $this->argument('environment');
        // See BackupInitCommand: a backup taken against the wrong cluster is
        // the worst possible outcome, because it looks exactly like a good one.
        $context = $this->resolveToolContext($env, (string) $this->option('context') ?: null);
        $kubectl = Kubectl::forContext($context)->prefix();
        $ns = $this->backupNamespace();

        if ((string) $this->option('guest') !== '') {
            return $this->runGuest($kubectl, $env, GuestSpace::validateToken((string) $this->option('guest')));
        }

        $config = $this->readBackupConfig($kubectl, $ns);

        if ($config === null) {
            $this->laraKubeError('No backup destination configured. Run `larakube backup:init` first.');

            return 1;
        }

        $stamp = date('Y-m-d-His');
        // Suffixed: the stamp is second-granular, so two runs starting in the
        // same second would otherwise share a working directory and interleave
        // their dumps into one corrupt archive.
        $work = sys_get_temp_dir()."/larakube-backup-{$stamp}-".bin2hex(random_bytes(3));

        if (! @mkdir($work, 0700, true) && ! is_dir($work)) {
            $this->laraKubeError("Could not create a working directory at {$work}.");

            return 1;
        }

        $failures = [];

        // 1. Databases. Dumped individually so a single tool can be restored
        //    without rolling back every other tool to the same moment.
        $driver = $this->commonsDatabaseDriver($kubectl);

        if ($driver === null) {
            $this->laraKubeError('No backup-capable Commons database found. Supported: PostgreSQL, MySQL, MariaDB.');

            return 1;
        }

        $databases = $this->backupDatabases($kubectl);

        if ($databases === []) {
            $this->laraKubeError("Found no databases to back up — is the Commons {$driver->value} reachable?");

            return 1;
        }

        $service = $driver->commonsServiceName();

        foreach ($databases as $db) {
            $this->withSpin("Dumping database {$db}...", function () use ($kubectl, $db, $work, $driver, $service, &$failures): void {
                $result = Process::timeout(600)->run(
                    "{$kubectl} exec deploy/{$service} -n larakube-plex -c {$service} -- "
                    .'sh -c '.escapeshellarg($driver->commonsBackupCommand($db))
                    .' | gzip > '.escapeshellarg("{$work}/db-{$db}.sql.gz"),
                );

                if (! $result->successful() || $this->sizeOf("{$work}/db-{$db}.sql.gz") < 100) {
                    $failures[] = "database {$db}";
                }
            });
        }

        // 2. Volumes whose contents cannot be rebuilt from anything else.
        $volumeTargets = $this->backupVolumeTargets($kubectl);
        $paused = [];

        foreach ($volumeTargets as $target) {
            $kind = (string) ($target['kind'] ?? 'deploy');

            // A paused app has no pod to archive from. Its data hasn't changed since it was
            // paused, so the run goes on and names it, instead of failing every backup.
            if ($this->workloadPaused($kubectl, $target['namespace'], $target['deployment'], $kind)) {
                $paused[] = $target['name'];

                continue;
            }

            $this->withSpin("Archiving {$target['name']}...", function () use ($kubectl, $target, $kind, $work, &$failures): void {
                // All paths share a directory (enforced by
                // ClusterToolComponentData), so one -C covers them and members
                // are stored as bare basenames — byte-identical to the layout
                // every archive taken before backupPaths became a list, which
                // is what keeps those archives restorable.
                $dir = dirname($target['paths'][0]);
                $bases = implode(' ', array_map(
                    fn (string $path): string => escapeshellarg(basename($path)),
                    $target['paths'],
                ));

                $archive = "{$work}/vol-{$target['name']}.tar.gz";

                if (isset($target['sqlite'], $target['claim'], $target['mountPath'], $target['selector'])) {
                    $ok = $this->archiveThroughSqliteHelper($kubectl, $target, $archive);
                } else {
                    $ok = Process::timeout(900)->run(
                        "{$kubectl} exec {$kind}/{$target['deployment']} -n {$target['namespace']} -c {$target['container']} -- "
                        .'tar czf - -C '.escapeshellarg($dir).' '.$bases
                        .' > '.escapeshellarg($archive),
                    )->successful();
                }

                if (! $ok || $this->sizeOf($archive) < 50) {
                    $failures[] = "volume {$target['name']}";
                }
            });
        }

        // 3. Values generated at install time that data depends on (encryption keys). Only the
        //    Secret's own data is kept, never printed.
        foreach ($this->backupSecretTargets($kubectl) as $secret) {
            $this->withSpin("Saving keys {$secret['name']}...", function () use ($kubectl, $secret, $work, &$failures): void {
                $result = Process::timeout(120)->run(
                    "{$kubectl} get secret ".escapeshellarg($secret['name']).' -n '.escapeshellarg($secret['namespace']).' -o json',
                );
                $decoded = $result->successful() ? json_decode($result->output(), true) : null;

                if (! is_array($decoded) || ! is_array($decoded['data'] ?? null) || $decoded['data'] === []) {
                    $failures[] = "keys {$secret['name']}";

                    return;
                }

                $path = "{$work}/sec-{$secret['name']}.json";
                file_put_contents($path, json_encode([
                    'name' => $secret['name'],
                    'namespace' => $secret['namespace'],
                    'type' => (string) ($decoded['type'] ?? 'Opaque'),
                    'data' => $decoded['data'],
                ], JSON_THROW_ON_ERROR));
                chmod($path, 0600);
            });
        }

        if ($paused !== []) {
            $this->laraKubeWarn('Paused, so not archived this time: '.implode(', ', $paused).'. Their data is in the backups taken before they were paused.');
        }

        if ($failures !== []) {
            // A partial backup that reports success is worse than no backup —
            // it is the one you find out about during the restore.
            $this->laraKubeError('Backup incomplete, nothing uploaded. Failed: '.implode(', ', $failures));
            $this->line("  <fg=gray>Working files left at {$work} for inspection.</>");

            return 1;
        }

        // 4. One encrypted object per item, then the manifest LAST.
        //
        //    Per item rather than one archive because restores are per item:
        //    recovering a 39KB database used to mean downloading the whole
        //    55MB archive, and the object store dominates that number while
        //    being the least likely thing to need a targeted restore.
        $prefix = $this->backupRunPrefix($stamp);
        $items = [];
        $total = 0;

        foreach ($this->producedItems($work) as $item) {
            $sealed = "{$work}/{$item['object']}";

            $ok = $this->withSpin("Encrypting and uploading {$item['name']}...", fn () => Process::timeout(600)
                ->env(['PASSPHRASE' => $config['passphrase']])->run(
                    'openssl enc -aes-256-cbc -pbkdf2 -salt -pass env:PASSPHRASE'
                    .' -in '.escapeshellarg($item['path']).' -out '.escapeshellarg($sealed),
                )->successful() && Process::timeout(1800)->env($this->backupAwsEnv($config))->run(
                    'aws --endpoint-url '.escapeshellarg($config['endpoint'])
                    .' s3 cp '.escapeshellarg($sealed).' '.escapeshellarg("s3://{$config['bucket']}/{$prefix}{$item['object']}"),
                )->successful());

            if (! $ok) {
                // No manifest is written, so this prefix stays invisible to
                // backup:list and backup:restore. `backup:prune` sweeps it up.
                $this->laraKubeError("Failed to store {$item['kind']} {$item['name']} — this backup is incomplete and will not be listed.");
                $this->line("  <fg=gray>Working files left at {$work} for inspection.</>");

                return 1;
            }

            $bytes = $this->sizeOf($sealed);
            $total += $bytes;
            $items[] = [
                'kind' => $item['kind'],
                'name' => $item['name'],
                'object' => $item['object'],
                'bytes' => $bytes,
            ];
        }

        $manifest = "{$work}/manifest.json";
        file_put_contents($manifest, json_encode([
            'version' => 1,
            'taken_at' => gmdate('c'),
            'engine' => $driver->value,
            'items' => $items,
            'paused' => $paused,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $committed = $this->withSpin('Committing the manifest...', fn () => Process::timeout(300)
            ->env($this->backupAwsEnv($config))->run(
                'aws --endpoint-url '.escapeshellarg($config['endpoint'])
                .' s3 cp '.escapeshellarg($manifest).' '.escapeshellarg("s3://{$config['bucket']}/".$this->manifestKey($stamp)),
            )->successful());

        if ($this->option('keep-local')) {
            $dest = rtrim((string) $this->option('keep-local'), '/');
            Process::run('cp -R '.escapeshellarg($work).'/. '.escapeshellarg("{$dest}/"));
        }

        Process::run('rm -rf '.escapeshellarg($work));

        if (! $committed) {
            $this->laraKubeError('The manifest failed to upload, so this backup does NOT count as taken.');
            $this->line('  <fg=gray>Its objects are at the destination but unlisted. Re-run, then');
            $this->line('  <fg=blue>larakube backup:prune</> <fg=gray>to clear the abandoned prefix.</>');

            return 1;
        }

        $size = $this->humanBytes($total);

        if ($this->flag('json')) {
            $this->jsonOutput(['success' => true, 'backup' => ['id' => $stamp, 'bytes' => $total, 'items' => count($items)]]);
        }

        $this->laraKubeNewLine();
        $this->laraKubeInfo('✅ Backup complete and off-site.');
        $this->newLine();
        $this->line('  <fg=gray>Databases:</> <fg=blue>'.count($databases).'</>');
        $this->line('  <fg=gray>Volumes:</>   <fg=blue>'.count($volumeTargets).'</>');
        $this->line("  <fg=gray>Size:</>      <fg=blue>{$size}</> <fg=gray>across ".count($items).' objects</>');
        $this->line("  <fg=gray>Stored:</>    <fg=blue>s3://{$config['bucket']}/{$prefix}</>");
        $this->newLine();
        $this->line('  <fg=gray>A backup you have never restored is a hypothesis. Try one:</>');
        $this->line('  <fg=blue>larakube backup:restore --deep</>');
        $this->newLine();

        return 0;
    }

    /**
     * A renter's backup: the same Job their schedule runs, started once inside their space and
     * waited for. Nothing is read through this machine; the Job uploads straight to their storage.
     */
    protected function runGuest(string $kubectl, string $env, string $token): int
    {
        $backup = app(GuestBackup::class);
        $namespace = GuestSpace::namespace($token);

        if ($backup->readConfig($kubectl, $token) === null) {
            $this->laraKubeError("No backup destination configured for {$namespace}. Run `larakube backup:init {$env} --guest={$token}` first.");

            return 1;
        }

        $job = 'larakube-backup-'.date('YmdHis');
        $plan = $backup->plan($kubectl, $token);

        if (! $this->withSpin("Starting the backup of {$namespace}...", fn () => $backup->apply($kubectl, $backup->job($token, $plan, $job)))) {
            $this->laraKubeError('Could not start the backup Job.');

            return 1;
        }

        $state = null;
        $this->withSpin('Backing up (databases, buckets, volumes and app keys)...', function () use ($kubectl, $namespace, $job, &$state): void {
            $deadline = now()->addHours(3);
            while (now()->lessThan($deadline)) {
                $status = json_decode(Process::timeout(60)->run("{$kubectl} get job {$job} -n ".escapeshellarg($namespace).' -o jsonpath='.escapeshellarg('{.status}'))->output(), true);
                if ((int) ($status['succeeded'] ?? 0) > 0) {
                    $state = 'succeeded';

                    return;
                }
                if ((int) ($status['failed'] ?? 0) > 0) {
                    $state = 'failed';

                    return;
                }
                Sleep::for(5)->seconds();
            }
        });

        $logs = trim(Process::timeout(60)->run("{$kubectl} logs job/{$job} -n ".escapeshellarg($namespace).' --all-containers --prefix=false --tail=200')->output());
        $stamp = preg_match('#s3://[^/\s]+/(?:larakube|larakube-guest-[a-z0-9-]+)/([0-9-]+)/#', $logs, $m) === 1 ? $m[1] : null;

        if ($state !== 'succeeded') {
            $this->laraKubeError($state === null ? 'The backup did not finish in 3 hours.' : ($stamp !== null ? 'The backup was stored, but some items could not be reached.' : 'The backup failed.'));
            if ($logs !== '') {
                $this->line('<fg=gray>'.implode("\n", array_slice(explode("\n", $logs), -20)).'</>');
            }
            $this->line("  <fg=gray>Job:</> <fg=blue>{$job}</> <fg=gray>in {$namespace}</>");

            if ($this->flag('json')) {
                $this->jsonOutput(['success' => false, 'guest' => $token, 'job' => $job, 'backup' => $stamp === null ? null : ['id' => $stamp]]);
            }

            return 1;
        }

        if ($this->flag('json')) {
            $this->jsonOutput(['success' => true, 'guest' => $token, 'job' => $job, 'backup' => ['id' => $stamp]]);

            return 0;
        }

        $this->laraKubeNewLine();
        $this->laraKubeInfo("✅ Backup of {$namespace} complete and off-site.");
        $this->line('  <fg=gray>Covered:</> <fg=blue>'.count($plan['databases']).' databases, '.count($plan['buckets']).' buckets, '.count($plan['volumes']).' volumes, '.count($plan['secrets']).' app keys</>');
        if ($stamp !== null) {
            $this->line("  <fg=gray>Backup:</>  <fg=blue>{$stamp}</>");
        }
        $this->newLine();

        return 0;
    }

    /**
     * The dumps and archives on disk, as manifest items.
     *
     * Reads the working directory rather than re-deriving from the inventory,
     * so the manifest can only ever describe files that actually exist.
     *
     * @return array<int, array{kind: string, name: string, path: string, object: string}>
     */
    protected function producedItems(string $work): array
    {
        $items = [];

        foreach ([['db-', '.sql.gz', 'database'], ['vol-', '.tar.gz', 'volume'], ['sec-', '.json', 'secret']] as [$prefix, $suffix, $kind]) {
            foreach (glob("{$work}/{$prefix}*{$suffix}") ?: [] as $path) {
                $items[] = [
                    'kind' => $kind,
                    'name' => substr(basename($path), strlen($prefix), -strlen($suffix)),
                    'path' => $path,
                    'object' => basename($path).'.enc',
                ];
            }
        }

        return $items;
    }

    /**
     * Archives a volume holding live SQLite databases through a helper pod on the app's node,
     * so each database is copied with SQLite's online backup (see SqliteSnapshot). The pod is
     * deleted afterwards, whether or not the archive succeeded.
     *
     * @param  array{namespace: string, paths: list<string>, sqlite: list<string>, claim: string, mountPath: string, subPath?: string, selector: string}  $target
     */
    private function archiveThroughSqliteHelper(string $kubectl, array $target, string $archive): bool
    {
        $ns = $target['namespace'];
        $node = trim(Process::timeout(60)->run(
            "{$kubectl} get pods -n {$ns} -l ".escapeshellarg($target['selector'])
            .' --field-selector=status.phase=Running -o jsonpath='.escapeshellarg('{.items[0].spec.nodeName}'),
        )->output());
        if ($node === '') {
            return false;
        }

        $pod = SqliteSnapshot::podName($target['claim']);
        Process::timeout(120)->run("{$kubectl} delete pod {$pod} -n {$ns} --ignore-not-found --wait=true");

        try {
            $applied = Process::timeout(60)
                ->input((string) json_encode(SqliteSnapshot::helperPod($target, $node)))
                ->run("{$kubectl} apply -f -");
            if (! $applied->successful()
                || ! Process::timeout(240)->run("{$kubectl} wait --for=condition=Ready pod/{$pod} -n {$ns} --timeout=180s")->successful()) {
                return false;
            }

            return Process::timeout(900)->run(
                "{$kubectl} exec pod/{$pod} -n {$ns} -- bash -c "
                .escapeshellarg(SqliteSnapshot::archiveScript($target['paths'], $target['sqlite']))
                .' > '.escapeshellarg($archive),
            )->successful();
        } finally {
            Process::timeout(60)->run("{$kubectl} delete pod {$pod} -n {$ns} --ignore-not-found --wait=false");
        }
    }
}
