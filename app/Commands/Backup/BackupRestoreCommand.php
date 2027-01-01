<?php

namespace App\Commands\Backup;

use App\Apps\Commons\CommonsCache;
use App\Enums\DatabaseDriver;
use App\Services\Backup\DatabaseRestorer;
use App\Services\GuestBackup;
use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Services\PlexService;
use App\Support\BackupTools;
use App\Traits\ConfirmsDestructiveAction;
use App\Traits\DeploysClusterTool;
use App\Traits\InteractsWithBackup;
use App\Traits\InteractsWithClusterContext;
use App\Traits\LaraKubeOutput;
use App\Traits\RequiresFlagsWhenNonInteractive;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\password;

use LaravelZero\Framework\Commands\Command;

/**
 * Fetch, decrypt and inspect a backup — and restore from it.
 *
 * Verification is the default and the important mode. An untested backup is a
 * hypothesis; this proves the archive downloads, the passphrase decrypts it,
 * and the expected dumps are inside, without touching the live cluster. Only a
 * named --database/--volume, or an explicit selection at the prompt, writes
 * anything, and both go through one destructive confirmation.
 *
 * Volumes restore through a throwaway pod rather than the service's own. See
 * restoreVolume() for why the obvious recipe cannot work.
 */
class BackupRestoreCommand extends Command
{
    use ConfirmsDestructiveAction, DeploysClusterTool, InteractsWithBackup, InteractsWithClusterContext, LaraKubeOutput, RequiresFlagsWhenNonInteractive;

    private const int DOWNLOAD_TRIES = 3;

    protected $signature = 'backup:restore
        {environment=local : Environment whose cluster to restore into}
        {--backup=    : Which backup to use, e.g. 2026-08-08-031116 (defaults to the most recent complete one)}
        {--deep       : Download and decrypt EVERY item to prove the backup is readable. This is the drill.}
        {--endpoint=  : Destination endpoint. Use when the cluster is gone.}
        {--bucket=    : Destination bucket. Use when the cluster is gone.}
        {--access-key= : Access key. Use when the cluster is gone.}
        {--region=    : Region override (defaults to us-east-1 for AWS S3, auto otherwise).}
        {--recovery-file= : Path to recovery card file (default: ~/.larakube/backup-recovery.txt).}
        {--database=  : Restore just this database, live. Destructive.}
        {--volume=    : Restore just this volume, live. Destructive — scales its service down first.}
        {--secret=    : Restore just these saved app keys (e.g. the n8n encryption key), live. Destructive.}
        {--storage=   : With --guest: restore just this storage bucket, live. Destructive: files added since are removed.}
        {--guest=     : Guest token of a rented space: restore that space from its own backups}
        {--identity=  : With --guest: file holding the age secret key (AGE-SECRET-KEY-1…). Asked for when omitted.}
        {--dry-run    : Verify only, and never offer to restore. Default when nothing is named.}
        {--keep       : Leave the unpacked archive on disk instead of deleting it.}
        {--force      : Skip the confirmation prompt}
        {--context=   : Target a specific kube-context}';

    protected $description = 'Verify a backup, or restore databases, volumes and app keys from it';

    /** The renter's space this restore is for, or null for the whole server. */
    protected ?string $guest = null;

    /** The kube-context this run restores into. */
    protected ?string $clusterContext = null;

    /** The age secret key file for this run. */
    protected ?string $identityFile = null;

    /** Whether this run wrote $identityFile itself (from the prompt), so deletes it at the end. */
    protected bool $ownsIdentityFile = false;

