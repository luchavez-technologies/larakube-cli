<?php

namespace App\Commands\Backup;

use App\Enums\CliTool;
use App\Services\GuestBackup;
use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Traits\DeploysClusterTool;
use App\Traits\EmitsJsonOutput;
use App\Traits\InteractsWithBackup;
use App\Traits\InteractsWithClusterContext;
use App\Traits\LaraKubeOutput;
use App\Traits\ReadsCommandOptions;
use Illuminate\Support\Facades\Process;

use function Laravel\Prompts\table;

use LaravelZero\Framework\Commands\Command;

/**
 * Read-only: is this cluster backed up, where to, on what schedule, and when
 * did a backup last finish. GUIs read this instead of scraping `backup:list`.
 * Never prints the access keys or the passphrase.
 */
class BackupStatusCommand extends Command
{
    use DeploysClusterTool, EmitsJsonOutput, InteractsWithBackup, InteractsWithClusterContext, LaraKubeOutput, ReadsCommandOptions;

    /** How many of the newest backups have their manifest read for the apps they hold; each is one small download. */
    private const int APPS_READ_FOR = 15;

    protected $signature = 'backup:status
        {environment=local : Environment whose backup state to read}
        {--guest= : Guest token of a rented space: show the backup of that space}
        {--context= : Target a specific kube-context}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Show whether backups are set up, their schedule, and the last one taken';

    public function handle(): int
    {
        $json = (bool) $this->flag('json');

        if ($json) {
            $this->enableJsonMode();
        }

        $this->renderHeader();

        $kubectl = Kubectl::forContext($this->resolveToolContext(
            (string) $this->argument('environment'),
            (string) $this->option('context') ?: null,
        ))->prefix();
        $guest = (string) $this->option('guest');
        if ($guest !== '') {
            return $this->guestStatus($kubectl, GuestSpace::validateToken($guest), $json);
        }

        $ns = $this->backupNamespace();
        $config = $this->readBackupConfig($kubectl, $ns);

        if ($config === null) {
            $status = ['success' => true, 'configured' => false];

            return $this->report($status, $json);
        }

        $status = [
            'success' => true,
            'configured' => true,
            'destination' => ['endpoint' => $config['endpoint'], 'bucket' => $config['bucket'], 'region' => $config['region']],
            'schedule' => $this->scheduleOf($kubectl, $ns),
            'backups' => $this->backupsAt($config),
            'recoveryCard' => $this->recoveryCard(),
            'renterBackedUp' => $this->renterBackedUpSpaces($kubectl),
        ];

        return $this->report($status, $json);
    }

    /**
     * Spaces whose renters back them up, which this backup leaves alone, with when each last
     * succeeded. Only the time: nothing of the renter's backup is readable from here.
     *
     * @return list<array{namespace: string, lastSuccessfulTime: ?string}>
     */
    protected function renterBackedUpSpaces(string $kubectl): array
    {
        $spaces = [];
        foreach ($this->renterBackedUpNamespaces($kubectl) as $namespace) {
            $times = preg_split('/\s+/', trim(Process::timeout(60)->run(
                "{$kubectl} get jobs -n ".escapeshellarg($namespace).' -l app=larakube-backup -o jsonpath='.escapeshellarg('{.items[*].status.completionTime}'),
            )->output())) ?: [];
            $times[] = (string) ($this->scheduleOf($kubectl, $namespace)['lastSuccessfulTime'] ?? '');
            $times = array_values(array_filter($times));
            sort($times);

            $spaces[] = ['namespace' => $namespace, 'lastSuccessfulTime' => $times === [] ? null : end($times)];
        }

        return $spaces;
    }

    /**
     * @return array{scheduled: bool, cron: ?string, timezone: ?string, suspended: bool, lastScheduleTime: ?string, lastSuccessfulTime: ?string}
     */
    protected function scheduleOf(string $kubectl, string $ns): array
    {
        $out = trim(Process::run("{$kubectl} get cronjob larakube-backup -n {$ns} -o json --ignore-not-found")->output());
        $job = $out === '' ? null : json_decode($out, true);

        if (! is_array($job)) {
            return ['scheduled' => false, 'cron' => null, 'timezone' => null, 'suspended' => false, 'lastScheduleTime' => null, 'lastSuccessfulTime' => null];
        }

        return [
            'scheduled' => true,
            'cron' => $job['spec']['schedule'] ?? null,
            'timezone' => $job['spec']['timeZone'] ?? null,
            'suspended' => (bool) ($job['spec']['suspend'] ?? false),
            'lastScheduleTime' => $job['status']['lastScheduleTime'] ?? null,
            'lastSuccessfulTime' => $job['status']['lastSuccessfulTime'] ?? null,
        ];
    }

    /**
     * What is at the destination. Reading it needs the `aws` CLI, so a machine
     * without it reports `available: false` rather than claiming there are none.
     *
     * @param  array<string, string>  $config
     * @return array{available: bool, count: int, incomplete: int, last: ?array{id: string, taken: string, bytes: int, items: int}, entries: list<array<string, mixed>>}
     */
    protected function backupsAt(array $config): array
    {
        if (! CliTool::AWS->isInstalled()) {
            return ['available' => false, 'count' => 0, 'incomplete' => 0, 'last' => null, 'entries' => []];
        }

        $runs = $this->listBackupRuns($config);
        $complete = array_filter($runs, fn (array $run): bool => $run['complete']);
        $last = $complete === [] ? null : $complete[array_key_last($complete)];
        $entry = fn (array $run): array => ['id' => $run['stamp'], 'taken' => $run['taken'], 'bytes' => $run['bytes'], 'items' => count($run['objects']) - 1, 'contents' => $this->contentsOf(array_keys($run['objects']))];

        return [
            'available' => true,
            'count' => count($complete),
            'incomplete' => count($runs) - count($complete),
            'last' => $last === null ? null : $entry($last),
            // Newest first, so one call answers both "when was the last backup" and "what is kept".
            'entries' => array_values(array_map(
                fn (array $run, int $position): array => $entry($run) + ['apps' => $position < self::APPS_READ_FOR ? $this->appsIn($config, $run['stamp']) : null],
                array_values(array_reverse($complete, true)),
                array_keys(array_values($complete)),
            )),
        ];
    }

