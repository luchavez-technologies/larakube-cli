<?php

namespace App\Services;

use App\Support\BackupTools;
use App\Traits\InteractsWithBackup;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Spatie\TemporaryDirectory\TemporaryDirectory;

/**
 * Renders and applies the nightly backup CronJob.
 *
 * The CronJob carries its list of what to back up, fixed when it is rendered. `backup:schedule`
 * renders it, and so does every app install and removal (refreshIfScheduled()), so an app added
 * later is covered from the next night without anyone scheduling again.
 */
class BackupSchedule
{
    use InteractsWithBackup;

    public const string CRONJOB = 'larakube-backup';

    public const string PRUNE_ANNOTATION = 'larakube.app/prune-after-days';

    /** What `backup:schedule` and LaraKube Cloud use when nothing else is chosen. */
    public const int DEFAULT_PRUNE_AFTER_DAYS = 7;

    /**
     * The CronJob manifest, or null when Commons runs no database the backup can dump.
     *
     * @return array{manifest: string, volumes: int, secrets: int, driver: string, namespaces: list<string>}|null
     */
    public function render(string $kubectl, string $schedule, string $timezone, int $pruneAfterDays): ?array
    {
        $driver = $this->commonsDatabaseDriver($kubectl);
        if ($driver === null) {
            return null;
        }

        $volumes = $this->backupVolumeTargets($kubectl);
        $secrets = $this->backupSecretTargets($kubectl);

        $manifest = view('k8s.backup.cronjob', [
            'schedule' => $schedule,
            'timezone' => $timezone,
            'volumes' => $volumes,
            'secrets' => $secrets,
            'dbDriver' => $driver->value,
            'dbService' => $driver->commonsServiceName(),
            'dbListCommand' => $driver->commonsListDatabasesCommand(),
            // Databases of rented spaces their renters back up themselves.
            'skipDatabases' => $this->renterBackedUpDatabases($kubectl),
            // A placeholder, not "$db": the rendered command is single-quoted
            // in the job script (MySQL's own -p"$VAR" makes another layer of
            // double quotes impossible), so the name is substituted by sed.
            'dbDumpTemplate' => $driver->commonsBackupCommand('__DB__'),
            'pruneAfterDays' => $pruneAfterDays,
            'ownerLookup' => $this->ownerLookup($this->backupItemOwners($kubectl)),
        ])->render();

        return [
            'manifest' => $manifest,
            'volumes' => count($volumes),
            'secrets' => count($secrets),
            'driver' => $driver->value,
            // Where the job may exec into pods, as the template binds it.
            'namespaces' => collect($volumes)->pluck('namespace')->push('larakube-plex')->unique()->sort()->values()->all(),
        ];
    }

    public function apply(string $kubectl, string $manifest): bool
    {
        $temporaryDirectory = TemporaryDirectory::make();
        $path = $temporaryDirectory->path('larakube-backup-cron.yaml');
        file_put_contents($path, $manifest);

        try {
            return Process::timeout(300)->run("{$kubectl} apply -f ".escapeshellarg($path))->successful();
        } finally {
            $temporaryDirectory->delete();
        }
    }

    /**
     * Re-render the scheduled CronJob with today's targets, keeping its schedule, timezone and
     * pruning. Null when no backup is scheduled on this cluster; false when the refresh failed.
     */
    public function refreshIfScheduled(string $kubectl): ?bool
    {
        $live = Process::timeout(60)->run(
            "{$kubectl} get cronjob ".self::CRONJOB.' -n '.$this->backupNamespace().' -o json --ignore-not-found',
        );
        $cronJob = $live->successful() ? json_decode(trim($live->output()), true) : null;

        if (! is_array($cronJob) || ! is_string($cronJob['spec']['schedule'] ?? null)) {
            return null;
        }

        $timezone = (string) ($cronJob['spec']['timeZone'] ?? 'UTC');
        $prune = (int) ($cronJob['metadata']['annotations'][self::PRUNE_ANNOTATION] ?? self::DEFAULT_PRUNE_AFTER_DAYS);
        $rendered = $this->render($kubectl, $cronJob['spec']['schedule'], $timezone !== '' ? $timezone : 'UTC', max(0, $prune));

        return $rendered !== null && $this->apply($kubectl, $rendered['manifest']);
    }