    public function handle(): int
    {
        $this->renderHeader();

        $opened = $this->openBackup();
        if ($opened === null) {
            return 1;
        }
        [$kubectl, $config, $stamp, $manifest] = $opened;

        $items = $manifest['items'];
        $dbs = array_values(array_filter($items, fn (array $i) => $i['kind'] === 'database'));
        $vols = array_values(array_filter($items, fn (array $i) => $i['kind'] === 'volume'));
        $secs = array_values(array_filter($items, fn (array $i) => $i['kind'] === 'secret'));
        $bkts = array_values(array_filter($items, fn (array $i) => $i['kind'] === 'bucket'));

        $this->laraKubeNewLine();
        $this->laraKubeInfo("Backup {$stamp}");
        $this->newLine();
        $this->line('  <fg=gray>Taken:</>     <fg=blue>'.($manifest['taken_at'] ?? 'unknown').'</>');
        $this->line('  <fg=gray>Contains:</>  <fg=blue>'.count($dbs).'</> <fg=gray>databases,</> <fg=blue>'.count($vols).'</> <fg=gray>volumes,</> <fg=blue>'.count($secs).'</> <fg=gray>app keys</>'.($bkts !== [] ? ', <fg=blue>'.count($bkts).'</> <fg=gray>buckets</>' : ''));
        $paused = array_values(array_filter((array) ($manifest['paused'] ?? []), 'is_string'));
        if ($paused !== []) {
            $this->line('  <fg=gray>Paused then, not in this backup:</> <fg=blue>'.implode(', ', $paused).'</>');
        }
        $this->newLine();

        $database = (string) ($this->option('database') ?? '');
        $volume = (string) ($this->option('volume') ?? '');
        $secret = (string) ($this->option('secret') ?? '');
        $storage = (string) ($this->option('storage') ?? '');

        // --deep is the drill. Per-item restore means the default path no
        // longer proves the archive is readable end to end, so verification has
        // to become something you ask for — otherwise this layout silently
        // removes the only evidence the backups work.
        if ($this->option('deep')) {
            $exit = $this->verifyDeep($config, $stamp, $items);
            $this->forgetIdentity();

            return $exit;
        }

        // --dry-run wins over every naming flag. It reads as "prove it, safely",
        // and combined with --force it would otherwise skip the one confirmation
        // prompt and overwrite live data — the opposite of what was asked.
        if ($this->option('dry-run')) {
            if ($database !== '' || $volume !== '' || $secret !== '' || $storage !== '') {
                $this->laraKubeWarn('--dry-run given, so nothing was restored. Drop it to restore.');
            }

            $this->line('  <fg=gray>Listing only — nothing was downloaded. To prove the data really');
            $this->line('  restores, run</> <fg=blue>larakube backup:restore --deep</><fg=gray>.</>');
            $this->newLine();

            return 0;
        }

        if ($database === '' && $volume === '' && $secret === '' && $storage === '') {
            $picked = $this->offerRestoreTargets($dbs, $vols, $secs, $bkts);

            if ($picked === []) {
                $this->line('  <fg=gray>Nothing restored.</> <fg=gray>Name a target with</> <fg=blue>--database=</> <fg=gray>or</> <fg=blue>--volume=</><fg=gray>, or verify everything with</> <fg=blue>--deep</><fg=gray>.</>');
                $this->newLine();

                return 0;
            }
        } else {
            $picked = [];
            if ($database !== '') {
                $picked[] = ['kind' => 'database', 'name' => $database];
            }
            if ($volume !== '') {
                $picked[] = ['kind' => 'volume', 'name' => $volume];
            }
            if ($secret !== '') {
                $picked[] = ['kind' => 'secret', 'name' => $secret];
            }
            if ($storage !== '') {
                $picked[] = ['kind' => 'bucket', 'name' => $storage];
            }
        }

        $work = $this->workDir();
        $exit = $this->fetchItems($config, $stamp, $items, $picked, $work) === false
            ? 1
            : $this->restoreMany($kubectl, $work, $stamp, $picked);

        $this->cleanUp($work, $exit !== 0);
        $this->forgetIdentity();

        return $exit;
    }

    /**
     * Finds the backup this run is about and reads its manifest, saying why when it can't.
     *
     * @return array{0: string, 1: array<string, string>, 2: string, 3: array<string, mixed>}|null
     */
    protected function openBackup(): ?array
    {
        $this->clusterContext = $this->resolveToolContext(
            (string) $this->argument('environment'),
            (string) $this->option('context') ?: null,
        );
        $kubectl = Kubectl::forContext($this->clusterContext)->prefix();
        $this->guest = (string) $this->option('guest') !== '' ? GuestSpace::validateToken((string) $this->option('guest')) : null;
        $config = $this->guest !== null
            ? app(GuestBackup::class)->readConfig($kubectl, $this->guest)
            : $this->resolveRestoreConfig($kubectl);

        if ($config === null && $this->guest !== null) {
            $this->laraKubeError('No backup destination configured for '.GuestSpace::namespace($this->guest).'.');

            return null;
        }

        if ($config === null) {
            $this->laraKubeError('No backup destination available.');
            $this->newLine();
            $this->line('  <fg=gray>Either run `larakube backup:init` on a live cluster, or — if the cluster');
            $this->line('  is gone, which is what this command is for — pass the destination directly:</>');
            $this->newLine();
            $this->line('  <fg=blue>larakube backup:restore --recovery-file=~/.larakube/backup-recovery.txt</>');
            $this->newLine();
            $this->line('  <fg=gray>Or pass --endpoint= --bucket= --access-key= with LARAKUBE_BACKUP_SECRET_KEY');
            $this->line('  and LARAKUBE_BACKUP_PASSPHRASE in the environment. Credentials are on the');
            $this->line('  recovery card `backup:init` wrote to ~/.larakube/backup-recovery.txt.</>');
            $this->newLine();

            return null;
        }

        $stamp = (string) ($this->option('backup') ?: $this->latestCompleteRun($config));

        if ($stamp === '') {
            $this->laraKubeError('No completed backups found at the destination.');
            $this->line('  <fg=gray>A run that died mid-upload writes no manifest and is never');
            $this->line('  offered for restore. Check</> <fg=blue>larakube backup:list</><fg=gray>.</>');

            return null;
        }

        // The manifest alone, not the data. This is the whole point of the
        // per-item layout: the picker is built from a few hundred bytes, so
        // restoring a 39KB database no longer downloads 55MB first.
        $manifest = null;
        $this->withSpin("Reading the manifest for {$stamp}...", function () use ($config, $stamp, &$manifest): void {
            $manifest = $this->fetchManifest($config, $stamp);
        });

        if ($manifest === null) {
            $this->laraKubeError("No readable manifest for '{$stamp}' — that backup did not finish.");

            return null;
        }

        if (($manifest['encryption'] ?? '') === 'age' && ! $this->prepareIdentity()) {
            return null;
        }

        return [$kubectl, $config, $stamp, $manifest];
    }

