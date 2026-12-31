<?php

namespace App\Commands\App;

use App\Apps\AppResources;
use App\Apps\InstalledApp;
use App\Apps\ManifestRenderer;
use App\Apps\PartLimits;
use App\Commands\Backup\BackupRestoreCommand;
use App\Data\ResourceRef;
use App\Enums\DatabaseDriver;
use App\Services\Kubectl;
use App\Support\BackupTools;
use App\Traits\CollectsBackupItems;
use App\Traits\EmitsJsonOutput;
use App\Traits\FindsAppDeployments;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;

use function Laravel\Prompts\text;

use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Moves an installed app from one server to another: its database, files, keys and connections
 * are read from the old server and put straight into the install on the new one.
 *
 * It is the collecting half of a backup and the filling half of a restore with nothing stored in
 * between, so no backup destination has to exist on either server. Items are matched by what
 * each is to the app (ADR 0071), never by name. ADR 0072. The app must already be installed on the new
 * server: this fills it, it doesn't create it.
 *
 * The old copy is paused and gives up its address, and is never deleted here.
 */
class AppTransferCommand extends BackupRestoreCommand
{
    use CollectsBackupItems, EmitsJsonOutput, FindsAppDeployments;

    /** Names the ConfigMap that keeps the Ingresses the old copy gave up. */
    public const string RELEASED_ADDRESS_SUFFIX = 'released-address';

    private const array FILES = [
        'secret' => ['sec-', '.json'],
        'database' => ['db-', '.sql.gz'],
        'volume' => ['vol-', '.tar.gz'],
        'bucket' => ['bkt-', '.tar.gz'],
    ];

    /** The most shared-storage files one move carries: they pass through this machine's disk. */
    private const int BUCKET_LIMIT_BYTES = 5 * 1024 ** 3;

    /** Disk a move leaves free on this machine. */
    private const int SPARE_BYTES = 1024 ** 3;