    public function isScheduled(string $kubectl): bool
    {
        return trim(Process::timeout(60)->run(
            "{$kubectl} get cronjob ".self::CRONJOB.' -n '.$this->backupNamespace().' -o name --ignore-not-found',
        )->output()) !== '';
    }

    /**
     * Take the scheduled backup now and wait for it. It is the same Job the schedule starts, so the
     * data is read, encrypted and uploaded on the server, and never passes through this machine.
     *
     * @return array{job: string, state: 'succeeded'|'failed'|'not-started'|null, stamp: string|null, logs: string}
     */
    public function runNow(string $kubectl): array
    {
        $namespace = $this->backupNamespace();
        $running = BackupTools::runningJob($kubectl, $namespace);
        if ($running !== null) {
            return $this->follow($kubectl, $namespace, $running);
        }

        $job = self::CRONJOB.'-'.date('YmdHis');
        $result = ['job' => $job, 'state' => null, 'stamp' => null, 'logs' => ''];

        // Apps installed since the schedule was last written are in this backup too.
        $this->refreshIfScheduled($kubectl);

        // Read as objects: an empty one written back as a list is refused by Kubernetes.
        $cronJob = json_decode(Process::timeout(60)->run("{$kubectl} get cronjob ".self::CRONJOB." -n {$namespace} -o json")->output());
        $spec = $cronJob->spec->jobTemplate->spec ?? null;
        if (! is_object($spec)) {
            return ['state' => 'not-started', 'logs' => 'The schedule could not be read from the server.'] + $result;
        }

        $spec->ttlSecondsAfterFinished = 86400;
        $started = Process::timeout(120)->input((string) json_encode([
            'apiVersion' => 'batch/v1',
            'kind' => 'Job',
            'metadata' => ['name' => $job, 'namespace' => $namespace, 'labels' => ['app' => self::CRONJOB, 'app.kubernetes.io/managed-by' => 'larakube']],
            'spec' => $spec,
        ], JSON_UNESCAPED_SLASHES))->run("{$kubectl} apply -f -");
        if (! $started->successful()) {
            return ['state' => 'not-started', 'logs' => trim($started->errorOutput())] + $result;
        }

        return $this->follow($kubectl, $namespace, $job);
    }

    /** @return array{job: string, state: 'succeeded'|'failed'|null, stamp: string|null, logs: string} */
    private function follow(string $kubectl, string $namespace, string $job): array
    {
        $result = ['job' => $job, 'state' => null, 'stamp' => null, 'logs' => ''];

        $deadline = now()->addHours(3);
        while (now()->lessThan($deadline)) {
            $status = json_decode(Process::timeout(60)->run("{$kubectl} get job {$job} -n {$namespace} -o jsonpath=".escapeshellarg('{.status}'))->output(), true);
            if ((int) ($status['succeeded'] ?? 0) > 0) {
                $result['state'] = 'succeeded';
                break;
            }
            // A failed pod is tried again, so only the Job's own verdict counts.
            if (collect((array) ($status['conditions'] ?? []))->contains(fn (mixed $condition): bool => is_array($condition) && ($condition['type'] ?? '') === 'Failed' && ($condition['status'] ?? '') === 'True')) {
                $result['state'] = 'failed';
                break;
            }
            Sleep::for(5)->seconds();
        }

        $result['logs'] = trim(Process::timeout(60)->run("{$kubectl} logs job/{$job} -n {$namespace} --all-containers --prefix=false --tail=200")->output());
        $result['stamp'] = preg_match('#s3://[^/\s]+/larakube/([0-9-]+)/#', $result['logs'], $m) === 1 ? $m[1] : null;

        return $result;
    }
}