    /**
     * The age secret key that unlocks a renter's backups. It stays on this machine: the backup
     * is downloaded and decrypted here, as for every restore.
     */
    protected function prepareIdentity(): bool
    {
        if (! Process::run('command -v age')->successful()) {
            $this->laraKubeError('This backup is encrypted with age, which is not installed here.');
            $this->line('  <fg=gray>Install it, then run this again:</> <fg=blue>brew install age</> <fg=gray>(or your package manager)</>');

            return false;
        }

        $given = (string) ($this->option('identity') ?? '');
        if ($given !== '') {
            if (! is_readable($given)) {
                $this->laraKubeError("Can't read the secret key file {$given}.");

                return false;
            }
            $this->identityFile = $given;

            return true;
        }

        if ($this->cannotPrompt()) {
            $this->laraKubeError('This backup needs its secret key. Pass --identity=<file holding AGE-SECRET-KEY-1…>.');

            return false;
        }

        $key = trim((string) password(label: 'Secret key for these backups', placeholder: 'AGE-SECRET-KEY-1…', required: true));
        $file = tempnam(sys_get_temp_dir(), 'larakube-age-');
        if ($file === false) {
            return false;
        }
        chmod($file, 0600);
        file_put_contents($file, $key."\n");
        $this->identityFile = $file;
        $this->ownsIdentityFile = true;

        return true;
    }

    protected function forgetIdentity(): void
    {
        if ($this->ownsIdentityFile && $this->identityFile !== null) {
            @unlink($this->identityFile);
        }
        $this->identityFile = null;
        $this->ownsIdentityFile = false;
    }

    /**
     * A private working directory for this run.
     *
     * date('His') alone repeats every 24h, and a second run landing in a
     * populated dir would mix two backups' files together.
     */
    protected function workDir(): string
    {
        $work = sys_get_temp_dir().'/larakube-restore-'.date('Ymd-His').'-'.substr(bin2hex(random_bytes(3)), 0, 6);
        mkdir($work, 0700, true);

        return $work;
    }

    /**
     * Download and decrypt exactly the selected items.
     *
     * @param  array<string, string>  $config
     * @param  array<int, array{kind: string, name: string, object: string, bytes: int}>  $items
     * @param  array<int, array{kind: string, name: string}>  $picked
     */
    protected function fetchItems(array $config, string $stamp, array $items, array $picked, string $work): bool
    {
        foreach ($picked as $want) {
            $item = collect($items)->first(
                fn (array $i) => $i['kind'] === $want['kind'] && $i['name'] === $want['name'],
            );

            if ($item === null) {
                $this->laraKubeError("Backup {$stamp} contains no {$want['kind']} '{$want['name']}'.");

                return false;
            }

            if (! $this->fetchItem($config, $stamp, $item, $work)) {
                $this->laraKubeError("Could not download or decrypt {$item['kind']} {$item['name']}.");

                return false;
            }
        }

        return true;
    }

