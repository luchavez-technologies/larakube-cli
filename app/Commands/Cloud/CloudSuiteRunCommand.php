<?php

namespace App\Commands\Cloud;

use App\Facades\State;
use App\Services\GuestBackup;
use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Support\AgeKeys;
use App\Support\Console\MaskedLogOutput;
use App\Traits\DeploysClusterTool;
use App\Traits\EmitsJsonOutput;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\InteractsWithBackup;
use App\Traits\LaraKubeOutput;
use App\Traits\ReadsClusterSecrets;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use stdClass;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Executes one allow-listed suite action for LaraKube Cloud using a short-lived
 * OIDC installer kubeconfig and an ephemeral JSON payload file for parameters
 * and short-lived secrets. Keeps ADR 0038's read-only Cloud token untouched.
 */
class CloudSuiteRunCommand extends Command
{
    use DeploysClusterTool, EmitsJsonOutput, InstallsForLaraKubeCloud, InteractsWithBackup, LaraKubeOutput, ReadsClusterSecrets;

    /** @var array<string, list<string>> */
    public const ACTIONS = [
        'backups' => ['status', 'init', 'schedule', 'unschedule', 'run', 'check', 'restore', 'restore-app', 'prune-preview', 'prune'],
        'mail' => ['status', 'create-account', 'reset-password', 'delete-account', 'sync-sso', 'add-domain', 'remove-domain', 'configure-relay', 'send-test', 'check-dns', 'restart'],
        'sso' => ['status', 'wire', 'unwire', 'grant', 'revoke', 'create-user', 'reset-password', 'create-org', 'org-grant', 'delete-org', 'prune'],
        'openbao' => ['status', 'seal', 'unseal', 'rotate', 'wire', 'unwire', 'grant', 'revoke'],
    ];

    /** The backups actions LaraKube Cloud may run for one rented space. */
    private const array GUEST_BACKUP_ACTIONS = ['status', 'init', 'schedule', 'unschedule', 'run', 'restore', 'restore-app'];