    /**
     * A renter's backup: their own destination and schedule, in their space. No recovery card on
     * this machine; the secret key is the renter's.
     */
    protected function guestStatus(string $kubectl, string $token, bool $json): int
    {
        $config = app(GuestBackup::class)->readConfig($kubectl, $token);

        if ($config === null) {
            return $this->report(['success' => true, 'guest' => $token, 'configured' => false], $json);
        }

        return $this->report([
            'success' => true,
            'guest' => $token,
            'configured' => true,
            'destination' => ['endpoint' => $config['endpoint'], 'bucket' => $config['bucket'], 'region' => $config['region']],
            'recipient' => $config['recipient'],
            'schedule' => $this->scheduleOf($kubectl, GuestSpace::namespace($token)),
            'backups' => $this->backupsAt($config),
        ], $json);
    }

    /** @return array{exists: bool, path: string} */
    protected function recoveryCard(): array
    {
        $path = home_path('.larakube/backup-recovery.txt');

        return ['exists' => is_file($path), 'path' => $path];
    }

    /**
     * What one backup holds, by kind, read from its file names: `db-<name>.sql.gz`,
     * `vol-<name>.tar.gz`, `bkt-<name>.tar.gz` and `sec-<name>.json`, each with `.age` when encrypted.
     *
     * @param  array<int, string>  $objects
     * @return array{databases: list<string>, volumes: list<string>, storage: list<string>, keys: list<string>}
     */
    private function contentsOf(array $objects): array
    {
        $contents = ['databases' => [], 'volumes' => [], 'storage' => [], 'keys' => []];
        $shapes = ['databases' => '/^db-(.+)\.sql\.gz(\.age)?$/', 'volumes' => '/^vol-(.+)\.tar\.gz(\.age)?$/', 'storage' => '/^bkt-(.+)\.tar\.gz(\.age)?$/', 'keys' => '/^sec-(.+)\.json(\.age)?$/'];

        foreach ($objects as $object) {
            foreach ($shapes as $kind => $shape) {
                if (preg_match($shape, $object, $m) === 1) {
                    $contents[$kind][] = $m[1];
                }
            }
        }

        return array_map(function (array $names): array {
            sort($names);

            return $names;
        }, $contents);
    }

    /**
     * The installed apps one backup holds, read from its manifest: which app, the install it was
     * taken from, and how many items. Empty for a backup taken before items named their app.
     *
     * @param  array<string, string>  $config
     * @return list<array{app: string, instance: string, items: int}>
     */
    private function appsIn(array $config, string $stamp): array
    {
        $apps = [];

        foreach ((array) ($this->fetchManifest($config, $stamp)['items'] ?? []) as $item) {
            if (! is_array($item) || ! isset($item['app'], $item['instance'])) {
                continue;
            }

            $key = "{$item['app']}/{$item['instance']}";
            $apps[$key] ??= ['app' => (string) $item['app'], 'instance' => (string) $item['instance'], 'items' => 0];
            $apps[$key]['items']++;
        }

        ksort($apps);

        return array_values($apps);
    }

    /** @param  array<string, mixed>  $status */
    private function report(array $status, bool $json): int
    {
        if ($json) {
            $this->jsonOutput($status);

            return 0;
        }

        if (! $status['configured']) {
            $this->laraKubeWarn('No backup destination configured. Run `larakube backup:init` first.');

            return 0;
        }

        $schedule = $status['schedule'];
        $backups = $status['backups'];

        table(['', ''], [
            ['Destination', $status['destination']['endpoint'].'/'.$status['destination']['bucket']],
            ['Schedule', $schedule['scheduled'] ? ($schedule['suspended'] ? 'paused' : "{$schedule['cron']} ({$schedule['timezone']})") : 'not scheduled'],
            ['Last scheduled run', $schedule['lastSuccessfulTime'] ?? 'never'],
            ['Backups kept', $backups['available'] ? (string) $backups['count'] : 'unknown (aws CLI missing)'],
            ['Latest', $backups['last'] === null ? 'none' : "{$backups['last']['taken']} ({$this->humanBytes($backups['last']['bytes'])})"],
            isset($status['recoveryCard'])
                ? ['Recovery card', $status['recoveryCard']['exists'] ? $status['recoveryCard']['path'] : 'not found']
                : ['Public key', (string) ($status['recipient'] ?? '')],
        ]);

        if (($status['renterBackedUp'] ?? []) !== []) {
            $this->newLine();
            $this->line('  <fg=gray>Backed up by their renters, so left out of this backup:</>');
            table(['Space', 'Last renter backup'], array_map(fn (array $space): array => [$space['namespace'], $space['lastSuccessfulTime'] ?? 'never'], $status['renterBackedUp']));
        }

        return 0;
    }
}