    /**
     * One object: download, decrypt, land it where the restore code expects.
     *
     * @param  array<string, string>  $config
     * @param  array{kind: string, name: string, object: string, bytes: int}  $item
     */
    protected function fetchItem(array $config, string $stamp, array $item, string $work): bool
    {
        $sealed = "{$work}/{$item['object']}";
        // Strip the .enc the uploader added: everything downstream reads
        // db-<name>.sql.gz / vol-<name>.tar.gz.
        $plain = "{$work}/".substr($item['object'], 0, -4);
        $key = $this->backupRunPrefix($stamp, $this->backupRoot($config)).$item['object'];
        $size = $this->humanBytes($item['bytes']);

        // A renter's backups are encrypted to their age public key; the server-wide backup
        // with the passphrase. Both suffixes are four characters, so $plain is the same.
        $decrypt = str_ends_with($item['object'], '.age')
            ? fn (): ?ProcessResult => $this->identityFile === null ? null : Process::timeout(600)->run(
                'age -d -i '.escapeshellarg($this->identityFile).' -o '.escapeshellarg($plain).' '.escapeshellarg($sealed),
            )
            : fn (): ProcessResult => Process::timeout(600)->env(['PASSPHRASE' => $config['passphrase'] ?? ''])->run(
                'openssl enc -d -aes-256-cbc -pbkdf2 -pass env:PASSPHRASE'
                .' -in '.escapeshellarg($sealed).' -out '.escapeshellarg($plain),
            );

        $problem = '';
        $fetched = $this->withSpin("Downloading {$item['name']} ({$size})...", function () use ($config, $key, $sealed, $decrypt, &$problem): bool {
            // A restore is the worst moment to give up on one dropped connection.
            for ($try = 1; $try <= self::DOWNLOAD_TRIES; $try++) {
                $download = Process::timeout(1800)->env($this->backupAwsEnv($config))->run(
                    'aws --endpoint-url '.escapeshellarg($config['endpoint'])
                    .' s3 cp '.escapeshellarg("s3://{$config['bucket']}/{$key}").' '.escapeshellarg($sealed),
                );
                if ($download->successful()) {
                    break;
                }
                if ($try === self::DOWNLOAD_TRIES) {
                    $problem = 'The download failed: '.trim($download->errorOutput());

                    return false;
                }
                Sleep::for($try * 5)->seconds();
            }

            $opened = $decrypt();
            if ($opened?->successful() === true) {
                return true;
            }
            $problem = 'It downloaded, but '.(str_ends_with($sealed, '.age') ? 'the recovery key' : 'the passphrase').' did not open it.';

            return false;
        });

        if (! $fetched) {
            $this->line("  <fg=gray>{$problem}</>");
        }

        return $fetched;
    }

    /**
     * The drill: pull and decrypt every item, and say which ones failed.
     *
     * Reports per item rather than aborting on the first failure — during a
     * verification you want the whole picture, not the first symptom.
     *
     * @param  array<string, string>  $config
     * @param  array<int, array{kind: string, name: string, object: string, bytes: int}>  $items
     */
    protected function verifyDeep(array $config, string $stamp, array $items): int
    {
        $work = $this->workDir();
        $failed = [];

        foreach ($items as $item) {
            if (! $this->fetchItem($config, $stamp, $item, $work)) {
                $failed[] = "{$item['kind']} {$item['name']}";
            }
        }

        $this->cleanUp($work);
        $this->laraKubeNewLine();

        if ($failed !== []) {
            $this->laraKubeError('Verification FAILED for: '.implode(', ', $failed));
            $this->newLine();
            $this->line('  <fg=gray>These objects are named in the manifest but could not be downloaded');
            $this->line('  or decrypted. This backup would not fully restore.</>');
            $this->newLine();

            return 1;
        }

        $this->laraKubeInfo('✅ Every item downloads and decrypts — '.count($items).' objects.');
        $this->newLine();
        $this->line('  <fg=gray>That proves the archive is readable. It does not prove the data is');
        $this->line('  good — only an actual restore does that.</>');
        $this->newLine();

        return 0;
    }