    protected $signature = 'cloud:suite:run
        {suite : Suite name (backups|mail|sso|openbao)}
        {--action= : Allow-listed action for the suite}
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--payload-file= : Optional JSON file with action parameters and ephemeral secrets}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Execute an allow-listed suite operation for LaraKube Cloud';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $suite = strtolower(trim((string) $this->argument('suite')));
        $action = strtolower(trim((string) $this->option('action')));
        $result = ['success' => false, 'suite' => $suite, 'action' => $action, 'error' => null];

        try {
            $allowed = self::ACTIONS[$suite] ?? null;
            if ($allowed === null || ! in_array($action, $allowed, true)) {
                throw new InvalidArgumentException("LaraKube Cloud cannot run {$suite}:{$action}.");
            }

            $context = $this->useKubeconfig((string) $this->option('kubeconfig'));
            $payload = $this->readPayloadFile((string) $this->option('payload-file'));

            $outcome = match ($suite) {
                'backups' => $this->runBackupsAction($action, $context, $payload),
                'mail' => $this->runMailAction($action, $context, $payload),
                'sso' => $this->runSsoAction($action, $context, $payload),
                'openbao' => $this->runOpenBaoAction($action, $context, $payload),
                default => throw new InvalidArgumentException("LaraKube Cloud cannot run {$suite}:{$action}."),
            };

            $result = [...$result, ...$outcome];
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        $result['success']
            ? $this->laraKubeInfo("✅ Completed {$suite}:{$action}.")
            : $this->laraKubeError((string) $result['error']);

        if ($json) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }

    /**
     * @return array<string, mixed>
     */
    private function readPayloadFile(string $path): array
    {
        $path = trim($path);
        if ($path === '') {
            return [];
        }

        if (! is_file($path)) {
            throw new InvalidArgumentException('The suite payload file could not be read.');
        }

        $raw = trim((string) file_get_contents($path));
        if ($raw === '') {
            return [];
        }

        $parsed = json_decode($raw);
        if (! $parsed instanceof stdClass) {
            throw new InvalidArgumentException('The suite payload file must contain a JSON object.');
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function runBackupsAction(string $action, string $context, array $payload): array
    {
        // A rented space's own backup: same actions, scoped to that space with --guest. A restore
        // comes with the renter's secret key for this one run. Pruning runs inside their scheduled
        // job, so it isn't offered for a space.
        $guest = trim((string) ($payload['guest'] ?? ''));
        $scope = [];
        if ($guest !== '') {
            $guest = GuestSpace::validateToken($guest);
            if (! in_array($action, self::GUEST_BACKUP_ACTIONS, true)) {
                throw new InvalidArgumentException("LaraKube Cloud cannot run backups:{$action} for a rented space.");
            }
            $scope = ['--guest' => $guest];
        }

        if ($action === 'status') {
            return ['success' => true, 'snapshot' => $this->backupsSnapshot($context, $scope)];
        }

        if ($action === 'prune-preview') {
            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--json' => true,
                '--no-interaction' => true,
                ...$this->pruneRetentionArgs($payload),
            ];
            $preview = $this->callJsonSubcommand('backup:prune', $args);
            if ($preview === null || ($preview['success'] ?? false) !== true) {
                return ['success' => false, 'error' => is_string($preview['error'] ?? null) ? $preview['error'] : 'Could not compute backup retention preview.'];
            }

            return [
                'success' => true,
                'preview' => $preview,
                'snapshot' => $this->backupsSnapshot($context),
            ];
        }

        $output = new MaskedLogOutput($this->output);
        $error = null;
        $ok = false;
        $credentials = null;

        if ($action === 'init') {
            $endpoint = $this->requireEndpoint($payload['endpoint'] ?? null);
            $bucket = $this->requireNonEmptyString($payload['bucket'] ?? null, 'A destination bucket is required.');
            $accessKey = $this->requireNonEmptyString($payload['access_key'] ?? null, 'An S3 access key is required.');
            $secretKey = $this->requireNonEmptyString($payload['secret_key'] ?? null, 'An S3 secret key is required.');
            $region = trim((string) ($payload['region'] ?? ''));
            $createBucket = (bool) ($payload['create_bucket'] ?? false);
            $cloudflareToken = trim((string) ($payload['cloudflare_token'] ?? ''));

            if ($createBucket && $cloudflareToken === '') {
                throw new InvalidArgumentException('A Cloudflare API token is required when creating an R2 bucket.');
            }

            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--endpoint' => $endpoint,
                '--bucket' => $bucket,
                '--access-key' => $accessKey,
                '--json' => true,
                '--no-interaction' => true,
                ...$scope,
            ];
            if ($guest !== '') {
                // Cloud makes the renter's key pair and passes only the public key; the secret
                // key never reaches the runner.
                $recipient = $this->requireNonEmptyString($payload['recipient'] ?? null, 'The renter\'s age public key is required.');
                if (! AgeKeys::isRecipient($recipient)) {
                    throw new InvalidArgumentException('The renter\'s public key is not an age public key.');
                }
                $args['--recipient'] = $recipient;
            }
            if ($region !== '') {
                $args['--region'] = $region;
            }
            if ($createBucket) {
                $args['--create-bucket'] = true;
            }

            $exit = $this->withScopedEnv([
                'LARAKUBE_BACKUP_ACCESS_KEY' => $accessKey,
                'LARAKUBE_BACKUP_SECRET_KEY' => $secretKey,
                'LARAKUBE_CLOUDFLARE_TOKEN' => $cloudflareToken !== '' ? $cloudflareToken : null,
            ], fn (): int => $this->runSubcommand('backup:init', $args, $output));

            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Backup destination setup failed.');

            if ($ok && $guest !== '') {
                $config = app(GuestBackup::class)->readConfig(Kubectl::forContext($context)->prefix(), $guest);
                $credentials = array_filter([
                    'endpoint' => $config['endpoint'] ?? $endpoint,
                    'bucket' => $config['bucket'] ?? $bucket,
                    'region' => $config['region'] ?? ($region !== '' ? $region : null),
                    'recipient' => $config['recipient'] ?? null,
                ], fn (?string $value): bool => $value !== null && $value !== '');
            } elseif ($ok) {
                $kubectl = Kubectl::forContext($context)->prefix();
                $config = $this->readBackupConfig($kubectl, $this->backupNamespace());
                $cardPath = home_path('.larakube/backup-recovery.txt');
                $cardText = is_file($cardPath) ? trim((string) file_get_contents($cardPath)) : '';

                $credentials = array_filter([
                    'recovery_passphrase' => $config['passphrase'] ?? null,
                    'endpoint' => $config['endpoint'] ?? $endpoint,
                    'bucket' => $config['bucket'] ?? $bucket,
                    'region' => $config['region'] ?? ($region !== '' ? $region : null),
                    'recovery_card' => $cardText !== '' ? $cardText : null,
                ], fn (?string $value): bool => $value !== null && $value !== '');
            }
        } elseif ($action === 'schedule') {
            $cron = $this->requireCron($payload['cron'] ?? null);
            $timezone = $this->requireTimezone($payload['timezone'] ?? null);
            $pruneDays = max(0, min(365, (int) ($payload['prune_after_days'] ?? 7)));

            $exit = $this->runSubcommand('backup:schedule', [
                'environment' => 'production',
                '--context' => $context,
                '--cron' => $cron,
                '--timezone' => $timezone,
                '--prune-after-days' => (string) $pruneDays,
                '--no-interaction' => true,
                ...$scope,
            ], $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to save backup schedule.');
        } elseif ($action === 'unschedule') {
            $exit = $this->runSubcommand('backup:unschedule', [
                'environment' => 'production',
                '--context' => $context,
                '--force' => true,
                '--no-interaction' => true,
                ...$scope,
            ], $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to remove backup schedule.');
        } elseif ($action === 'run') {
            $exit = $this->runSubcommand('backup:run', [
                'environment' => 'production',
                '--context' => $context,
                '--json' => true,
                '--no-interaction' => true,
                ...$scope,
            ], $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Backup run failed.');
        } elseif ($action === 'check') {
            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--deep' => true,
                '--dry-run' => true,
                '--no-interaction' => true,
            ];
            $backupId = trim((string) ($payload['backup_id'] ?? ''));
            if ($backupId !== '') {
                $args['--backup'] = $this->requireBackupId($backupId);
            }
            $exit = $this->runSubcommand('backup:restore', $args, $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Backup verification failed.');
        } elseif ($action === 'restore' && $guest !== '') {
            if (($payload['confirm'] ?? false) !== true) {
                throw new InvalidArgumentException('Restoring a backup requires explicit confirmation.');
            }
            [$ok, $error] = $this->restoreGuestBackup($context, $guest, $payload, $output);
        } elseif ($action === 'restore-app') {
            if (($payload['confirm'] ?? false) !== true) {
                throw new InvalidArgumentException('Restoring a backup requires explicit confirmation.');
            }
            [$ok, $error] = $this->restoreAppFromBackup($context, $guest, $payload, $output);
        } elseif ($action === 'restore') {
            if (($payload['confirm'] ?? false) !== true) {
                throw new InvalidArgumentException('Restoring a backup requires explicit confirmation.');
            }
            $backupId = $this->requireBackupId($payload['backup_id'] ?? null);
            $database = trim((string) ($payload['database'] ?? ''));
            $volume = trim((string) ($payload['volume'] ?? ''));
            $secret = trim((string) ($payload['secret'] ?? ''));

            if ($database === '' && $volume === '' && $secret === '') {
                throw new InvalidArgumentException('Choose at least one database, volume or app keys target to restore.');
            }

            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--backup' => $backupId,
                '--force' => true,
                '--no-interaction' => true,
            ];
            if ($database !== '') {
                $args['--database'] = $this->requireTargetName($database, 'database');
            }
            if ($volume !== '') {
                $args['--volume'] = $this->requireTargetName($volume, 'volume');
            }
            if ($secret !== '') {
                $args['--secret'] = $this->requireTargetName($secret, 'app keys');
            }

            $exit = $this->runSubcommand('backup:restore', $args, $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Backup restore failed.');
        } elseif ($action === 'prune') {
            $exit = $this->runSubcommand('backup:prune', [
                'environment' => 'production',
                '--context' => $context,
                '--apply' => true,
                '--force' => true,
                '--no-interaction' => true,
                ...$this->pruneRetentionArgs($payload),
            ], $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Backup prune failed.');
        }

        $result = ['success' => $ok, 'error' => $error];
        if ($credentials !== null && $credentials !== []) {
            $result['credentials'] = $credentials;
        }
        if ($ok) {
            $result['snapshot'] = $this->backupsSnapshot($context, $scope);
        }

        return $result;
    }

    /**
     * Puts parts of a rented space back from one of its own backups. The renter's secret key arrives
     * in the payload, is written to a file only this run can read, and is deleted when the run ends.
     * It stops at the first part that fails.
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: bool, 1: string|null}
     */
    private function restoreGuestBackup(string $context, string $guest, array $payload, MaskedLogOutput $output): array
    {
        $backupId = $this->requireBackupId($payload['backup_id'] ?? null);
        $identity = trim((string) ($payload['identity'] ?? ''));
        if (preg_match('/^AGE-SECRET-KEY-1[A-Z0-9]{20,100}$/', $identity) !== 1) {
            throw new InvalidArgumentException('The backup secret key is required, and this is not one.');
        }
        $output->redact($identity);

        $flags = ['database' => '--database', 'volume' => '--volume', 'storage' => '--storage', 'keys' => '--secret'];
        $targets = [];
        foreach ((array) ($payload['targets'] ?? []) as $target) {
            $kind = is_array($target) ? (string) ($target['kind'] ?? '') : '';
            if (! isset($flags[$kind])) {
                throw new InvalidArgumentException('A restore target must be a database, volume, storage or keys.');
            }
            $targets[] = [$flags[$kind], $this->requireTargetName((string) ($target['name'] ?? ''), $kind)];
        }
        if ($targets === [] || count($targets) > 50) {
            throw new InvalidArgumentException('Choose what to restore.');
        }

        $file = (string) tempnam(sys_get_temp_dir(), 'restore-key-');
        chmod($file, 0600);
        file_put_contents($file, $identity."\n");

        try {
            foreach ($targets as [$flag, $name]) {
                $exit = $this->runSubcommand('backup:restore', [
                    'environment' => 'production',
                    '--context' => $context,
                    '--guest' => $guest,
                    '--identity' => $file,
                    '--backup' => $backupId,
                    $flag => $name,
                    '--force' => true,
                    '--no-interaction' => true,
                ], $output);
                if ($exit !== 0) {
                    return [false, $this->lastLines($output->fetch(), "Restoring {$name} failed. Parts before it were restored.")];
                }
            }
        } finally {
            @unlink($file);
        }

        return [true, null];
    }

    /**
     * Fills an installed app from a backup of that app, taken on this server or another one.
     * For a rented space the secret key is handled as in restoreGuestBackup().
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: bool, 1: string|null}
     */
    private function restoreAppFromBackup(string $context, string $guest, array $payload, MaskedLogOutput $output): array
    {
        $args = [
            'environment' => 'production',
            '--context' => $context,
            '--backup' => $this->requireBackupId($payload['backup_id'] ?? null),
            '--app' => $this->requireTargetName(trim((string) ($payload['app'] ?? '')), 'app'),
            '--from' => $this->requireTargetName(trim((string) ($payload['from'] ?? '')), 'install'),
            '--into' => $this->requireTargetName(trim((string) ($payload['into'] ?? '')), 'install'),
            '--force' => true,
            '--no-interaction' => true,
        ];

        $file = null;
        if ($guest !== '') {
            $identity = trim((string) ($payload['identity'] ?? ''));
            if (preg_match('/^AGE-SECRET-KEY-1[A-Z0-9]{20,100}$/', $identity) !== 1) {
                throw new InvalidArgumentException('The backup secret key is required, and this is not one.');
            }
            $output->redact($identity);

            $file = (string) tempnam(sys_get_temp_dir(), 'restore-key-');
            chmod($file, 0600);
            file_put_contents($file, $identity."\n");
            $args += ['--guest' => $guest, '--identity' => $file];
        }

        try {
            $exit = $this->runSubcommand('backup:restore-app', $args, $output);
        } finally {
            if ($file !== null) {
                @unlink($file);
            }
        }

        return $exit === 0 ? [true, null] : [false, $this->lastLines($output->fetch(), 'Restoring the app from the backup failed.')];
    }

    /**
     * Reads `backup:status --json` and strips host-local paths.
     *
     * @param  array<string, string>  $scope
     * @return array<string, mixed>
     */
    private function backupsSnapshot(string $context, array $scope = []): array
    {
        $status = $this->callJsonSubcommand('backup:status', [
            'environment' => 'production',
            '--context' => $context,
            '--json' => true,
            '--no-interaction' => true,
            ...$scope,
        ]) ?? ['success' => true, 'configured' => false];

        unset($status['success'], $status['recoveryCard']);

        return $status;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function runMailAction(string $action, string $context, array $payload): array
    {
        if ($action === 'status') {
            return ['success' => true, 'snapshot' => $this->mailSnapshot($context)];
        }

        if ($action === 'check-dns') {
            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--json' => true,
                '--no-interaction' => true,
            ];
            $domain = strtolower(trim((string) ($payload['domain'] ?? '')));
            if ($domain !== '') {
                $this->assertValidHost($domain);
                $args['--domain'] = $domain;
            }

            $check = $this->callJsonSubcommand('mail:check', $args);
            if ($check === null || ($check['installed'] ?? false) !== true || ! is_array($check['checks'] ?? null)) {
                return ['success' => false, 'error' => is_string($check['error'] ?? null) ? $check['error'] : 'Could not run Mail DNS check.'];
            }

            return [
                'success' => true,
                'dns_check' => $check,
                'snapshot' => $this->snapshotAfterAction(fn (): array => $this->mailSnapshot($context)),
            ];
        }

        $output = new MaskedLogOutput($this->output);
        $error = null;
        $ok = false;
        $credentials = null;

        if ($action === 'create-account') {
            $email = $this->requireEmail($payload['email'] ?? null);
            $localPart = explode('@', $email)[0];
            $name = trim((string) ($payload['name'] ?? '')) ?: $localPart;
            $password = trim((string) ($payload['password'] ?? '')) ?: Str::password(24);
            $output->redact($password);

            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--email' => $email,
                '--name' => $name,
                '--password' => $password,
                '--no-interaction' => true,
            ];
            $quota = (int) ($payload['quota'] ?? 0);
            if ($quota >= 1) {
                $args['--quota'] = (string) min(1000, $quota);
            }
            if (array_key_exists('sso', $payload) && is_bool($payload['sso'])) {
                $args[$payload['sso'] ? '--sso' : '--no-sso'] = true;
            }

            $exit = $this->runSubcommand('mail:create', $args, $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to create mailbox.');
            if ($ok) {
                $credentials = [
                    'kind' => 'mailbox_created',
                    'email' => $email,
                    'password' => $password,
                ];
            }
        } elseif ($action === 'reset-password') {
            $email = $this->requireEmail($payload['email'] ?? null);
            $password = trim((string) ($payload['password'] ?? '')) ?: Str::password(24);
            $output->redact($password);

            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--email' => $email,
                '--password' => $password,
                '--force' => true,
                '--no-interaction' => true,
            ];
            if (array_key_exists('sso', $payload) && is_bool($payload['sso'])) {
                $args[$payload['sso'] ? '--sso' : '--no-sso'] = true;
            }

            $exit = $this->runSubcommand('mail:password', $args, $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to reset mailbox password.');
            if ($ok) {
                $credentials = [
                    'kind' => 'mailbox_password_reset',
                    'email' => $email,
                    'password' => $password,
                ];
            }
        } elseif ($action === 'delete-account') {
            $email = $this->requireEmail($payload['email'] ?? null);
            $deleteSso = ($payload['sso'] ?? false) === true;

            $exit = $this->runSubcommand('mail:delete', [
                'environment' => 'production',
                '--context' => $context,
                '--email' => $email,
                '--force' => true,
                ($deleteSso ? '--sso' : '--no-sso') => true,
                '--no-interaction' => true,
            ], $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to delete mailbox.');
        } elseif ($action === 'sync-sso') {
            $exit = $this->runSubcommand('mail:sync-sso', [
                'environment' => 'production',
                '--context' => $context,
                '--no-interaction' => true,
            ], $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to sync mailboxes to Zitadel SSO.');
        } elseif ($action === 'add-domain') {
            $domain = $this->requireHost($payload['domain'] ?? null);
            $cloudflareToken = trim((string) ($payload['cloudflare_token'] ?? ''));
            $acmeEmail = trim((string) ($payload['acme_email'] ?? ''));
            $output->redact($cloudflareToken);

            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--zone' => $domain,
                '--force' => true,
                '--no-interaction' => true,
            ];
            if ($cloudflareToken !== '') {
                $args['--cloudflare-token'] = $cloudflareToken;
            }
            if ($acmeEmail !== '') {
                $args['--acme-email'] = $this->requireEmail($acmeEmail);
            }

            $exit = $this->runSubcommand('mail:domain', $args, $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to onboard mail domain.');
        } elseif ($action === 'remove-domain') {
            if (($payload['confirm'] ?? false) !== true) {
                throw new InvalidArgumentException('Removing a mail domain requires explicit confirmation.');
            }
            $domain = $this->requireHost($payload['domain'] ?? null);
            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--domain' => $domain,
                '--force' => true,
                '--no-interaction' => true,
            ];
            if (($payload['with_sso'] ?? false) === true) {
                $args['--with-sso'] = true;
            }

            $exit = $this->runSubcommand('mail:domain-delete', $args, $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to remove mail domain.');
        } elseif ($action === 'configure-relay') {
            $provider = strtolower(trim((string) ($payload['provider'] ?? '')));
            if (! in_array($provider, ['remove', 'brevo', 'ses'], true)) {
                throw new InvalidArgumentException('Relay provider must be brevo, ses, or remove.');
            }

            if ($provider === 'remove') {
                $args = [
                    'environment' => 'production',
                    '--context' => $context,
                    '--remove' => true,
                    '--no-interaction' => true,
                ];
            } else {
                $username = $this->requireNonEmptyString($payload['username'] ?? null, 'An SMTP relay username is required.');
                $apiKey = $this->requireNonEmptyString($payload['api_key'] ?? null, 'An SMTP relay API key or password is required.');
                $output->redact($apiKey);

                $args = [
                    'environment' => 'production',
                    '--context' => $context,
                    '--provider' => $provider,
                    '--username' => $username,
                    '--api-key' => $apiKey,
                    '--no-interaction' => true,
                ];
                $region = trim((string) ($payload['region'] ?? ''));
                if ($region !== '') {
                    $args['--region'] = $region;
                }
                $port = (int) ($payload['port'] ?? 0);
                if ($port > 0 && $port <= 65535) {
                    $args['--port'] = (string) $port;
                }
            }

            $exit = $this->runSubcommand('mail:relay', $args, $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to configure outbound mail relay.');
        } elseif ($action === 'send-test') {
            $to = $this->requireEmail($payload['to'] ?? null);
            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--to' => $to,
                '--no-interaction' => true,
            ];
            $from = trim((string) ($payload['from'] ?? ''));
            if ($from !== '') {
                $args['--from'] = $this->requireEmail($from);
            }
            $password = trim((string) ($payload['password'] ?? ''));
            if ($password !== '') {
                $output->redact($password);
                $args['--password'] = $password;
            }

            $exit = $this->runSubcommand('mail:test', $args, $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Test email delivery failed.');
        } elseif ($action === 'restart') {
            $exit = $this->runSubcommand('mail:restart', [
                'environment' => 'production',
                '--context' => $context,
                '--no-interaction' => true,
            ], $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to restart Stalwart mail server.');
        }

        $result = ['success' => $ok, 'error' => $error];
        if ($credentials !== null) {
            $result['credentials'] = $credentials;
        }
        if ($ok) {
            $result['snapshot'] = $this->snapshotAfterAction(fn (): array => $this->mailSnapshot($context));
        }

        return $result;
    }

    /**
     * Collects non-secret Stalwart mail state; always strips admin/credential secrets.
     *
     * @return array<string, mixed>
     */
    private function mailSnapshot(string $context): array
    {
        $args = [
            'environment' => 'production',
            '--context' => $context,
            '--json' => true,
            '--no-interaction' => true,
        ];

        $info = $this->readForSnapshot('stalwart:show', $args, 'the mail server');
        $installed = (bool) ($info['installed'] ?? false);

        if (! $installed) {
            return [
                'installed' => false,
                'serverInfo' => ['installed' => false],
                'domains' => [],
                'accounts' => [],
                'queue' => 0,
                'wiredTools' => [],
            ];
        }

        $domainsData = $this->readForSnapshot('mail:domains', $args, 'the mail domains');
        $accountsData = $this->readForSnapshot('mail:accounts', $args, 'the mailboxes');
        $statusData = $this->readForSnapshot('mail:status', $args, 'the apps that send mail');

        return [
            'installed' => true,
            'serverInfo' => $this->stripSecrets($info),
            'domains' => array_values(is_array($domainsData['domains'] ?? null) ? $domainsData['domains'] : []),
            'accounts' => array_values(is_array($accountsData['accounts'] ?? null) ? $accountsData['accounts'] : []),
            'queue' => (int) ($accountsData['queue'] ?? $info['queue'] ?? 0),
            'wiredTools' => array_values(is_array($statusData['wiredTools'] ?? null) ? $statusData['wiredTools'] : []),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function runSsoAction(string $action, string $context, array $payload): array
    {
        if ($action === 'status') {
            return ['success' => true, 'snapshot' => $this->ssoSnapshot($context)];
        }

        $output = new MaskedLogOutput($this->output);
        $error = null;
        $ok = false;
        $credentials = null;

        if ($action === 'wire') {
            $tool = $this->requireSlug($payload['tool'] ?? null, 'tool');
            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--tool' => $tool,
                '--force' => true,
                '--no-interaction' => true,
            ];
            $domain = strtolower(trim((string) ($payload['domain'] ?? '')));
            if ($domain !== '') {
                $this->assertValidHost($domain);
                $args['--domain'] = $domain;
            }
            $adminEmail = trim((string) ($payload['admin_email'] ?? ''));
            if ($adminEmail !== '') {
                $args['--admin-email'] = $this->requireEmail($adminEmail);
            }
            if (($payload['sso_only'] ?? false) === true) {
                $args['--sso-only'] = true;
            }

            $exit = $this->runSubcommand('sso:wire', $args, $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to wire tool to Zitadel SSO.');
        } elseif ($action === 'unwire') {
            $tool = $this->requireSlug($payload['tool'] ?? null, 'tool');
            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--tool' => $tool,
                '--force' => true,
                '--no-interaction' => true,
            ];
            $domain = strtolower(trim((string) ($payload['domain'] ?? '')));
            if ($domain !== '') {
                $this->assertValidHost($domain);
                $args['--domain'] = $domain;
            }

            $exit = $this->runSubcommand('sso:unwire', $args, $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to unwire tool from Zitadel SSO.');
        } elseif ($action === 'grant') {
            $email = $this->requireEmail($payload['email'] ?? null);
            $tool = $this->requireSlug($payload['tool'] ?? null, 'tool');
            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--email' => $email,
                '--tool' => $tool,
                '--no-interaction' => true,
            ];
            $domain = strtolower(trim((string) ($payload['domain'] ?? '')));
            if ($domain !== '') {
                $this->assertValidHost($domain);
                $args['--domain'] = $domain;
            }
            $role = trim((string) ($payload['role'] ?? ''));
            if ($role !== '') {
                $args['--role'] = $this->requireRoleKey($role);
            }

            $exit = $this->runSubcommand('sso:grant', $args, $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to grant SSO role.');
        } elseif ($action === 'revoke') {
            $email = $this->requireEmail($payload['email'] ?? null);
            $role = $this->requireRoleKey($payload['role'] ?? null);
            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--email' => $email,
                '--role' => $role,
                '--force' => true,
                '--no-interaction' => true,
            ];
            $domain = strtolower(trim((string) ($payload['domain'] ?? '')));
            if ($domain !== '') {
                $this->assertValidHost($domain);
                $args['--domain'] = $domain;
            }

            $exit = $this->runSubcommand('sso:revoke', $args, $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to revoke SSO role.');
        } elseif ($action === 'create-user') {
            $email = $this->requireEmail($payload['email'] ?? null);
            $localPart = explode('@', $email)[0];
            $name = trim((string) ($payload['name'] ?? '')) ?: $localPart;
            $password = trim((string) ($payload['password'] ?? '')) ?: Str::password(24);
            $output->redact($password);

            $exit = $this->runSubcommand('sso:create', [
                'environment' => 'production',
                '--context' => $context,
                '--email' => $email,
                '--name' => $name,
                '--password' => $password,
                '--no-interaction' => true,
            ], $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to create Zitadel SSO user.');
            if ($ok) {
                $credentials = [
                    'kind' => 'sso_user_created',
                    'email' => $email,
                    'password' => $password,
                ];
            }
        } elseif ($action === 'reset-password') {
            $email = $this->requireEmail($payload['email'] ?? null);
            $password = trim((string) ($payload['password'] ?? '')) ?: Str::password(24);
            $output->redact($password);

            $exit = $this->runSubcommand('sso:password', [
                'environment' => 'production',
                '--context' => $context,
                '--email' => $email,
                '--password' => $password,
                '--no-interaction' => true,
            ], $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to change the SSO password.');
            if ($ok) {
                $credentials = [
                    'kind' => 'sso_password_reset',
                    'email' => $email,
                    'password' => $password,
                ];
            }
        } elseif ($action === 'create-org') {
            $zone = $this->requireHost($payload['zone'] ?? null);
            $cloudflareToken = trim((string) ($payload['cloudflare_token'] ?? ''));
            $output->redact($cloudflareToken);

            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--zone' => $zone,
                '--force' => true,
                '--no-interaction' => true,
            ];
            if ($cloudflareToken !== '') {
                $args['--cloudflare-token'] = $cloudflareToken;
            }
            $orgName = trim((string) ($payload['org_name'] ?? ''));
            if ($orgName !== '') {
                $args['--org-name'] = $orgName;
            }
            $adminEmail = trim((string) ($payload['admin_email'] ?? ''));
            if ($adminEmail !== '') {
                $args['--admin-email'] = $this->requireEmail($adminEmail);
            }

            $exit = $this->runSubcommand('sso:org', $args, $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to create Zitadel organization.');
        } elseif ($action === 'org-grant') {
            $org = $this->requireHost($payload['org'] ?? null);
            $tool = trim((string) ($payload['tool'] ?? ''));
            $project = trim((string) ($payload['project'] ?? ''));
            if ($tool === '' && $project === '') {
                throw new InvalidArgumentException('Choose a tool or project to grant access for.');
            }

            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--org' => $org,
                '--no-interaction' => true,
            ];
            if ($tool !== '') {
                $args['--tool'] = $this->requireSlug($tool, 'tool');
            }
            $domain = strtolower(trim((string) ($payload['domain'] ?? '')));
            if ($domain !== '') {
                $this->assertValidHost($domain);
                $args['--domain'] = $domain;
            }
            if ($project !== '') {
                $args['--project'] = $this->requireNonEmptyString($project, 'A valid project name is required.');
            }
            $roles = array_values(array_filter(array_map(
                fn (mixed $role): string => $this->requireRoleKey($role),
                is_array($payload['roles'] ?? null) ? $payload['roles'] : [],
            )));
            if ($roles !== []) {
                $args['--role'] = $roles;
            }

            $exit = $this->runSubcommand('sso:org-grant', $args, $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to grant organization SSO access.');
        } elseif ($action === 'delete-org') {
            if (($payload['confirm'] ?? false) !== true) {
                throw new InvalidArgumentException('Deleting a partner organization requires explicit confirmation.');
            }
            $org = $this->requireNonEmptyString($payload['org'] ?? null, 'An organization name is required.');
            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--org' => $org,
                '--force' => true,
                '--no-interaction' => true,
            ];
            if (($payload['with_mail'] ?? false) === true) {
                $args['--with-mail'] = true;
            }

            $exit = $this->runSubcommand('sso:org-delete', $args, $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to delete Zitadel organization.');
        } elseif ($action === 'prune') {
            $rawProjects = is_array($payload['projects'] ?? null) ? $payload['projects'] : [];
            $projects = array_values(array_filter(array_map(
                fn (mixed $project): string => $this->requireNonEmptyString($project, 'Each project entry must be non-empty.'),
                $rawProjects,
            )));
            if ($projects === []) {
                throw new InvalidArgumentException('Choose at least one orphaned SSO project to prune.');
            }

            $exit = $this->runSubcommand('sso:prune', [
                'environment' => 'production',
                '--context' => $context,
                '--project' => $projects,
                '--force' => true,
                '--no-interaction' => true,
            ], $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to prune orphaned SSO projects.');
        }

        $result = ['success' => $ok, 'error' => $error];
        if ($credentials !== null) {
            $result['credentials'] = $credentials;
        }
        if ($ok) {
            $result['snapshot'] = $this->snapshotAfterAction(fn (): array => $this->ssoSnapshot($context));
        }

        return $result;
    }

    /**
     * Collects non-secret Zitadel SSO state from `sso:status --json`.
     *
     * @return array<string, mixed>
     */
    private function ssoSnapshot(string $context): array
    {
        $status = $this->readForSnapshot('sso:status', [
            'environment' => 'production',
            '--context' => $context,
            '--json' => true,
            '--no-interaction' => true,
        ], 'the sign-in service');

        $installed = (bool) ($status['installed'] ?? false);
        if (! $installed) {
            return [
                'installed' => false,
                'org' => null,
                'wiredTools' => [],
                'grants' => [],
                'orgs' => [],
                'orphanedProjects' => [],
            ];
        }

        return [
            'installed' => true,
            'org' => is_string($status['org'] ?? null) ? $status['org'] : null,
            'wiredTools' => array_values(is_array($status['wiredTools'] ?? null) ? $status['wiredTools'] : []),
            'grants' => array_values(is_array($status['grants'] ?? null) ? $status['grants'] : []),
            'orgs' => array_values(is_array($status['orgs'] ?? null) ? $status['orgs'] : []),
            'orphanedProjects' => array_values(is_array($status['orphanedProjects'] ?? null) ? $status['orphanedProjects'] : []),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function runOpenBaoAction(string $action, string $context, array $payload): array
    {
        if ($action === 'status') {
            return ['success' => true, 'snapshot' => $this->openBaoSnapshot($context)];
        }

        $output = new MaskedLogOutput($this->output);
        $error = null;
        $ok = false;

        if ($action === 'seal') {
            if (($payload['confirm'] ?? false) !== true) {
                throw new InvalidArgumentException('Sealing OpenBao requires explicit confirmation.');
            }
            $exit = $this->runSubcommand('secrets:seal', [
                'environment' => 'production',
                '--context' => $context,
                '--force' => true,
                '--no-interaction' => true,
            ], $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to seal OpenBao.');
        } elseif ($action === 'unseal') {
            $exit = $this->runSubcommand('secrets:unseal', [
                'environment' => 'production',
                '--context' => $context,
                '--no-interaction' => true,
            ], $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to unseal OpenBao.');
        } elseif ($action === 'rotate') {
            $all = ($payload['all'] ?? false) === true;
            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--force' => true,
                '--no-interaction' => true,
            ];
            if ($all) {
                $args['--all'] = true;
            } else {
                $args['--tool'] = $this->requireSlug($payload['tool'] ?? null, 'tool');
                $domain = strtolower(trim((string) ($payload['domain'] ?? '')));
                if ($domain !== '') {
                    $this->assertValidHost($domain);
                    $args['--domain'] = $domain;
                }
            }

            $exit = $this->runSubcommand('secrets:rotate', $args, $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to rotate database password in OpenBao.');
        } elseif ($action === 'wire') {
            $all = ($payload['all'] ?? false) === true;
            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--force' => true,
                '--no-interaction' => true,
            ];
            if ($all) {
                $args['--all'] = true;
            } else {
                $args['--tool'] = $this->requireSlug($payload['tool'] ?? null, 'tool');
                $domain = strtolower(trim((string) ($payload['domain'] ?? '')));
                if ($domain !== '') {
                    $this->assertValidHost($domain);
                    $args['--domain'] = $domain;
                }
            }
            $period = trim((string) ($payload['rotation_period'] ?? ''));
            if ($period !== '') {
                if (preg_match('/^\d+[smhd]$/', $period) !== 1) {
                    throw new InvalidArgumentException('Rotation period must use a valid duration such as 168h or 30d.');
                }
                $args['--rotation-period'] = $period;
            }

            $exit = $this->runSubcommand('secrets:wire', $args, $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to wire tool to OpenBao rotation.');
        } elseif ($action === 'unwire') {
            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--tool' => $this->requireSlug($payload['tool'] ?? null, 'tool'),
                '--force' => true,
                '--no-interaction' => true,
            ];
            $domain = strtolower(trim((string) ($payload['domain'] ?? '')));
            if ($domain !== '') {
                $this->assertValidHost($domain);
                $args['--domain'] = $domain;
            }

            $exit = $this->runSubcommand('secrets:unwire', $args, $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to unwire tool from OpenBao rotation.');
        } elseif ($action === 'grant') {
            $app = $this->requireSlug($payload['app'] ?? null, 'app');
            $email = $this->requireEmail($payload['email'] ?? null);
            $role = strtolower(trim((string) ($payload['role'] ?? '')));
            if (! in_array($role, ['developer', 'viewer'], true)) {
                throw new InvalidArgumentException("Role must be 'developer' or 'viewer'.");
            }

            $exit = $this->runSubcommand('secrets:grant', [
                'environment' => 'production',
                '--context' => $context,
                '--app' => $app,
                '--email' => $email,
                '--role' => $role,
                '--no-interaction' => true,
            ], $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to grant OpenBao app secrets access.');
        } elseif ($action === 'revoke') {
            $app = $this->requireSlug($payload['app'] ?? null, 'app');
            $email = $this->requireEmail($payload['email'] ?? null);
            $args = [
                'environment' => 'production',
                '--context' => $context,
                '--app' => $app,
                '--email' => $email,
                '--force' => true,
                '--no-interaction' => true,
            ];
            $role = strtolower(trim((string) ($payload['role'] ?? '')));
            if ($role !== '') {
                if (! in_array($role, ['developer', 'viewer'], true)) {
                    throw new InvalidArgumentException("Role must be 'developer' or 'viewer'.");
                }
                $args['--role'] = $role;
            }

            $exit = $this->runSubcommand('secrets:revoke', $args, $output);
            $ok = $exit === 0;
            $error = $ok ? null : $this->lastLines($output->fetch(), 'Failed to revoke OpenBao app secrets access.');
        }

        $result = ['success' => $ok, 'error' => $error];
        if ($ok) {
            $result['snapshot'] = $this->snapshotAfterAction(fn (): array => $this->openBaoSnapshot($context));
        }

        return $result;
    }

    /**
     * Collects non-secret OpenBao status from `secrets:status --json`.
     *
     * @return array<string, mixed>
     */
    private function openBaoSnapshot(string $context): array
    {
        $status = $this->readForSnapshot('secrets:status', [
            'environment' => 'production',
            '--context' => $context,
            '--json' => true,
            '--no-interaction' => true,
        ], 'the secrets vault');

        $installed = (bool) ($status['installed'] ?? false);
        if (! $installed) {
            return [
                'installed' => false,
                'bootstrapped' => false,
                'sealed' => null,
                'staticRoles' => [],
                'customEnv' => [],
            ];
        }

        return [
            'installed' => true,
            'bootstrapped' => (bool) ($status['bootstrapped'] ?? false),
            'sealed' => isset($status['sealed']) && is_bool($status['sealed']) ? $status['sealed'] : null,
            'staticRoles' => array_values(is_array($status['staticRoles'] ?? null) ? $status['staticRoles'] : []),
            'customEnv' => array_values(is_array($status['customEnv'] ?? null) ? $status['customEnv'] : []),
        ];
    }

    /**
     * One command's answer for a snapshot. A command that failed says so here, so an empty list is
     * never saved for something that could not be read.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function readForSnapshot(string $command, array $arguments, string $what): array
    {
        $answer = $this->callJsonSubcommand($command, $arguments);
        $error = $answer['error'] ?? null;

        if ($answer === null || (is_string($error) && $error !== '')) {
            throw new RuntimeException("Could not read {$what}.".(is_string($error) ? " {$error}" : ''));
        }

        return $answer;
    }

    /**
     * The figures after an action that worked. The action stands even when they can't be read again:
     * LaraKube Cloud then keeps the ones it has, and still gets a password the action made.
     *
     * @param  callable(): array<string, mixed>  $read
     * @return array<string, mixed>|null
     */
    private function snapshotAfterAction(callable $read): ?array
    {
        try {
            return $read();
        } catch (RuntimeException $e) {
            $this->laraKubeWarn("The action worked, but the page's figures were not updated. {$e->getMessage()}");

            return null;
        }
    }

    /**
     * Recursively strips sensitive keys (passwords, secrets, tokens, keys) from snapshot arrays.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function stripSecrets(array $data): array
    {
        $cleaned = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match('/password|secret|token|api[_-]?key|private[_-]?key/i', $key) === 1) {
                continue;
            }
            $cleaned[$key] = is_array($value) ? $this->stripSecrets($value) : $value;
        }

        return $cleaned;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function runSubcommand(string $command, array $arguments, OutputInterface $output): int
    {
        $application = $this->getApplication();
        if ($application === null || ! $application->has($command)) {
            throw new RuntimeException("Subcommand {$command} is not registered.");
        }

        $previousStdout = State::stdout();
        $previousJsonMode = State::isJsonMode();

        try {
            return $application->find($command)->run(new ArrayInput($arguments), $output);
        } finally {
            State::setStdout($previousStdout);
            State::setJsonMode($previousJsonMode);
            $out = $this->output->getOutput();
            \Termwind\renderUsing($out instanceof ConsoleOutputInterface && $previousJsonMode ? $out->getErrorOutput() : $out);
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>|null
     */
    private function callJsonSubcommand(string $command, array $arguments): ?array
    {
        $buffer = new BufferedOutput;
        $this->runSubcommand($command, $arguments, $buffer);
        $raw = trim($buffer->fetch());
        if ($raw === '') {
            return null;
        }

        $lines = array_values(array_filter(array_map(trim(...), preg_split('/\R/u', $raw) ?: [])));
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $decoded = json_decode($lines[$i], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        $whole = json_decode($raw, true);

        return is_array($whole) ? $whole : null;
    }

    /**
     * Temporarily sets process environment variables for a child Artisan invocation and restores prior values.
     *
     * @template T
     *
     * @param  array<string, string|null>  $vars
     * @param  callable(): T  $callback
     * @return T
     */
    private function withScopedEnv(array $vars, callable $callback): mixed
    {
        $previous = [];
        foreach ($vars as $key => $value) {
            $existing = getenv($key);
            $previous[$key] = $existing === false ? null : $existing;
            if ($value !== null) {
                putenv("{$key}={$value}");
            }
        }

        try {
            return $callback();
        } finally {
            foreach ($previous as $key => $value) {
                if ($value === null) {
                    putenv($key);
                } else {
                    putenv("{$key}={$value}");
                }
            }
        }
    }

    private function assertValidHost(string $host): void
    {
        if (preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host) !== 1) {
            throw new InvalidArgumentException("{$host} is not a valid host.");
        }
    }

    private function requireHost(mixed $value): string
    {
        $host = strtolower(trim((string) $value));
        $this->assertValidHost($host);

        return $host;
    }

    private function requireEmail(mixed $value): string
    {
        $email = strtolower(trim((string) $value));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('A valid email address is required.');
        }

        return $email;
    }

    private function requireSlug(mixed $value, string $label): string
    {
        $slug = strtolower(trim((string) $value));
        if ($slug === '' || preg_match('/^[a-z0-9-]+$/', $slug) !== 1) {
            throw new InvalidArgumentException("A valid {$label} identifier is required.");
        }

        return $slug;
    }

    private function requireRoleKey(mixed $value): string
    {
        $role = trim((string) $value);
        if ($role === '' || preg_match('/^[a-zA-Z0-9._:-]+$/', $role) !== 1) {
            throw new InvalidArgumentException('A valid role identifier is required.');
        }

        return $role;
    }

    private function requireNonEmptyString(mixed $value, string $message): string
    {
        $string = trim((string) $value);
        if ($string === '') {
            throw new InvalidArgumentException($message);
        }

        return $string;
    }

    private function requireEndpoint(mixed $value): string
    {
        $endpoint = trim((string) $value);
        if ($endpoint === '' || filter_var($endpoint, FILTER_VALIDATE_URL) === false || ! str_starts_with(strtolower($endpoint), 'https://')) {
            throw new InvalidArgumentException('A valid HTTPS S3 endpoint URL is required.');
        }

        return $endpoint;
    }

    private function requireCron(mixed $value): string
    {
        $cron = preg_replace('/\s+/', ' ', trim((string) $value)) ?? '';
        $parts = $cron === '' ? [] : explode(' ', $cron);
        if (count($parts) !== 5 || preg_match('/^[0-9*\/,\- ]+$/', $cron) !== 1) {
            throw new InvalidArgumentException('A valid 5-field cron expression is required.');
        }

        return $cron;
    }

    private function requireTimezone(mixed $value): string
    {
        $tz = trim((string) ($value ?: 'UTC'));
        if (! in_array($tz, timezone_identifiers_list(), true)) {
            throw new InvalidArgumentException("Unknown timezone '{$tz}'.");
        }

        return $tz;
    }

    private function requireBackupId(mixed $value): string
    {
        $id = trim((string) $value);
        if ($id === '' || preg_match('/^\d{4}-\d{2}-\d{2}-\d{6}$/', $id) !== 1) {
            throw new InvalidArgumentException('A valid backup ID (YYYY-MM-DD-HHMMSS) is required.');
        }

        return $id;
    }

    private function requireTargetName(string $value, string $kind): string
    {
        if (preg_match('/^[a-zA-Z0-9._-]+$/', $value) !== 1) {
            throw new InvalidArgumentException("Invalid {$kind} target name.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    private function pruneRetentionArgs(array $payload): array
    {
        return [
            '--keep-daily' => (string) max(0, min(365, (int) ($payload['keep_daily'] ?? 7))),
            '--keep-weekly' => (string) max(0, min(52, (int) ($payload['keep_weekly'] ?? 4))),
            '--keep-monthly' => (string) max(0, min(36, (int) ($payload['keep_monthly'] ?? 6))),
        ];
    }
}
