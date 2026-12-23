<?php

namespace App\Commands\Backup;

use App\Services\GuestBackup;
use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Traits\ConfirmsDestructiveAction;
use App\Traits\DeploysClusterTool;
use App\Traits\InteractsWithBackup;
use App\Traits\InteractsWithClusterContext;
use App\Traits\LaraKubeOutput;
use App\Traits\RequiresFlagsWhenNonInteractive;
use Illuminate\Support\Facades\Process;
use LaravelZero\Framework\Commands\Command;

/**
 * Remove the nightly backup CronJob and the exec permission it needed.
 *
 * A real command, not a `--remove` flag on backup:schedule: stopping automated
 * backups is a distinct decision with its own consequence, and it should be
 * possible to say without touching the destination config.
 *
 * The destination Secret and everything already in the bucket are left alone —
 * unscheduling means "stop taking new backups", never "discard the old ones".
 */
class BackupUnscheduleCommand extends Command
{
    use ConfirmsDestructiveAction, DeploysClusterTool, InteractsWithBackup, InteractsWithClusterContext, LaraKubeOutput, RequiresFlagsWhenNonInteractive;

    protected $signature = 'backup:unschedule
        {environment=local : Environment whose cluster to stop scheduling on}
        {--force   : Skip the confirmation prompt}
        {--guest=  : Guest token of a rented space: stop the backup of that space only}
        {--context= : Target a specific kube-context}';

    protected $description = 'Remove the nightly backup CronJob';

    public function handle(): int
    {
        $this->renderHeader();

        $env = (string) $this->argument('environment');
        $context = $this->resolveToolContext($env, (string) $this->option('context') ?: null);
        $kubectl = Kubectl::forContext($context)->prefix();
        $ns = $this->backupNamespace();

        if ((string) $this->option('guest') !== '') {
            return $this->unscheduleGuest($kubectl, $env, GuestSpace::validateToken((string) $this->option('guest')));
        }

        $exists = trim(Process::run(
            "{$kubectl} get cronjob larakube-backup -n {$ns} --no-headers --ignore-not-found",
        )->output()) !== '';

        if (! $exists) {
            $this->laraKubeInfo('No backup CronJob is scheduled — nothing to do.');

            return 0;
        }

        if (! $this->confirmDestructive([
            'Stop taking automated backups on this cluster.',
            'Existing backups and the destination config are left untouched.',
            'Nothing will run nightly until `backup:schedule` is run again.',
        ])) {
            return 0;
        }

        $namespaces = collect($this->backupVolumeTargets($kubectl))
            ->pluck('namespace')->push('larakube-plex')->unique()->sort();

        $ok = $this->withSpin('Removing the backup CronJob...', function () use ($kubectl, $ns, $namespaces) {
            $result = Process::run(
                "{$kubectl} delete cronjob/larakube-backup serviceaccount/larakube-backup -n {$ns} --ignore-not-found",
            );

            // The exec grant is the point of the whole design; leaving it behind
            // would keep a standing permission with nothing using it.
            foreach ($namespaces as $namespace) {
                Process::run("{$kubectl} delete rolebinding/larakube-backup -n {$namespace} --ignore-not-found");
            }

            // By label too: a namespace whose app was removed since the last
            // schedule still holds a binding the target list no longer names.
            Process::run("{$kubectl} delete rolebinding -A -l larakube.app/backup-access=true --ignore-not-found");
            Process::run("{$kubectl} delete clusterrole/larakube-backup clusterrole/larakube-backup-secrets --ignore-not-found");

            return $result->successful();
        });

        if (! $ok) {
            $this->laraKubeError('Failed to remove the CronJob.');

            return 1;
        }

        $this->laraKubeNewLine();
        $this->laraKubeInfo('✅ Automated backups stopped.');
        $this->newLine();
        $this->line('  <fg=gray>Existing backups are untouched:</> <fg=blue>larakube backup:list '.$env.'</>');
        $this->line("  <fg=gray>Take one by hand:</>              <fg=blue>larakube backup:run {$env}</>");
        $this->newLine();

        return 0;
    }

    /** The renter's CronJob only; their destination and their backups stay. */
    protected function unscheduleGuest(string $kubectl, string $env, string $token): int
    {
        $namespace = GuestSpace::namespace($token);
        $exists = trim(Process::run(
            "{$kubectl} get cronjob ".GuestBackup::CRONJOB.' -n '.escapeshellarg($namespace).' --no-headers --ignore-not-found',
        )->output()) !== '';

        if (! $exists) {
            // A mark left without a schedule would leave the space backed up by nobody.
            app(GuestBackup::class)->markBackedUpByRenter($kubectl, $token, false);
            $this->laraKubeInfo("No backup is scheduled in {$namespace} — nothing to do.");

            return 0;
        }

        if (! $this->confirmDestructive([
            "Stop taking automated backups of {$namespace}.",
            'Its backups and its destination are left untouched, and the server\'s own backup covers the space again.',
        ])) {
            return 0;
        }

        $ok = $this->withSpin('Removing the backup CronJob...', fn () => Process::run(
            "{$kubectl} delete cronjob/".GuestBackup::CRONJOB.' -n '.escapeshellarg($namespace).' --ignore-not-found',
        )->successful());

        if (! $ok) {
            $this->laraKubeError('Failed to remove the CronJob.');

            return 1;
        }

        app(GuestBackup::class)->markBackedUpByRenter($kubectl, $token, false);
        $this->laraKubeInfo("✅ Automated backups of {$namespace} stopped. The server's own backup covers it again.");
        $this->line("  <fg=gray>Take one by hand:</> <fg=blue>larakube backup:run {$env} --guest={$token}</>");

        return 0;
    }
}