    /**
     * Ask which items to restore.
     *
     * Nothing is pre-selected on purpose: this prompt appears on the plain
     * verification path, so Enter has to be the answer that changes nothing.
     *
     * @param  array<int, array{kind: string, name: string, object: string, bytes: int}>  $dbs
     * @param  array<int, array{kind: string, name: string, object: string, bytes: int}>  $vols
     * @param  array<int, array{kind: string, name: string, object: string, bytes: int}>  $secs
     * @param  array<int, array{kind: string, name: string, object: string, bytes: int}>  $bkts
     * @return array<int, array{kind: string, name: string}>
     */
    protected function offerRestoreTargets(array $dbs, array $vols, array $secs = [], array $bkts = []): array
    {
        if ($this->cannotPrompt()) {
            $this->line('  <fg=gray>Restore one database:</> <fg=blue>larakube backup:restore --database=<database></>');
            $this->line('  <fg=gray>Restore one volume:</>   <fg=blue>larakube backup:restore --volume=forgejo</>');
            $this->line('  <fg=gray>Restore app keys:</>     <fg=blue>larakube backup:restore --secret=<name></>');
            $this->newLine();

            return [];
        }

        $byLargest = fn (array $a, array $b) => $b['bytes'] <=> $a['bytes'];
        usort($dbs, $byLargest);
        usort($vols, $byLargest);

        $options = [];
        foreach ($dbs as $item) {
            $options["database:{$item['name']}"] = sprintf('database  %-22s %s', $item['name'], $this->humanBytes($item['bytes']));
        }
        foreach ($vols as $item) {
            $options["volume:{$item['name']}"] = sprintf('volume    %-22s %s', $item['name'], $this->humanBytes($item['bytes']));
        }
        foreach ($secs as $item) {
            $options["secret:{$item['name']}"] = sprintf('app keys  %-22s %s', $item['name'], $this->humanBytes($item['bytes']));
        }
        foreach ($bkts as $item) {
            $options["bucket:{$item['name']}"] = sprintf('bucket    %-22s %s', $item['name'], $this->humanBytes($item['bytes']));
        }

        if ($options === []) {
            return [];
        }

        $selected = multiselect(
            label: 'Restore anything from this backup?',
            options: $options,
            default: [],
            // The list IS the inventory now, so it must not scroll — a hidden
            // row is the one you needed. Prompts defaults to 5.
            scroll: max(10, count($options)),
            hint: 'Nothing is selected — press Enter to exit without downloading. Only what you pick is fetched. Volumes scale their service down first.',
        );

        return collect($selected)->map(function (string $key) {
            [$kind, $name] = explode(':', $key, 2);

            return ['kind' => $kind, 'name' => $name];
        })->all();
    }

    /**
     * Restore each selected item, confirming once for the whole set.
     *
     * @param  array<int, array{kind: string, name: string}>  $picked
     */
    protected function restoreMany(string $kubectl, string $work, string $object, array $picked): int
    {
        $lines = collect($picked)->map(fn (array $i) => "  {$i['kind']} {$i['name']}")->all();

        if (! $this->confirmDestructive(array_merge(
            ["Overwrite the following with the copy from {$object}:"],
            $lines,
            ['Every change made since that backup will be lost.'],
        ))) {
            return 1;
        }

        $failed = [];
        $databases = [];

        foreach ($picked as $item) {
            $ok = match (true) {
                $item['kind'] === 'secret' => $this->restoreSecret($kubectl, $work, $item['name']),
                $item['kind'] === 'bucket' && $this->guest !== null => $this->restoreGuestBucket($kubectl, $work, $item['name']),
                $item['kind'] === 'bucket' => false,
                $item['kind'] === 'database' && $this->guest !== null => $this->restoreGuestDatabase($kubectl, $work, $item['name']),
                $item['kind'] === 'database' => $this->restoreDatabase($kubectl, $work, $item['name']),
                $this->guest !== null => $this->restoreGuestVolume($kubectl, $work, $item['name']),
                default => $this->restoreVolume($kubectl, $work, $item['name']),
            };

            if (! $ok) {
                $failed[] = "{$item['kind']} {$item['name']}";
            } elseif ($item['kind'] === 'database') {
                $databases[] = $item['name'];
            }
        }

        foreach ($databases === [] ? [] : (new CommonsCache(new PlexService($this->clusterContext)))->clearFor($databases) as $database) {
            $this->laraKubeWarn("The app using {$database} may show older answers for a while: its cache could not be emptied.");
        }

        $this->laraKubeNewLine();

        if ($failed !== []) {
            $this->laraKubeError('Restore incomplete. Failed: '.implode(', ', $failed));
            $this->line("  <fg=gray>The unpacked archive is kept at {$work} so you can finish by hand.</>");
            $this->newLine();

            return 1;
        }

        $this->laraKubeInfo('✅ Restored: '.collect($picked)->pluck('name')->implode(', '));
        $this->newLine();
        $this->line('  <fg=gray>Restart whatever uses this data so it reconnects.</>');
        $this->newLine();

        return 0;
    }

    protected function restoreDatabase(string $kubectl, string $work, string $database): bool
    {
        $dump = "{$work}/db-{$database}.sql.gz";

        if (! file_exists($dump)) {
            $this->laraKubeError("This backup contains no dump for '{$database}'.");

            return false;
        }

        // The dump was written by whatever engine Commons actually runs, so the
        // load has to be read off the same enum rather than assumed to be psql.
        $driver = $this->commonsDatabaseDriver($kubectl);

        if ($driver === null || $driver->commonsAdminRestoreCommand($database) === '') {
            $this->laraKubeError('Could not determine a restore command for the Commons database engine.');
            $this->line("  <fg=gray>The unpacked dump is at {$dump} — load it by hand.</>");

            return false;
        }

        $service = $driver->commonsServiceName();
        $restorer = DatabaseRestorer::forPod($kubectl, 'larakube-plex', "deploy/{$service}", $service);

        $ok = $this->withSpin(
            "Restoring database {$database} into {$driver->value}...",
            fn () => $restorer->restore($driver, $database, $dump, array_filter(['ownerRole' => $this->extraDatabaseLogin($kubectl, $database)])),
        );

        if (! $ok && $restorer->lastError() !== null) {
            $this->laraKubeError($restorer->lastError());
        }

        return $ok;
    }

