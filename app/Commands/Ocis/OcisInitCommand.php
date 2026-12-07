<?php

namespace App\Commands\Ocis;

use App\Commands\Tool\AbstractToolInitCommand;
use App\Data\ToolInstance;
use App\Enums\ClusterTool;
use App\Enums\SharedClusterService;
use App\Enums\StorageDriver;
use App\Services\Kubectl;
use App\Traits\ConfirmsDestructiveAction;
use App\Traits\DeploysClusterTool;
use App\Traits\InteractsWithClusterContext;
use App\Traits\InteractsWithIngressProxy;
use App\Traits\InteractsWithOcisExtensions;
use App\Traits\InteractsWithPlex;
use App\Traits\InteractsWithVolumeSizing;
use App\Traits\LaraKubeOutput;
use App\Traits\ReadsClusterSecrets;
use App\Traits\RequiresFlagsWhenNonInteractive;
use App\Traits\ResolvesToolEnvironment;
use App\Traits\ResolvesToolHost;
use App\Traits\StreamsProcessOutput;
use App\Traits\SyncsClusterSecrets;
use App\Traits\VerifiesKubernetesRollout;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Spatie\TemporaryDirectory\TemporaryDirectory;

abstract class OcisInitCommand extends AbstractToolInitCommand
{
    use ConfirmsDestructiveAction, DeploysClusterTool, InteractsWithClusterContext, InteractsWithIngressProxy, InteractsWithOcisExtensions, InteractsWithPlex, InteractsWithVolumeSizing, LaraKubeOutput, ReadsClusterSecrets, RequiresFlagsWhenNonInteractive, ResolvesToolEnvironment, ResolvesToolHost, StreamsProcessOutput, SyncsClusterSecrets, VerifiesKubernetesRollout;

    protected function runInit(): int
    {
        return $this->deployDrive();
    }

