<?php

namespace App\Commands\Backup;

use App\Exceptions\MissingFlagException;
use App\Services\GuestBackup;
use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Support\AgeKeys;
use App\Traits\DeploysClusterTool;
use App\Traits\EmitsJsonOutput;
use App\Traits\InteractsWithBackup;
use App\Traits\InteractsWithClusterContext;
use App\Traits\LaraKubeOutput;
use App\Traits\ReadsCommandOptions;
use App\Traits\RequiresFlagsWhenNonInteractive;
use App\Traits\ResolvesToolEnvironment;
use Illuminate\Support\Str;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

use LaravelZero\Framework\Commands\Command;

/**
 * Configure where backups are shipped.
 *
 * Deliberately requires an OFF-CLUSTER destination. The cluster's own SeaweedFS
 * is on the same block device as every volume it would protect, so backing up
 * to it survives a bad migration and nothing else.
 */
class BackupInitCommand extends Command
{
    use DeploysClusterTool, EmitsJsonOutput, InteractsWithBackup, InteractsWithClusterContext, LaraKubeOutput, ReadsCommandOptions, RequiresFlagsWhenNonInteractive, ResolvesToolEnvironment;

    protected $signature = 'backup:init
        {environment=local : Environment whose cluster to configure}
        {--endpoint=   : S3-compatible endpoint (e.g. https://s3.us-west-004.backblazeb2.com)}
        {--bucket=     : Destination bucket}
        {--access-key= : Access key ID}
        {--region=     : Region (defaults to us-east-1 for AWS S3, auto otherwise)}
        {--recovery-file= : Path to recovery card file to read secret credentials from}
        {--cloudflare-token= : Cloudflare API token, to create the R2 bucket for you}
        {--create-bucket : Create the bucket before configuring (Cloudflare R2 only)}
        {--guest=      : Guest token of a rented space: configure the backup of that space only, into its own storage}
        {--recipient=  : With --guest: the age public key (age1…) to encrypt to. Made for you, and shown once, when omitted.}
        {--context=    : Target a specific kube-context}
        {--json        : Emit one machine-readable JSON result on stdout, and never print the passphrase}';

    protected $description = 'Configure the off-site destination backups are shipped to';

    public function handle(): int
    {
        $json = (bool) $this->flag('json');

        if ($json) {
            $this->enableJsonMode();
        }

        $this->renderHeader();

        $env = (string) $this->argument('environment');
        // Resolve the environment to its cluster. Without this, `backup:init
        // production` silently configured whatever kubectl happened to point
        // at — and a backup of the wrong cluster reports success.
        $context = $this->resolveToolContext($env, (string) $this->option('context') ?: null);
        $kubectl = Kubectl::forContext($context)->prefix();
        $ns = $this->backupNamespace();

        $recoveryFile = (string) ($this->option('recovery-file') ?? '');
        $card = $recoveryFile !== '' ? $this->readRecoveryCard($recoveryFile) : null;

        $endpoint = (string) ($this->option('endpoint') ?: ($card['endpoint'] ?? '') ?: ($this->cannotPrompt() ? '' : text(
            label: 'S3-compatible endpoint for backups',
            placeholder: 'https://<account-id>.r2.cloudflarestorage.com',
            hint: 'Cloudflare R2 (10GB free, no egress fees), Backblaze B2, or DO Spaces. Must NOT be this cluster.',
        )));

        if ($endpoint === '') {
            $this->laraKubeError('An endpoint is required. Run with --endpoint= or interactively.');

            return 1;
        }

        if ($this->backupDestinationIsOnCluster($endpoint)) {
            $this->laraKubeError('That endpoint is inside this cluster.');
            $this->newLine();
            $this->line('  <fg=gray>The cluster\'s own storage sits on the same disk as every volume it would');
            $this->line('  be protecting — a disk or droplet loss destroys the data and the backups');
            $this->line('  together. Backups have to leave the machine to be backups.</>');
            $this->newLine();

            return 1;
        }

        $bucket = (string) ($this->option('bucket') ?: ($card['bucket'] ?? '') ?: ($this->cannotPrompt() ? '' : text(
            label: 'Destination bucket', placeholder: 'luchtech-backups',
        )));
        $accessKey = (string) ($this->option('access-key') ?: getenv('LARAKUBE_BACKUP_ACCESS_KEY') ?: ($card['access_key'] ?? '') ?: ($this->cannotPrompt() ? '' : text(label: 'Access key ID')));
        $secretKey = (string) (getenv('LARAKUBE_BACKUP_SECRET_KEY') ?: ($card['secret_key'] ?? '') ?: ($this->cannotPrompt() ? '' : password(label: 'Secret access key')));
        $region = (string) ($this->option('region') ?: ($card['region'] ?? '') ?: $this->defaultBackupRegion($endpoint));

        if ($bucket === '' || $accessKey === '' || $secretKey === '') {
            $this->laraKubeError('Bucket and credentials are all required (pass LARAKUBE_BACKUP_SECRET_KEY or --recovery-file= non-interactively).');

            return 1;
        }

        // Optional: create the bucket first. Only R2 — the account ID is already
        // in the endpoint, so this asks for nothing the user has not supplied.
        if ($this->option('create-bucket') || $this->option('cloudflare-token')) {
            if (! $this->provisionR2Bucket($endpoint, $bucket)) {
                return 1;
            }
        }

        if ((string) $this->option('guest') !== '') {
            return $this->configureGuest($kubectl, $env, (string) $this->option('guest'), [
                'endpoint' => $endpoint,
                'bucket' => $bucket,
                'access_key' => $accessKey,
                'secret_key' => $secretKey,
                'region' => $region,
            ], $json);
        }

        // Reuse an existing passphrase: regenerating it would orphan every
        // backup already in the bucket, since none of them could be decrypted.
        $existing = $this->readBackupConfig($kubectl, $ns);
        $passphrase = $existing['passphrase'] ?? Str::random(40);
        $isNew = ($existing['passphrase'] ?? '') === '';

        $ok = $this->withSpin('Storing backup destination...', fn () => Kubectl::fromPrefix($kubectl)->putSecret($ns, 'larakube-backup-config', [
            'endpoint' => $endpoint,
            'bucket' => $bucket,
            'access-key' => $accessKey,
            'secret-key' => $secretKey,
            'region' => $region,
            'passphrase' => $passphrase,
        ])->ok);

        if (! $ok) {
            $this->laraKubeError('Failed to write the backup config Secret.');

            return 1;
        }

        $this->laraKubeNewLine();
        $this->laraKubeInfo('✅ Backup destination configured.');
        $this->newLine();
        $this->line("  <fg=gray>Endpoint:</>  <fg=blue>{$endpoint}</>");
        $this->line("  <fg=gray>Bucket:</>    <fg=blue>{$bucket}</>");
        $this->newLine();

        // Everything needed to restore from a bare machine, written OFF the
        // cluster. The k8s Secret above is useless in the disaster this exists
        // for — it dies with the cluster, and so does OpenBao, which is itself
        // inside the encrypted archive. This file is the way out of that loop.
        $card = $this->writeRecoveryCard([
            'endpoint' => $endpoint,
            'bucket' => $bucket,
            'access_key' => $accessKey,
            'secret_key' => $secretKey,
            'passphrase' => $passphrase,
            'region' => $region,
        ]);

        if ($card !== null) {
            $this->line("  <fg=gray>Recovery card:</> <fg=blue>{$card}</>");
            $this->newLine();
        }

        if ($isNew && ! $json) {
            // The passphrase lives in a Secret on the very cluster these
            // backups exist to survive. If the cluster is gone, so is the only
            // copy — and the backups become undecryptable noise. This is the
            // one thing the operator must physically carry off the machine.
            $this->laraKubeWarn('WRITE THIS DOWN SOMEWHERE OFF THIS SERVER — it is the only key to your backups.');
            $this->newLine();
            $this->line("      <fg=yellow;options=bold>{$passphrase}</>");
            $this->newLine();
            $this->line('  <fg=gray>It is stored in a Secret on this cluster, which is exactly what a');
            $this->line('  total-loss restore will not have. A password manager on another machine,');
            $this->line('  or paper, is the point.</>');
            $this->newLine();
        }

        $this->line("  <fg=gray>Next:</> <fg=blue>larakube backup:run {$env}</>");
        $this->newLine();

        if ($json) {
            // Never the passphrase: it is only in the recovery card, so it cannot end up in a log.
            $this->jsonOutput([
                'success' => true,
                'destination' => ['endpoint' => $endpoint, 'bucket' => $bucket],
                'recoveryCard' => ['path' => $card],
                'newPassphrase' => $isNew,
            ]);
        }

        return 0;
    }

    /**
     * A renter's own destination, in their space. Encrypted to a public key: the server holds
     * only the recipient, so it can lock the renter's backups but never unlock them. The key
     * already configured is kept, so re-running never strands earlier backups.
     *
     * @param  array{endpoint: string, bucket: string, access_key: string, secret_key: string, region: string}  $destination
     */
    protected function configureGuest(string $kubectl, string $env, string $rawToken, array $destination, bool $json): int
    {
        $token = GuestSpace::validateToken($rawToken);
        $namespace = GuestSpace::namespace($token);

        if (! Kubectl::fromPrefix($kubectl)->raw(['get', 'namespace', $namespace])->ok) {
            $this->laraKubeError("There is no renter space {$namespace} on this cluster.");

            return 1;
        }

        $backup = app(GuestBackup::class);
        $existing = $backup->readConfig($kubectl, $token);
        $recipient = trim((string) ($this->option('recipient') ?? '')) ?: ($existing['recipient'] ?? '');
        $identity = null;

        if ($recipient === '') {
            // A secret key printed by a run nobody watches ends up in a log. LaraKube Cloud makes
            // the pair itself and passes only the public key.
            if ($json || $this->cannotPrompt()) {
                throw new MissingFlagException('recipient', 'the age public key renter backups are encrypted to', "larakube backup:init {$env} --guest={$token} --recipient=age1…");
            }

            ['identity' => $identity, 'recipient' => $recipient] = AgeKeys::generate();
        }

        if (! AgeKeys::isRecipient($recipient)) {
            $this->laraKubeError("'{$recipient}' is not an age public key (age1…).");

            return 1;
        }

        $ok = $this->withSpin('Storing the backup destination in the renter\'s space...', fn () => $backup->writeConfig($kubectl, $token, $destination + ['recipient' => $recipient]));

        if (! $ok) {
            $this->laraKubeError('Failed to write the backup config Secret.');

            return 1;
        }

        if ($json) {
            $this->jsonOutput([
                'success' => true,
                'guest' => $token,
                'destination' => ['endpoint' => $destination['endpoint'], 'bucket' => $destination['bucket']],
                'recipient' => $recipient,
            ]);

            return 0;
        }

        $this->laraKubeNewLine();
        $this->laraKubeInfo("✅ Backup destination configured for {$namespace}.");
        $this->newLine();
        $this->line("  <fg=gray>Endpoint:</>    <fg=blue>{$destination['endpoint']}</>");
        $this->line("  <fg=gray>Bucket:</>      <fg=blue>{$destination['bucket']}</>");
        $this->line("  <fg=gray>Public key:</>  <fg=blue>{$recipient}</>");
        $this->newLine();

        if ($identity !== null) {
            $this->laraKubeWarn('SAVE THIS SECRET KEY OFF THIS SERVER. It is the only key that unlocks these backups, and it is not stored anywhere.');
            $this->newLine();
            $this->line("      <fg=yellow;options=bold>{$identity}</>");
            $this->newLine();
            $this->line('  <fg=gray>Give it to the renter. The server keeps only the public key, so it can');
            $this->line('  lock their backups but never unlock them. Restoring needs this key.</>');
            $this->newLine();
        }

        $this->line("  <fg=gray>Next:</> <fg=blue>larakube backup:schedule {$env} --guest={$token}</>");
        $this->newLine();

        return 0;
    }

    /**
     * Create the destination bucket via the Cloudflare API.
     *
     * Mirrors tool:init --tool=external-dns's token handling: prompted for with the exact scope
     * required, and never persisted — it is used for this one call and
     * discarded. The backup itself authenticates with the S3 access keys, which
     * are a different, narrower credential.
     */
    protected function provisionR2Bucket(string $endpoint, string $bucket): bool
    {
        $accountId = $this->r2AccountId($endpoint);

        if ($accountId === null) {
            $this->laraKubeError('Bucket creation is only supported for Cloudflare R2.');
            $this->line('  <fg=gray>The endpoint must look like https://<account-id>.r2.cloudflarestorage.com.');
            $this->line('  For other providers, create the bucket yourself and drop the flag.</>');

            return false;
        }

        $token = (string) ($this->option('cloudflare-token') ?: getenv('LARAKUBE_CLOUDFLARE_TOKEN') ?: '');

        if ($token === '') {
            if ($this->cannotPrompt()) {
                throw new MissingFlagException(
                    'cloudflare-token',
                    'a Cloudflare API token that can create R2 buckets',
                    'larakube backup:init production --create-bucket --cloudflare-token=…',
                );
            }

            $this->newLine();
            $this->info('Create a Cloudflare API token that can make R2 buckets:');
            $this->line('  1. <fg=blue>https://dash.cloudflare.com/profile/api-tokens</>');
            $this->line('  2. Create Token → Create Custom Token');
            $this->line('  3. Permissions: <fg=yellow>Account</> · <fg=yellow>Workers R2 Storage</> · <fg=yellow>Edit</>');
            $this->line('     <fg=gray>This is only used to create the bucket and is never stored. The');
            $this->line('     backups themselves authenticate with the S3 keys below, which are a');
            $this->line('     narrower credential.</>');
            $this->newLine();

            $token = (string) text(label: 'Cloudflare API token', required: true);
        }

        $result = ['ok' => false, 'message' => ''];
        $this->withSpin("Creating R2 bucket '{$bucket}'...", function () use ($accountId, $bucket, $token, &$result): void {
            $result = $this->createR2Bucket($accountId, $bucket, $token);
        });

        if (! $result['ok']) {
            $this->laraKubeError($result['message']);

            return false;
        }

        $this->line("  <fg=gray>{$result['message']}</>");

        return true;
    }

    /**
     * Append the five values a bare-machine restore needs to a 0600 file in the
     * user's home directory. Returns the path, or null if it could not be
     * written — never fatal, since the destination itself is already stored.
     *
     * APPEND, never overwrite. A rebuilt cluster has no config to read, so
     * `backup:init` mints a fresh passphrase — and overwriting here would
     * destroy the only local copy of the old one, making every archive already
     * in the bucket permanently unreadable. That failure would only surface
     * during a recovery, which is the worst possible time to discover it.
     *
     * @param  array<string, string>  $config
     */
    protected function writeRecoveryCard(array $config): ?string
    {
        $dir = home_path('.larakube');

        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            return null;
        }

        $path = $dir.'/backup-recovery.txt';

        // Already recorded verbatim? Nothing to add.
        if (is_file($path) && str_contains((string) @file_get_contents($path), $config['passphrase'])) {
            return $path;
        }

        $existing = is_file($path) ? (string) @file_get_contents($path) : '';
        $header = $existing === ''
            ? "LaraKube CLI — backup recovery cards\n"
            ."Every entry ever issued is kept. Archives encrypted with an older\n"
            ."passphrase can ONLY be read with that entry, so nothing is removed.\n"
            : '';

        $body = $header.<<<TXT

        ────────────────────────────────────────────────────────────
        Issued {$this->now()}

        Everything below is what `backup:restore` needs when there is no cluster
        left to read the destination from. Keep a copy somewhere that is not this
        machine and not that server — a password manager on another device, or
        printed. Without the passphrase the archives are unreadable noise.

          endpoint    {$config['endpoint']}
          bucket      {$config['bucket']}
          region      {$config['region']}
          access key  {$config['access_key']}
          secret key  {$config['secret_key']}
          passphrase  {$config['passphrase']}

        To restore from a machine with nothing else:

          larakube backup:restore \\
            --recovery-file=~/.larakube/backup-recovery.txt

        TXT;

        if (@file_put_contents($path, $body, FILE_APPEND) === false) {
            return null;
        }

        @chmod($path, 0600);

        return $path;
    }

    protected function now(): string
    {
        return date('Y-m-d H:i');
    }
}