    /**
     * The login that owns one of an app's extra databases. A main database's login has the
     * database's own name, so null for those.
     */
    protected function extraDatabaseLogin(string $kubectl, string $database): ?string
    {
        foreach ($this->installedDataAppsForBackup($kubectl) as $app) {
            foreach ($app->bindings() as $binding) {
                if (is_array($binding) && in_array($database, (array) ($binding['extra'] ?? []), true)) {
                    return (string) ($binding['user'] ?? $binding['database'] ?? '') ?: null;
                }
            }
        }

        return null;
    }

    /**
     * Restore one volume through a throwaway pod.
     *
     * The obvious recipe — scale to 0, then `kubectl exec` into the deployment —
     * cannot work: scaling to 0 deletes the only pod there is to exec into. And
     * untarring into a live service risks a half-written volume under a running
     * process, which is worse than the failure being restored from.
     */
    protected function restoreVolume(string $kubectl, string $work, string $name): bool
    {
        $archive = "{$work}/vol-{$name}.tar.gz";

        if (! file_exists($archive)) {
            $this->laraKubeError("This backup contains no archive for volume '{$name}'.");

            return false;
        }

        $target = collect($this->backupVolumeTargets($kubectl))->firstWhere('name', $name);

        if ($target === null) {
            $this->laraKubeError("'{$name}' is not a known volume target on this cluster.");

            return false;
        }

        $claim = $this->resolveVolumeClaim($kubectl, $target);

        if ($claim === null) {
            $this->laraKubeError("Could not find the PVC behind volume '{$name}'.");

            return false;
        }

        $ns = $target['namespace'];
        $deploy = $target['deployment'];
        $kind = (string) ($target['kind'] ?? 'deploy');
        $pod = "larakube-restore-{$name}";
        $replicas = $this->currentReplicas($kubectl, $ns, $deploy, $kind);

        return $this->withSpin("Restoring volume {$name}...", fn () => $this->restorePvcArchive(
            $kubectl,
            $ns,
            $deploy,
            $archive,
            [
                'kind' => $kind,
                'mode' => 'live-mounts',
                'podName' => $pod,
                'replicas' => $replicas,
                'claim' => $claim['claim'],
                'mountPath' => $claim['mountPath'],
                'subPath' => (string) ($claim['subPath'] ?? ''),
                'extractDir' => dirname($target['paths'][0]),
            ],
        ));
    }

    /**
     * Put an app's saved keys back into its Secret.
     *
     * Only the Secret's data and type come from the backup; the name and namespace are the
     * app's on this cluster today, so a reinstalled app gets its old keys back. Values are
     * written to a private file for `kubectl apply` and never printed.
     */
    protected function restoreSecret(string $kubectl, string $work, string $name): bool
    {
        $path = "{$work}/sec-{$name}.json";
        $saved = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        // The nightly job stores `kubectl get -o json` as is; backup:run stores just the parts.
        $data = is_array($saved) ? ($saved['data'] ?? null) : null;
        if (! is_array($data) || $data === []) {
            $this->laraKubeError("This backup contains no keys for '{$name}'.");

            return false;
        }

        $target = collect($this->backupSecretTargets($kubectl))->firstWhere('name', $name);
        $namespace = (string) ($target['namespace'] ?? $saved['namespace'] ?? $saved['metadata']['namespace'] ?? '');

        if ($namespace === '') {
            $this->laraKubeError("'{$name}' belongs to no app installed on this cluster. Install the app first, then restore its keys.");

            return false;
        }

        $manifest = "{$work}/apply-sec-{$name}.json";
        file_put_contents($manifest, json_encode([
            'apiVersion' => 'v1',
            'kind' => 'Secret',
            'metadata' => ['name' => $name, 'namespace' => $namespace],
            'type' => (string) ($saved['type'] ?? 'Opaque'),
            'data' => $data,
        ], JSON_THROW_ON_ERROR));
        chmod($manifest, 0600);

        try {
            return $this->withSpin("Restoring app keys {$name}...", fn () => Process::timeout(120)->run(
                "{$kubectl} apply -f ".escapeshellarg($manifest),
            )->successful());
        } finally {
            @unlink($manifest);
        }
    }