    protected function deployDrive(): int
    {
        $this->resolveEngine();
        $env = $this->resolveEnvironment();
        $context = $this->resolveToolContext($env, $this->option('context'));
        $this->plexContext = $context;
        $kubectl = Kubectl::forContext($context)->prefix();
        $host = $this->resolveToolHost(SharedClusterService::DRIVE, ClusterTool::OCIS, $env, $kubectl);
        // Every tool's instance identifier is a real, host-derived slug —
        // Drive included, even though oCIS's metadata PVC is ReadWriteOnce so
        // a genuine second instance needs its own node regardless of naming.
        $names = ToolInstance::forHost(ClusterTool::OCIS, $host);
        $instance = $names->instance;

        $dbChoice = strtolower(trim((string) $this->option('db')));
        if ($dbChoice !== '' && ! in_array($dbChoice, ['postgres', 'sqlite'], true)) {
            $this->laraKubeError("Unsupported --db='{$dbChoice}'. Choose postgres or sqlite.");

            return 1;
        }

        $ns = $names->namespace();
        $noPlex = (bool) $this->option('no-plex') || $dbChoice === 'sqlite';
        $vpnOnly = (bool) $this->option('vpn-only');

        if ($vpnOnly && ! $this->ensureVpnMiddleware(ClusterTool::OCIS, $kubectl, $instance)) {
            $this->laraKubeError('Failed to create the VPN-only Middleware — check kubectl access to the cluster above and re-run.');

            return 1;
        }

        $s3Creds = null;

        if (! $noPlex) {
            if (! $this->ensureCommons(['seaweedfs'])) {
                return 1;
            }

            $s3Creds = $this->readCommonsS3Credentials();
            if (! $s3Creds) {
                $this->laraKubeError('Failed to read SeaweedFS credentials from the Plex Commons.');

                return 1;
            }

            if (! $this->allocateStorageBucket(StorageDriver::SEAWEEDFS, $names->bucket())) {
                return 1;
            }
        }

        $adminPassword = $this->readDriveSecret($kubectl, $names, 'admin-password') ?? Str::random(24);
        $machineAuth = $this->readDriveSecret($kubectl, $names, 'machine-auth-api-key') ?? Str::random(32);
        $jwtSecret = $this->readDriveSecret($kubectl, $names, 'jwt-secret') ?? Str::random(32);
        $transferSecret = $this->readDriveSecret($kubectl, $names, 'transfer-secret') ?? Str::random(32);
        $systemUserApiKey = $this->readDriveSecret($kubectl, $names, 'system-user-api-key') ?? Str::random(32);
        $serviceAccountSecret = $this->readDriveSecret($kubectl, $names, 'service-account-secret') ?? Str::random(32);
        $rekeyKey = $this->readDriveSecret($kubectl, $names, 'rekey-key') ?? Str::random(32);

        $this->withSpin("Ensuring namespace {$ns}...", fn () => Process::run(
            "{$kubectl} create namespace {$ns} --dry-run=client -o yaml | {$kubectl} apply -f -",
        ));

        $clusterEnv = $env === 'local' ? 'dev' : $env;
        $this->withSpin('Syncing secrets...', function () use ($kubectl, $ns, $names, $clusterEnv, $adminPassword, $machineAuth, $jwtSecret, $transferSecret, $systemUserApiKey, $serviceAccountSecret, $rekeyKey): void {
            Kubectl::fromPrefix($kubectl)->putSecret($ns, $names->secret(), ['admin-password' => $adminPassword, 'machine-auth-api-key' => $machineAuth, 'jwt-secret' => $jwtSecret, 'transfer-secret' => $transferSecret, 'system-user-api-key' => $systemUserApiKey, 'service-account-secret' => $serviceAccountSecret, 'rekey-key' => $rekeyKey], $names->labels());

            if ($this->isOpenBaoBootstrapped($kubectl, $this->secretsNamespace())) {
                $this->pushClusterSecret($kubectl, 'DRIVE_ADMIN_PASSWORD', $adminPassword, $clusterEnv);
                $this->pushClusterSecret($kubectl, 'DRIVE_MACHINE_AUTH_API_KEY', $machineAuth, $clusterEnv);
                $this->pushClusterSecret($kubectl, 'DRIVE_JWT_SECRET', $jwtSecret, $clusterEnv);
                $this->pushClusterSecret($kubectl, 'DRIVE_TRANSFER_SECRET', $transferSecret, $clusterEnv);
                $this->pushClusterSecret($kubectl, 'DRIVE_SYSTEM_USER_API_KEY', $systemUserApiKey, $clusterEnv);
                $this->pushClusterSecret($kubectl, 'DRIVE_SERVICE_ACCOUNT_SECRET', $serviceAccountSecret, $clusterEnv);
                $this->pushClusterSecret($kubectl, 'DRIVE_REKEY_KEY', $rekeyKey, $clusterEnv);
            }
        });

        $extensions = $this->resolveExtensions();

        // Re-render WITH the office layer whenever CODE is deployed, so a plain
        // re-run of this command never silently strips the WOPI sidecar that
        // drive:office:init added.
        $office = $this->driveOfficeInstalled($kubectl, $ns);

        $manifest = view('k8s.ocis.ocis', [
            'volumeSize' => $this->volumeSizeResolver($kubectl, $ns),
            'host' => $host,
            'instance' => $instance,
            'office' => $office,
            'officeHost' => "office.{$host}",
            's3Creds' => $s3Creds,
            'plexNamespace' => $this->plexNamespace(),
            'noPlex' => $noPlex,
            'vpnOnly' => $vpnOnly,
            'isLocal' => $env === 'local',
            'proxied' => $this->resolveProxied($env === 'local'),
            'extensions' => $extensions,
        ])->render();

        $temporaryDirectory = TemporaryDirectory::make();
        $tmp = $temporaryDirectory->path('larakube-drive.yaml');
        file_put_contents($tmp, $manifest);

        $engineName = 'oCIS';

        $rolledOut = $this->withSpin(
            "Applying Drive ({$engineName}) manifests...",
            fn () => $this->applyAndVerifyRollout($kubectl, $tmp, $ns, $names->deployment(), 120, tool: ClusterTool::OCIS),
        );
        $temporaryDirectory->delete();

        if (! $rolledOut) {
            return 1;
        }

        $this->registerDeployedTool(ClusterTool::OCIS, $kubectl, $host, $instance);

        if ($extensions !== []) {
            $installed = $this->getInstalledOcisExtensions($kubectl, $ns, $names->deployment());
            $installedCount = 0;

            foreach ($extensions as $ext) {
                $norm = strtolower(str_replace(['-', '_', '.', ' '], '', $ext));
                $alreadyInstalled = in_array($ext, $installed, true)
                    || in_array(str_replace('drawio', 'draw-io', $ext), $installed, true)
                    || in_array($norm, array_map(fn (string $i): string => strtolower(str_replace(['-', '_', '.', ' '], '', $i)), $installed), true);

                if (! $alreadyInstalled) {
                    $installedOk = $this->withSpin(
                        "Installing Drive extension '{$ext}'...",
                        fn (): bool => $this->installOcisExtension($kubectl, $ns, $ext, deployment: $names->deployment()),
                    );
                    if ($installedOk) {
                        $installedCount++;
                    }
                }
            }

            if ($installedCount > 0) {
                $this->withSpin('Restarting Drive (oCIS) deployment to activate extensions...', function () use ($kubectl, $ns, $names): bool {
                    return Process::run("{$kubectl} rollout restart deploy/{$names->deployment()} -n {$ns}")->exitCode() === 0;
                });
                $this->withSpin('Waiting for Drive (oCIS) rollout...', function () use ($kubectl, $ns, $names): bool {
                    return Process::timeout(130)->run("{$kubectl} rollout status deploy/{$names->deployment()} -n {$ns} --timeout=120s")->exitCode() === 0;
                });
            }
        }

        $this->laraKubeNewLine();
        $this->laraKubeInfo("✅ Drive ({$engineName}) stack is live.");
        $this->newLine();
        $this->line("  <fg=gray>Access URL:</>              <fg=blue>https://{$host}</>");
        $this->line('  <fg=gray>Admin Username:</>          <fg=blue>admin</>');
        $this->line("  <fg=gray>Admin Password:</>          <fg=blue>{$adminPassword}</>");
        $this->newLine();

        return 0;
    }

