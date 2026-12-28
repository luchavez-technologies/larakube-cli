<?php

namespace App\Commands\Backup;

use App\Services\GuestSpace;

use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

/**
 * Puts one app's data from a backup into an install of that app, which may be a new install on
 * another server.
 *
 * A backup names each item after the install it came from, and a new install has other names.
 * What stays the same is what each item is to the app (its database, a volume the package lists,
 * its keys), so items are matched on that. The app must already be installed here: this fills
 * it, it doesn't create it. Nothing is restored unless every item of the app has a place.
 */
class BackupRestoreAppCommand extends BackupRestoreCommand
{
    private const array FILES = [
        'secret' => ['sec-', '.json'],
        'database' => ['db-', '.sql.gz'],
        'bucket' => ['bkt-', '.tar.gz'],
        'volume' => ['vol-', '.tar.gz'],
    ];

    protected $signature = 'backup:restore-app
        {environment=local : Environment whose cluster to restore into}
        {--app=       : The app, by the name its package uses (e.g. n8n)}
        {--from=      : The install the backup was taken from, as the backup names it}
        {--into=      : The install of the app on this server that receives the data, by name or by its address}
        {--backup=    : Which backup to use, e.g. 2026-08-08-031116 (defaults to the most recent complete one)}
        {--endpoint=  : Destination endpoint. Use when the cluster the backup came from is gone.}
        {--bucket=    : Destination bucket. Use when the cluster the backup came from is gone.}
        {--access-key= : Access key. Use when the cluster the backup came from is gone.}
        {--region=    : Region override (defaults to us-east-1 for AWS S3, auto otherwise).}
        {--recovery-file= : Path to recovery card file (default: ~/.larakube/backup-recovery.txt).}
        {--guest=     : Guest token of a rented space: restore into that space from its own backups}
        {--identity=  : With --guest: file holding the age secret key (AGE-SECRET-KEY-1…). Asked for when omitted.}
        {--keep       : Leave the unpacked archive on disk instead of deleting it.}
        {--force      : Skip the confirmation prompt}
        {--context=   : Target a specific kube-context}';

    protected $description = 'Restore one app\'s data from a backup into an install of that app, on this or another server';

    public function handle(): int
    {
        $this->renderHeader();

        $opened = $this->openBackup();
        if ($opened === null) {
            return 1;
        }
        [$kubectl, $config, $stamp, $manifest] = $opened;

        $owned = array_values(array_filter((array) $manifest['items'], fn (array $i): bool => isset($i['app'], $i['instance'], $i['role'])));
        if ($owned === []) {
            $this->laraKubeError("Backup {$stamp} doesn't say which app each item belongs to. Take a new backup, then restore from that one.");
            $this->forgetIdentity();

            return 1;
        }

        $apps = array_values(array_unique(array_column($owned, 'app')));
        $app = $this->flagOrPrompt('app', fn () => select('Which app?', $apps), 'the app to restore', 'n8n');
        $installs = array_values(array_unique(array_column(array_filter($owned, fn (array $i): bool => $i['app'] === $app), 'instance')));
        if ($installs === []) {
            $this->laraKubeError("Backup {$stamp} holds nothing for '{$app}'. It holds: ".implode(', ', $apps).'.');
            $this->forgetIdentity();

            return 1;
        }

        $from = $this->flagOrPrompt('from', fn () => select("Which install of {$app} in the backup?", $installs), 'the install the backup was taken from', $installs[0]);
        $into = $this->flagOrPrompt('into', fn () => text("Which install of {$app} on this server receives it?", default: $from), 'the install that receives the data', $from);

        // An install can be named by its address too, which is how LaraKube Cloud knows it.
        foreach ($this->installedDataAppsForBackup($kubectl) as $installed) {
            if ($installed->slug() === $app && $installed->host() === $into) {
                $into = $installed->instance();
            }
        }

        $source = array_values(array_filter($owned, fn (array $i): bool => $i['app'] === $app && $i['instance'] === $from));
        if ($source === []) {
            $this->laraKubeError("Backup {$stamp} holds no install of {$app} named '{$from}'. It holds: ".implode(', ', $installs).'.');
            $this->forgetIdentity();

            return 1;
        }

        $namespace = $this->guest !== null ? GuestSpace::namespace($this->guest) : null;
        $places = [];
        foreach ($this->backupItemOwners($kubectl) as $item => $owner) {
            if ($owner['app'] === $app && $owner['instance'] === $into && ($namespace === null || $owner['namespace'] === $namespace)) {
                [$kind, $name] = explode(':', $item, 2);
                $places["{$kind}:{$owner['role']}"] = $name;
            }
        }
        if ($places === []) {
            $this->laraKubeError("{$app} isn't installed here as '{$into}'. Install it first, then restore into it.");
            $this->forgetIdentity();

            return 1;
        }

        $homeless = array_values(array_filter($source, fn (array $i): bool => ! isset($places["{$i['kind']}:{$i['role']}"])));
        if ($homeless !== []) {
            $this->laraKubeError("The install '{$into}' has no place for: ".implode(', ', array_map(fn (array $i): string => "{$i['kind']} {$i['name']}", $homeless)).'.');
            $this->line('  <fg=gray>Nothing was restored. Install the same version of the app the backup was taken from.</>');
            $this->forgetIdentity();

            return 1;
        }

        // Keys first: data written with them is unreadable under the new install's own.
        $order = array_flip(array_keys(self::FILES));
        usort($source, fn (array $a, array $b): int => ($order[$a['kind']] ?? 9) <=> ($order[$b['kind']] ?? 9));

        $work = $this->workDir();
        $picked = [];
        $fetched = $this->fetchItems($config, $stamp, (array) $manifest['items'], array_map(fn (array $i): array => ['kind' => $i['kind'], 'name' => $i['name']], $source), $work) !== false;

        // The restore reads each file by its target's name, so the downloads take those names.
        // Two passes, so one item's new name can never be another's old one.
        foreach ($fetched ? $source : [] as $item) {
            [$prefix, $suffix] = self::FILES[$item['kind']];
            rename("{$work}/{$prefix}{$item['name']}{$suffix}", "{$work}/moving-{$prefix}{$item['name']}{$suffix}");
        }
        foreach ($fetched ? $source : [] as $item) {
            [$prefix, $suffix] = self::FILES[$item['kind']];
            $target = $places["{$item['kind']}:{$item['role']}"];
            rename("{$work}/moving-{$prefix}{$item['name']}{$suffix}", "{$work}/{$prefix}{$target}{$suffix}");
            $picked[] = ['kind' => $item['kind'], 'name' => $target];
        }

        $exit = $fetched ? $this->restoreMany($kubectl, $work, "{$stamp} ({$app} {$from})", $picked) : 1;

        $this->cleanUp($work, $exit !== 0);
        $this->forgetIdentity();

        return $exit;
    }
}