    /**
     * A renter's database, loaded as the app's own login so everything restored stays theirs.
     * The load runs inside the Commons pod; the password goes in on stdin, never in a command line.
     */
    protected function restoreGuestDatabase(string $kubectl, string $work, string $name): bool
    {
        $dump = "{$work}/db-{$name}.sql.gz";
        $target = collect(app(GuestBackup::class)->plan($kubectl, (string) $this->guest)['databases'])->firstWhere('name', $name);

        if (! is_file($dump) || $target === null) {
            $this->laraKubeError("'{$name}' is not a database of an app installed in this space. Install the app first, then restore its database.");

            return false;
        }

        $driver = DatabaseDriver::from($target['engine']);
        $password = $this->readClusterSecretKey($kubectl, GuestSpace::namespace((string) $this->guest), $target['secret'], $target['key']);
        if ($password === null || $password === '') {
            $this->laraKubeError("Can't read the database login for '{$name}'.");

            return false;
        }

        $input = "{$work}/load-{$name}.sql";
        file_put_contents($input, $password."\n".$driver->tenantResetSql());
        chmod($input, 0600);
        Process::timeout(600)->run('gunzip -c '.escapeshellarg($dump).' >> '.escapeshellarg($input));

        $service = (string) $driver->commonsServiceName();
        $script = 'read -r DB_PASSWORD; export DB_PASSWORD; '
            .'DB_HOST=127.0.0.1 DB_PORT='.escapeshellarg($target['port']).' DB_USER='.escapeshellarg($target['user']).' DB_NAME='.escapeshellarg($target['database']).'; '
            .'export DB_HOST DB_PORT DB_USER DB_NAME; '.$driver->tenantRestoreCommand();

        try {
            return $this->withSpin("Restoring database {$name} as its own login...", fn () => Process::timeout(1800)->run(
                "{$kubectl} exec -i deploy/{$service} -n larakube-plex -c {$service} -- sh -c ".escapeshellarg($script).' < '.escapeshellarg($input),
            )->successful());
        } finally {
            @unlink($input);
        }
    }

    /** A renter's volume: the same throwaway-pod restore as the server-wide one, in their space. */
    protected function restoreGuestVolume(string $kubectl, string $work, string $name): bool
    {
        $archive = "{$work}/vol-{$name}.tar.gz";
        $target = collect(app(GuestBackup::class)->plan($kubectl, (string) $this->guest)['volumes'])->firstWhere('name', $name);

        if (! is_file($archive) || $target === null) {
            $this->laraKubeError("'{$name}' is not a volume of an app running in this space.");

            return false;
        }

        $namespace = GuestSpace::namespace((string) $this->guest);

        return $this->withSpin("Restoring volume {$name}...", fn () => $this->restorePvcArchive($kubectl, $namespace, $target['deployment'], $archive, [
            'kind' => $target['kind'],
            'mode' => 'live-mounts',
            'podName' => 'larakube-restore-'.substr(hash('sha256', $name), 0, 12),
            'replicas' => $this->currentReplicas($kubectl, $namespace, $target['deployment'], $target['kind']),
            'claim' => $target['claim'],
            'mountPath' => $target['mountPath'],
            'subPath' => $target['subPath'],
            'extractDir' => dirname($target['paths'][0]),
        ]));
    }