    protected function resolveEnvironment(): string
    {
        return $this->resolveToolEnvironment(ClusterTool::OCIS);
    }

    protected function resolveEngine(): string
    {
        $explicit = strtolower((string) $this->option('engine'));
        if ($explicit !== '' && $explicit !== 'ocis') {
            $this->laraKubeError("Unknown drive engine '{$explicit}'. Supported: ocis.");
            exit(1);
        }

        return 'ocis';
    }

    protected function resolveExtensions(): array
    {
        $raw = strtolower((string) $this->option('extensions'));
        if ($raw === '') {
            return [];
        }

        $allowed = ['drawio', 'draw-io', 'excalidraw'];
        $extensions = array_filter(array_map('trim', explode(',', $raw)));
        $invalid = array_diff($extensions, $allowed);

        if ($invalid !== []) {
            $this->laraKubeError('Unsupported extensions: '.implode(', ', $invalid).'. Supported: '.implode(', ', $allowed));
            exit(1);
        }

        return array_values(array_unique($extensions));
    }

    protected function driveNamespace(): string
    {
        return ClusterTool::OCIS->namespace();
    }

    protected function driveOfficeInstalled(string $kubectl, string $ns): bool
    {
        return ToolInstance::componentDeployed($kubectl, ClusterTool::OCIS, 'code');
    }

    protected function readDriveSecret(string $kubectl, ToolInstance $names, string $key): ?string
    {
        return $this->readClusterSecretKey($kubectl, $names->namespace(), $names->secret(), $key);
    }
}