    protected $signature = 'app:transfer
        {environment=production : Environment both servers belong to}
        {--app=          : The app, by the name its package uses (e.g. vaultwarden)}
        {--domain=       : The app\'s address, the same on both servers}
        {--from-context= : kube-context of the server the app runs on now}
        {--context=      : kube-context of the server it moves to}
        {--keep          : Leave the copied files on disk instead of deleting them}
        {--force         : Skip the confirmation prompt}
        {--json          : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Move an installed app, with its data and connections, to its install on another server';

    public function handle(): int
    {
        if ((bool) $this->option('json')) {
            $this->enableJsonMode();
        }
        $this->renderHeader();

        $result = ['success' => false, 'app' => null, 'host' => null, 'step' => 'checking', 'moved' => [], 'old_paused' => false, 'address_released' => false, 'error' => null];
        $work = null;

        try {
            $app = $this->flagOrPrompt('app', fn () => text('Which app?'), 'the app to move', 'vaultwarden');
            $domain = strtolower($this->flagOrPrompt('domain', fn () => text("What is {$app}'s address?"), 'the app\'s address', 'vault.example.com'));
            $fromContext = $this->flagOrPrompt('from-context', fn () => text('kube-context of the server it runs on now?'), 'the server the app runs on now');
            $toContext = $this->flagOrPrompt('context', fn () => text('kube-context of the server it moves to?'), 'the server the app moves to');
            $result['app'] = $app;
            $result['host'] = $domain;

            if ($fromContext === $toContext) {
                return $this->stop($result, 'The app is already on that server. Pick the server it should move to.');
            }

            $old = Kubectl::forContext($fromContext)->prefix();
            $new = Kubectl::forContext($toContext)->prefix();

            // 1. Both ends, and a place on the new one for everything the old one has.
            $this->step('checking', 'Checking both servers...');
            $source = $this->installAt($old, $app, $domain);
            $target = $this->installAt($new, $app, $domain);
            if ($source === null) {
                return $this->stop($result, "{$app} isn't installed at {$domain} on the server it should move from.");
            }
            if ($target === null) {
                return $this->stop($result, "{$app} isn't installed at {$domain} on the new server yet. Install it there first, then move it.");
            }

            $items = $this->itemsOf($old, $source);
            $places = [];
            foreach ($this->itemsOf($new, $target) as $item) {
                $places["{$item['kind']}:{$item['role']}"] = $item['name'];
            }

            $homeless = array_values(array_filter($items, fn (array $i): bool => ! isset($places["{$i['kind']}:{$i['role']}"])));
            if ($homeless !== []) {
                return $this->stop($result, 'The install on the new server has no place for: '.implode(', ', array_map(fn (array $i): string => "{$i['kind']} {$i['name']}", $homeless)).'. Install the same version there, then move it. Nothing was changed.');
            }

            // Files both copies keep in the same bucket outside their servers are already in place.
            // Every server's own storage has the same internal address, so only an outside one counts.
            $theirs = $this->bucketsOf($source);
            $ours = $this->bucketsOf($target);
            $items = array_values(array_filter($items, function (array $i) use ($places, $theirs, $ours): bool {
                $place = $places["{$i['kind']}:{$i['role']}"];

                return $i['kind'] !== 'bucket' || $place !== $i['name'] || ! isset($theirs[$i['name']], $ours[$place])
                    || ! $theirs[$i['name']]['external'] || ! $ours[$place]['external']
                    || $theirs[$i['name']]['endpoint'] !== $ours[$place]['endpoint'];
            }));

            if (! $this->confirmDestructive([
                "Move {$app} at {$domain} to the new server.",
                'Its copy on the new server is overwritten with what the old one holds.',
                'The old copy is paused and gives up its address. Its data stays where it is.',
            ])) {
                return $this->stop($result, 'Nothing was changed.');
            }

            // A second try finds the old copy paused by the first: its files can only be read while it runs.
            if ($this->isPaused($old, $source)) {
                $this->line('  <fg=gray>The old copy is paused, so it is started again to read its files.</>');
                $this->toggle('tool:resume', $fromContext, $domain);
                $this->waitUntilReadable($old, $source);
            }

            // 2. Read everything off the old server. Nothing has changed yet if this fails.
            $this->step('copying', 'Copying its data from the old server...');
            $work = $this->workDir();
            $failures = [];
            $buckets = $this->bucketsOf($source);
            $names = fn (string $kind): array => array_values(array_map(fn (array $i): string => $i['name'], array_filter($items, fn (array $i): bool => $i['kind'] === $kind)));

            $driver = $names('database') === [] ? null : $this->commonsDatabaseDriver($old);
            if ($names('database') !== [] && $driver === null) {
                return $this->stop($result, 'The shared database on the old server could not be reached. Nothing was changed.', $work);
            }
            $volumes = array_values(array_filter($this->backupVolumeTargets($old), fn (array $t): bool => in_array($t['name'], $names('volume'), true)));

            // Everything passes through this machine's disk, so it has to fit before the first copy.
            $bucketSizes = [];
            foreach ($names('bucket') as $bucket) {
                $bucketSizes[$bucket] = $bytes = isset($buckets[$bucket]) ? $this->bucketBytes($old, $source->namespace(), $buckets[$bucket]) : null;
                if ($bytes > self::BUCKET_LIMIT_BYTES) {
                    return $this->stop($result, "{$app} keeps ".$this->humanBytes($bytes).' of files, more than a move carries ('.$this->humanBytes(self::BUCKET_LIMIT_BYTES).'). Nothing was changed.', $work);
                }
            }
            $holds = (int) array_sum($bucketSizes) + $this->databaseBytes($old, $driver, $names('database')) + $this->volumeBytes($old, $volumes);
            $room = max(0, $this->freeBytes($work) - self::SPARE_BYTES);
            if ($holds > $room) {
                return $this->stop($result, "{$app} holds ".$this->humanBytes($holds).', and this move has room for '.$this->humanBytes($room).'. Nothing was changed.', $work);
            }

            if ($driver !== null) {
                $this->collectDatabases($old, $driver, $names('database'), $work, $failures);
            }

            foreach ($this->collectVolumes($old, $volumes, $work, $failures) as $unread) {
                $failures[] = "volume {$unread}";
            }

            $secrets = array_values(array_filter($this->backupSecretTargets($old), fn (array $t): bool => in_array($t['name'], $names('secret'), true)));
            $this->collectSecrets($old, $secrets, $work, $failures);

            foreach ($bucketSizes as $bucket => $bytes) {
                if ($bytes === null || ! $this->collectBucket($old, $source->namespace(), $buckets[$bucket], $work)) {
                    $failures[] = "storage {$bucket}";
                }
            }

            if ($failures !== []) {
                return $this->stop($result, 'Could not read from the old server: '.implode(', ', $failures).'. Nothing was changed.', $work);
            }

            // 3. Nothing new may be written to the old copy from here on.
            $this->step('pausing', 'Pausing the old copy...');
            $result['step'] = 'pausing';
            if (! $this->toggle('tool:pause', $fromContext, $domain)) {
                return $this->stop($result, 'The old copy could not be paused, so nothing was moved.', $work);
            }
            $result['old_paused'] = true;

            // 4. Fill the new copy, keys first: data written with the old keys is unreadable under new ones.
            $this->step('filling', 'Filling the copy on the new server...');
            $result['step'] = 'filling';
            $picked = $this->renameForTarget($work, $items, $places);
            if (! $this->keepNewLogins($new, $target, $work, $picked)) {
                return $this->stop($result, 'Could not read the new copy\'s own database login, so nothing was filled. The old copy is paused with its data intact; run the move again, or resume it.', $work);
            }
            foreach ($picked as $item) {
                $ok = match ($item['kind']) {
                    'secret' => $this->restoreSecret($new, $work, $item['name']),
                    'database' => $this->restoreDatabase($new, $work, $item['name']),
                    'bucket' => isset($this->bucketsOf($target)[$item['name']]) && $this->restoreBucket($new, $target->namespace(), $this->bucketsOf($target)[$item['name']], $work),
                    default => $this->restoreVolume($new, $work, $item['name']),
                };
                if (! $ok) {
                    return $this->stop($result, "Could not fill {$item['kind']} {$item['name']} on the new server. The old copy is paused with its data intact; run the move again, or resume the old copy.", $work);
                }
                $result['moved'][] = "{$item['kind']} {$item['name']}";
            }
            $this->restartToolParts(Kubectl::forContext($toContext), $domain);
            if (! $this->runSetupAgain(Kubectl::forContext($toContext), $target, $domain)) {
                return $this->stop($result, "The data is on the new server, but {$app}'s setup steps did not finish there. The old copy is paused with its data intact; run the move again, or resume the old copy.", $work);
            }
            $this->carryLimits(Kubectl::forContext($toContext), $source, $target);

            // 5. The old copy stops claiming the address, so the new server's DNS can take it.
            $this->step('address', 'Moving the address...');
            $result['step'] = 'address';
            $result['address_released'] = $this->releaseAddress($old, $source, $domain);
            if (! $result['address_released']) {
                return $this->stop($result, "The data is on the new server, but the old copy still holds {$domain}. Run the move again to finish.", $work);
            }

            $result['success'] = true;
            $result['step'] = 'done';
            $this->laraKubeNewLine();
            $this->laraKubeInfo("✅ Moved {$app} to the new server.");
            $this->line("  <fg=gray>{$domain} reaches it once DNS has caught up. The old copy is paused with its data; remove it when you are happy.</>");
            $this->newLine();
        } catch (Throwable $e) {
            return $this->stop($result, $e->getMessage(), $work);
        }

        $this->cleanUp($work);
        if ((bool) $this->option('json')) {
            $this->jsonOutput($result);
        }

        return 0;
    }

    protected function isPaused(string $kubectl, InstalledApp $install): bool
    {
        foreach ($this->backupVolumeTargets($kubectl) as $target) {
            if ($target['namespace'] === $install->namespace() && str_contains((string) $target['name'], $install->instance())
                && $this->workloadPaused($kubectl, $target['namespace'], $target['deployment'], (string) ($target['kind'] ?? 'deploy'))) {
                return true;
            }
        }

        return false;
    }

    /** Resuming returns as soon as the copy is asked to start; its disks can be read only once it runs. */
    protected function waitUntilReadable(string $kubectl, InstalledApp $install): void
    {
        $workloads = [];
        foreach ($this->backupVolumeTargets($kubectl) as $target) {
            if ($target['namespace'] === $install->namespace() && str_contains((string) $target['name'], $install->instance())) {
                $workloads[] = ($target['kind'] ?? 'deploy').'/'.$target['deployment'];
            }
        }

        foreach (array_unique($workloads) as $workload) {
            Process::timeout(310)->run("{$kubectl} rollout status ".escapeshellarg($workload).' -n '.escapeshellarg($install->namespace()).' --timeout=300s');
        }
    }

    protected function toggle(string $command, string $context, string $domain): bool
    {
        return Artisan::call($command, [
            'environment' => (string) $this->argument('environment'),
            '--context' => $context,
            '--domain' => $domain,
            '--no-interaction' => true,
        ], $this->output) === 0;
    }

    /**
     * A Secret's data as the cluster holds it, still encoded. Never printed.
     *
     * @return array<string, string>
     */
    protected function secretData(string $kubectl, string $namespace, string $name): array
    {
        $result = Process::timeout(60)->run("{$kubectl} get secret ".escapeshellarg($name).' -n '.escapeshellarg($namespace).' -o json');
        $data = $result->successful() ? (json_decode($result->output(), true)['data'] ?? null) : null;

        return is_array($data) ? array_filter($data, is_string(...)) : [];
    }

    protected function resizer(): AppResources
    {
        return app(AppResources::class);
    }

    /**
     * Where the copied data waits. A system's temporary folder is often small or kept in memory,
     * and is where Cloud's jobs have the least room, so it goes in the home folder.
     */
    protected function workDir(): string
    {
        $work = home_path('.larakube/moves/'.date('Ymd-His').'-'.bin2hex(random_bytes(3)));
        mkdir($work, 0700, true);

        return $work;
    }

    protected function freeBytes(string $folder): int
    {
        return (int) disk_free_space($folder);
    }

    /**
     * How much databases hold on the server. Their dumps are packed, so this is more than they take
     * here. One that can't be measured counts as nothing: reading it says what is wrong.
     *
     * @param  list<string>  $databases
     */
    protected function databaseBytes(string $kubectl, ?DatabaseDriver $driver, array $databases): int
    {
        $command = $driver?->commonsDatabaseSizesCommand() ?? '';
        if ($command === '' || $databases === []) {
            return 0;
        }

        $service = $driver->commonsServiceName();
        $result = Process::timeout(120)->run("{$kubectl} exec deploy/{$service} -n larakube-plex -c {$service} -- sh -c ".escapeshellarg($command));
        $total = 0;
        foreach ($result->successful() ? explode("\n", $result->output()) : [] as $line) {
            [$name, $bytes] = preg_split('/[|\s]+/', trim($line)) + ['', '0'];
            $total += in_array($name, $databases, true) ? (int) $bytes : 0;
        }

        return $total;
    }

    /**
     * How much the saved folders of an app's disks hold. As with databases, unmeasured is nothing.
     *
     * @param  list<array<string, mixed>>  $volumes
     */
    protected function volumeBytes(string $kubectl, array $volumes): int
    {
        $total = 0;
        foreach ($volumes as $volume) {
            $result = Process::timeout(120)->run("{$kubectl} exec ".($volume['kind'] ?? 'deploy')."/{$volume['deployment']} -n {$volume['namespace']} -c {$volume['container']} -- du -sk ".implode(' ', array_map(escapeshellarg(...), $volume['paths'])));
            foreach ($result->successful() ? explode("\n", $result->output()) : [] as $line) {
                $total += (int) trim($line) * 1024;
            }
        }

        return $total;
    }

    /**
     * How much a bucket holds, or null when it can't be read.
     *
     * @param  array{name: string, endpoint: string, secret: string}  $bucket
     */
    protected function bucketBytes(string $kubectl, string $namespace, array $bucket): ?int
    {
        $list = 'aws --endpoint-url '.escapeshellarg($bucket['endpoint']).' s3 ls '.escapeshellarg("s3://{$bucket['name']}").' --recursive --summarize | tail -n 1';
        $output = $this->inBucketPod($kubectl, $namespace, $bucket, fn (string $exec): ?string => ($run = Process::timeout(900)->run("{$exec} -- sh -c ".escapeshellarg($list)))->successful() ? $run->output() : null);

        return is_string($output) && preg_match('/Total Size:\s*(\d+)/', $output, $match) === 1 ? (int) $match[1] : null;
    }

    /**
     * Reads a bucket off the old server into this machine's work folder, with the app's own key.
     *
     * @param  array{name: string, endpoint: string, secret: string}  $bucket
     */
    protected function collectBucket(string $kubectl, string $namespace, array $bucket, string $work): bool
    {
        $archive = "{$work}/bkt-{$bucket['name']}.tar.gz";
        $read = 'set -e; mkdir -p /files && aws --endpoint-url '.escapeshellarg($bucket['endpoint']).' --no-progress s3 sync '.escapeshellarg("s3://{$bucket['name']}").' /files --only-show-errors >&2 && tar czf - -C /files .';

        return (bool) $this->withSpin("Saving files {$bucket['name']}...", fn () => $this->inBucketPod($kubectl, $namespace, $bucket, fn (string $exec): bool => Process::timeout(3600)->run("{$exec} -- sh -c ".escapeshellarg($read).' > '.escapeshellarg($archive))->successful() && filesize($archive) > 0));
    }

    /**
     * Fills a bucket on the new server from what was read, with the new copy's own key. Files the
     * new copy made on its own are removed, so the bucket holds what the old one held.
     *
     * @param  array{name: string, endpoint: string, secret: string}  $bucket
     */
    protected function restoreBucket(string $kubectl, string $namespace, array $bucket, string $work): bool
    {
        $archive = "{$work}/bkt-{$bucket['name']}.tar.gz";
        $write = 'set -e; mkdir -p /files && tar xzf - -C /files && aws --endpoint-url '.escapeshellarg($bucket['endpoint']).' --no-progress s3 sync /files '.escapeshellarg("s3://{$bucket['name']}").' --delete --only-show-errors';

        return (bool) $this->withSpin("Restoring files {$bucket['name']}...", fn () => $this->inBucketPod($kubectl, $namespace, $bucket, fn (string $exec): bool => Process::timeout(3600)->run("{$exec} -i -- sh -c ".escapeshellarg($write).' < '.escapeshellarg($archive))->successful()));
    }

    /**
     * @param  array<string, mixed>  $job
     */
    protected function runSetupJob(Kubectl $cluster, string $namespace, array $job): bool
    {
        $name = (string) $job['metadata']['name'];
        // A Job's pod template can't be changed, so the last run's Job goes first.
        $cluster->delete(new ResourceRef('Job', $name, $namespace));

        return $cluster->apply(Yaml::dump($job, 12, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE), $namespace)->ok
            && $cluster->waitForJob($namespace, $name)->ok;
    }

    /** A step line for people, and a marked one a caller can follow the move by. */
    private function step(string $key, string $message): void
    {
        $this->line("::step {$key}");
        $this->line("  {$message}");
    }

    /**
     * Runs the package's setup steps on the new copy again. An app can keep settings inside its
     * own data (where its files are, say), and those came over naming the old server. The steps
     * are idempotent, so on an app that keeps nothing of the kind they change nothing.
     */
    private function runSetupAgain(Kubectl $cluster, InstalledApp $target, string $domain): bool
    {
        $spec = $target->appSpec();
        if ($spec === null || $spec->setupSteps() === []) {
            return true;
        }

        if (! $this->runSetupJob($cluster, $target->namespace(), app(ManifestRenderer::class)->setupJob($spec, $target->instance(), $target->namespace()))) {
            return false;
        }

        return ! $spec->restartsAfterSetup() || $this->restartToolParts($cluster, $domain)['success'];
    }

    /**
     * Gives the new copy the limits its owner had set on the old one. One that does not fit the new
     * server is left at the app's own limit: the app works without it, so the move goes on.
     */
    private function carryLimits(Kubectl $cluster, InstalledApp $source, InstalledApp $target): void
    {
        $spec = $target->appSpec();
        $limits = array_diff_key(PartLimits::saved($source->meta()), PartLimits::saved($target->meta()));
        if ($spec === null) {
            return;
        }

        foreach ($limits as $part => $limit) {
            try {
                // Each change saves the record, so the next one starts from what is there now.
                $current = $this->installAt($cluster->prefix(), $target->slug(), (string) $target->host()) ?? $target;
                $this->resizer()->change($cluster, $spec, $current->meta(), $current->registryRow(), 'production', [$part => $limit]);
            } catch (Throwable $e) {
                $this->line("  <fg=yellow>⚠ The limit you had set on {$part} was not carried over:</> {$e->getMessage()}");
            }
        }
    }

    private function stop(array $result, string $error, ?string $work = null): int
    {
        if ($work !== null) {
            $this->cleanUp($work);
        }
        $result['error'] = $error;
        $this->laraKubeError($error);
        if ((bool) $this->option('json')) {
            $this->jsonOutput($result);
        }

        return 1;
    }

    private function installAt(string $kubectl, string $app, string $domain): ?InstalledApp
    {
        foreach ($this->installedDataAppsForBackup($kubectl) as $installed) {
            if ($installed->slug() === $app && $installed->host() === $domain) {
                return $installed;
            }
        }

        return null;
    }

    /**
     * What a backup would keep of this install, each with what it is to the app.
     *
     * @return list<array{kind: string, name: string, role: string}>
     */
    private function itemsOf(string $kubectl, InstalledApp $install): array
    {
        $items = [];
        foreach ($this->backupItemOwners($kubectl) as $item => $owner) {
            if ($owner['app'] === $install->slug() && $owner['instance'] === $install->instance() && $owner['namespace'] === $install->namespace()) {
                [$kind, $name] = explode(':', $item, 2);
                $items[] = ['kind' => $kind, 'name' => $name, 'role' => $owner['role']];
            }
        }

        // A bucket kept outside the server is in no backup, yet it holds the app's files.
        foreach ($install->bindings() as $key => $binding) {
            if (! is_array($binding) || ($binding['source'] ?? 'commons') !== 'external' || ! isset($binding['credentials_secret'], $binding['internal_url'])) {
                continue;
            }
            $buckets = array_values(array_unique(array_filter(array_map('strval', (array) ($binding['buckets'] ?? [$binding['bucket'] ?? ''])))));
            foreach ($buckets as $index => $bucket) {
                $items[] = ['kind' => 'bucket', 'name' => $bucket, 'role' => "{$key}#{$index}"];
            }
        }

        return $items;
    }

    /**
     * Gives each copied file the name its place on the new server has, and lists what there is to
     * fill, keys first. An optional item the old copy never had has no file and is left out.
     *
     * @param  list<array{kind: string, name: string, role: string}>  $items
     * @param  array<string, string>  $places
     * @return list<array{kind: string, name: string}>
     */
    private function renameForTarget(string $work, array $items, array $places): array
    {
        $present = array_values(array_filter($items, function (array $item) use ($work): bool {
            [$prefix, $suffix] = self::FILES[$item['kind']];

            return is_file("{$work}/{$prefix}{$item['name']}{$suffix}");
        }));

        // Two passes, so one item's new name can never be another's old one.
        foreach ($present as $item) {
            [$prefix, $suffix] = self::FILES[$item['kind']];
            rename("{$work}/{$prefix}{$item['name']}{$suffix}", "{$work}/moving-{$prefix}{$item['name']}{$suffix}");
        }
        $picked = [];
        foreach ($present as $item) {
            [$prefix, $suffix] = self::FILES[$item['kind']];
            $target = $places["{$item['kind']}:{$item['role']}"];
            rename("{$work}/moving-{$prefix}{$item['name']}{$suffix}", "{$work}/{$prefix}{$target}{$suffix}");
            $picked[] = ['kind' => $item['kind'], 'name' => $target];
        }

        $order = array_flip(array_keys(self::FILES));
        usort($picked, fn (array $a, array $b): int => $order[$a['kind']] <=> $order[$b['kind']]);

        return $picked;
    }

    /**
     * The shared-storage buckets an install keeps files in, each with where it is reached and the
     * Secret holding the app's own key for it.
     *
     * @return array<string, array{name: string, endpoint: string, secret: string, external: bool}>
     */
    private function bucketsOf(InstalledApp $install): array
    {
        $buckets = [];
        foreach ($install->bindings() as $binding) {
            if (! is_array($binding) || ! isset($binding['credentials_secret'], $binding['internal_url'])) {
                continue;
            }
            foreach (array_filter(array_map('strval', (array) ($binding['buckets'] ?? [$binding['bucket'] ?? '']))) as $name) {
                $buckets[$name] = ['name' => $name, 'endpoint' => (string) $binding['internal_url'], 'secret' => (string) $binding['credentials_secret'], 'external' => ($binding['source'] ?? null) === 'external'];
            }
        }

        return $buckets;
    }

    /**
     * Runs $work against a short-lived pod beside the app that holds the app's own storage key:
     * shared storage is reachable only from inside its server. The pod is removed afterwards.
     *
     * @template T
     *
     * @param  array{name: string, endpoint: string, secret: string}  $bucket
     * @param  callable(string): T  $work  given the `kubectl exec` prefix for the pod
     * @return T|null
     */
    private function inBucketPod(string $kubectl, string $namespace, array $bucket, callable $work): mixed
    {
        $pod = 'larakube-move-'.substr(hash('sha256', "bucket-{$bucket['name']}"), 0, 12);
        $key = fn (string $k): array => ['name' => $k, 'valueFrom' => ['secretKeyRef' => ['name' => $bucket['secret'], 'key' => $k]]];
        $manifest = [
            'apiVersion' => 'v1',
            'kind' => 'Pod',
            'metadata' => ['name' => $pod, 'namespace' => $namespace, 'labels' => ['app.kubernetes.io/managed-by' => 'larakube']],
            'spec' => [
                'restartPolicy' => 'Never',
                'automountServiceAccountToken' => false,
                'terminationGracePeriodSeconds' => 0,
                'activeDeadlineSeconds' => 7200,
                'containers' => [[
                    'name' => 'tools',
                    'image' => BackupTools::IMAGE,
                    'command' => ['sleep', '7200'],
                    'env' => [
                        $key('AWS_ACCESS_KEY_ID'),
                        $key('AWS_SECRET_ACCESS_KEY'),
                        ['name' => 'AWS_DEFAULT_REGION', 'value' => 'us-east-1'],
                        ['name' => 'AWS_REQUEST_CHECKSUM_CALCULATION', 'value' => 'when_required'],
                        ['name' => 'AWS_RESPONSE_CHECKSUM_VALIDATION', 'value' => 'when_required'],
                    ],
                    'resources' => ['requests' => ['cpu' => '50m', 'memory' => '64Mi'], 'limits' => ['cpu' => '500m', 'memory' => '256Mi']],
                ]],
            ],
        ];

        Process::timeout(120)->run("{$kubectl} delete pod {$pod} -n {$namespace} --ignore-not-found --wait=true");

        try {
            if (! Process::timeout(60)->input((string) json_encode($manifest))->run("{$kubectl} apply -f -")->successful()
                || ! Process::timeout(240)->run("{$kubectl} wait --for=condition=Ready pod/{$pod} -n {$namespace} --timeout=180s")->successful()) {
                return null;
            }

            return $work("{$kubectl} exec pod/{$pod} -n {$namespace}");
        } finally {
            Process::timeout(60)->run("{$kubectl} delete pod {$pod} -n {$namespace} --ignore-not-found --wait=false");
        }
    }

    /**
     * A login the new server's shared database gave the new copy stays the new copy's: the old
     * server's password for it means nothing here. Where such a password sits in a Secret that is
     * about to be filled from the old copy, the new copy's value is written into what is filled.
     *
     * @param  list<array{kind: string, name: string}>  $picked
     */
    private function keepNewLogins(string $kubectl, InstalledApp $target, string $work, array $picked): bool
    {
        $filled = array_column(array_filter($picked, fn (array $item): bool => $item['kind'] === 'secret'), 'name');

        $keep = [];
        foreach ($target->bindings() as $binding) {
            $secret = is_array($binding) ? (string) ($binding['password_secret_name'] ?? '') : '';
            if ($secret !== '' && in_array($secret, $filled, true)) {
                $keep[$secret][] = (string) ($binding['password_secret_key'] ?? 'db-password');
            }
        }

        foreach ($keep as $secret => $keys) {
            $path = "{$work}/sec-{$secret}.json";
            $saved = json_decode((string) file_get_contents($path), true);
            $current = $this->secretData($kubectl, $target->namespace(), $secret);
            if (! is_array($saved) || ! is_array($saved['data'] ?? null) || array_diff($keys, array_keys($current)) !== []) {
                return false;
            }

            foreach ($keys as $key) {
                $saved['data'][$key] = $current[$key];
            }
            file_put_contents($path, json_encode($saved, JSON_THROW_ON_ERROR));
            chmod($path, 0600);
        }

        return true;
    }

    /**
     * Removes the old copy's Ingresses, for the address and every other one the app answers on, so
     * its server stops claiming their DNS records. They are kept in a ConfigMap beside the app
     * first, so the addresses can be given back. With none left to remove, they are already released.
     */
    private function releaseAddress(string $kubectl, InstalledApp $install, string $domain): bool
    {
        $namespace = $install->namespace();
        $listed = Process::timeout(60)->run("{$kubectl} get ingress -n ".escapeshellarg($namespace).' -o json');
        $decoded = $listed->successful() ? json_decode($listed->output(), true) : null;
        if (! is_array($decoded)) {
            return false;
        }

        $holding = array_values(array_filter((array) ($decoded['items'] ?? []), fn (array $ingress): bool => (
            ($ingress['metadata']['labels']['luchtech.dev/tool'] ?? null) === $install->slug()
            && ($ingress['metadata']['labels']['luchtech.dev/instance'] ?? null) === $install->instance()
        ) || in_array(
            $domain,
            array_map(fn (array $rule): string => strtolower((string) ($rule['host'] ?? '')), (array) ($ingress['spec']['rules'] ?? [])),
            true,
        )));
        if ($holding === []) {
            return true;
        }

        $kept = array_map(fn (array $ingress): array => [
            'apiVersion' => $ingress['apiVersion'] ?? 'networking.k8s.io/v1',
            'kind' => 'Ingress',
            'metadata' => array_filter([
                'name' => $ingress['metadata']['name'],
                'namespace' => $namespace,
                'labels' => $ingress['metadata']['labels'] ?? null,
                'annotations' => array_diff_key((array) ($ingress['metadata']['annotations'] ?? []), ['kubectl.kubernetes.io/last-applied-configuration' => true]) ?: null,
            ]),
            'spec' => $ingress['spec'],
        ], $holding);

        // An earlier try may have released some of them: those stay kept beside the rest.
        $record = $install->slug().'-'.self::RELEASED_ADDRESS_SUFFIX.'-'.$install->instance();
        $earlier = Process::timeout(60)->run("{$kubectl} get configmap ".escapeshellarg($record).' -n '.escapeshellarg($namespace).' --ignore-not-found -o json');
        if (! $earlier->successful()) {
            return false;
        }
        $before = json_decode((string) (json_decode($earlier->output(), true)['data']['ingresses.json'] ?? ''), true);
        $names = array_map(fn (array $ingress): string => (string) $ingress['metadata']['name'], $kept);
        $kept = [
            ...array_values(array_filter(is_array($before) ? $before : [], fn (mixed $ingress): bool => is_array($ingress) && ! in_array($ingress['metadata']['name'] ?? null, $names, true))),
            ...$kept,
        ];

        $saved = Process::timeout(60)->input((string) json_encode([
            'apiVersion' => 'v1',
            'kind' => 'ConfigMap',
            'metadata' => ['name' => $record, 'namespace' => $namespace],
            'data' => ['ingresses.json' => (string) json_encode($kept)],
        ]))->run("{$kubectl} apply -f -");
        if (! $saved->successful()) {
            return false;
        }

        foreach ($holding as $ingress) {
            $removed = Process::timeout(60)->run("{$kubectl} delete ingress ".escapeshellarg((string) $ingress['metadata']['name']).' -n '.escapeshellarg($namespace).' --ignore-not-found');
            if (! $removed->successful()) {
                return false;
            }
        }

        return true;
    }
}