    /**
     * A renter's bucket, put back with the app's own storage key from a short-lived pod in
     * their space (the Commons object store isn't reachable from this machine). Objects added
     * since the backup are removed, so the bucket matches the backup.
     */
    protected function restoreGuestBucket(string $kubectl, string $work, string $name): bool
    {
        $archive = "{$work}/bkt-{$name}.tar.gz";
        $target = collect(app(GuestBackup::class)->plan($kubectl, (string) $this->guest)['buckets'])->firstWhere('name', $name);

        if (! is_file($archive) || $target === null) {
            $this->laraKubeError("'{$name}' is not a bucket of an app installed in this space.");

            return false;
        }

        $namespace = GuestSpace::namespace((string) $this->guest);
        $pod = 'larakube-restore-'.substr(hash('sha256', "bucket-{$name}"), 0, 12);
        $key = fn (string $k): array => ['name' => $k, 'valueFrom' => ['secretKeyRef' => ['name' => $target['secret'], 'key' => $k]]];
        $manifest = [
            'apiVersion' => 'v1',
            'kind' => 'Pod',
            'metadata' => ['name' => $pod, 'namespace' => $namespace, 'labels' => ['app.kubernetes.io/managed-by' => 'larakube']],
            'spec' => [
                'restartPolicy' => 'Never',
                'priorityClassName' => GuestBackup::PRIORITY_CLASS,
                'automountServiceAccountToken' => false,
                'terminationGracePeriodSeconds' => 0,
                'activeDeadlineSeconds' => 3600,
                'containers' => [[
                    'name' => 'tools',
                    'image' => BackupTools::IMAGE,
                    'command' => ['sleep', '3600'],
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

        return $this->withSpin("Restoring bucket {$name}...", function () use ($kubectl, $namespace, $pod, $manifest, $archive, $target, $name): bool {
            Process::timeout(120)->run("{$kubectl} delete pod {$pod} -n {$namespace} --ignore-not-found --wait=true");

            try {
                if (! app(GuestBackup::class)->apply($kubectl, $manifest)
                    || ! Process::timeout(240)->run("{$kubectl} wait --for=condition=Ready pod/{$pod} -n {$namespace} --timeout=180s")->successful()) {
                    return false;
                }

                $sync = 'set -e; mkdir -p /restore && tar xzf - -C /restore && aws --endpoint-url '.escapeshellarg($target['endpoint'])
                    .' --no-progress s3 sync /restore '.escapeshellarg("s3://{$name}").' --delete --only-show-errors';

                return Process::timeout(1800)->run(
                    "{$kubectl} exec -i pod/{$pod} -n {$namespace} -- sh -c ".escapeshellarg($sync).' < '.escapeshellarg($archive),
                )->successful();
            } finally {
                Process::timeout(60)->run("{$kubectl} delete pod {$pod} -n {$namespace} --ignore-not-found --wait=false");
            }
        });
    }

    /** Replica count to restore afterwards; preserves paused state (0), defaults to 1 if unreadable. */
    protected function currentReplicas(string $kubectl, string $ns, string $deploy, string $kind = 'deploy'): int
    {
        $raw = trim(Process::timeout(60)->run(
            "{$kubectl} get {$kind} {$deploy} -n {$ns} -o jsonpath=".escapeshellarg('{.spec.replicas}'),
        )->output());

        if ($raw !== '') {
            return max(0, (int) $raw);
        }

        $paused = trim(Process::timeout(60)->run(
            "{$kubectl} get {$kind} {$deploy} -n {$ns} -o jsonpath=".escapeshellarg('{.metadata.annotations.larakube\.app/paused-replicas}'),
        )->output());

        return $paused !== '' ? 0 : 1;
    }

    /**
     * Remove the unpacked archive.
     *
     * These are ~110MB each and nothing used to delete them, so a few restore
     * drills quietly cost a gigabyte of temp space. Kept on failure, and under
     * --keep, because that is when the files are still worth something.
     */
    protected function cleanUp(string $work, bool $keep = false): void
    {
        if ($keep || $this->option('keep')) {
            $this->line("  <fg=gray>Unpacked archive kept at</> <fg=blue>{$work}</>");
            $this->newLine();

            return;
        }

        Process::timeout(60)->run('rm -rf '.escapeshellarg($work));
    }

    /**
     * Destination for this restore.
     *
     * Flags win over the cluster, because the disaster this command exists for
     * is the cluster being gone — reading the destination *from* the thing you
     * are restoring only works for the mild failures.
     *
     * @return array{endpoint: string, bucket: string, access_key: string, secret_key: string, passphrase: string, region: string}|null
     */
    protected function resolveRestoreConfig(string $kubectl): ?array
    {
        $recoveryFile = (string) ($this->option('recovery-file') ?? '');
        $card = $recoveryFile !== '' ? $this->readRecoveryCard($recoveryFile) : null;

        $endpoint = (string) ($this->option('endpoint') ?: ($card['endpoint'] ?? ''));
        $bucket = (string) ($this->option('bucket') ?: ($card['bucket'] ?? ''));
        $regionFlag = (string) ($this->option('region') ?? '');

        if ($endpoint !== '' && $bucket !== '') {
            $accessKey = (string) ($this->option('access-key') ?: getenv('LARAKUBE_BACKUP_ACCESS_KEY') ?: ($card['access_key'] ?? ''));
            $secretKey = (string) (getenv('LARAKUBE_BACKUP_SECRET_KEY') ?: ($card['secret_key'] ?? '') ?: ($this->cannotPrompt() ? '' : password(label: 'Secret access key')));
            $passphrase = (string) (getenv('LARAKUBE_BACKUP_PASSPHRASE') ?: ($card['passphrase'] ?? '') ?: ($this->cannotPrompt() ? '' : password(label: 'Decryption passphrase')));
            $region = (string) ($regionFlag ?: getenv('LARAKUBE_BACKUP_REGION') ?: ($card['region'] ?? '') ?: $this->defaultBackupRegion($endpoint));

            return [
                'endpoint' => $endpoint,
                'bucket' => $bucket,
                'access_key' => $accessKey,
                'secret_key' => $secretKey,
                'passphrase' => $passphrase,
                'region' => $region,
            ];
        }

        $config = $this->readBackupConfig($kubectl, $this->backupNamespace());

        if ($config !== null && $regionFlag !== '') {
            $config['region'] = $regionFlag;
        }

        return $config;
    }
}
