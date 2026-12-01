<?php

namespace App\Commands\N8n;

use App\Commands\Tool\AbstractToolInitCommand;
use App\Data\ToolInstance;
use App\Enums\DatabaseDriver;
use App\Enums\SharedClusterService;
use App\Services\Kubectl;
use App\Traits\ConfirmsDestructiveAction;
use App\Traits\DeploysClusterTool;
use App\Traits\InteractsWithClusterContext;
use App\Traits\InteractsWithIngressProxy;
use App\Traits\InteractsWithPlex;
use App\Traits\InteractsWithVolumeSizing;
use App\Traits\LaraKubeOutput;
use App\Traits\ManagesToolCustomEnv;
use App\Traits\RequiresFlagsWhenNonInteractive;
use App\Traits\ResolvesToolEnvironment;
use App\Traits\ResolvesToolHost;
use App\Traits\StreamsProcessOutput;
use Illuminate\Support\Str;

abstract class N8nInitCommand extends AbstractToolInitCommand
{
    use ConfirmsDestructiveAction, DeploysClusterTool, InteractsWithClusterContext, InteractsWithIngressProxy, InteractsWithPlex, InteractsWithVolumeSizing, LaraKubeOutput, ManagesToolCustomEnv, RequiresFlagsWhenNonInteractive, ResolvesToolEnvironment, ResolvesToolHost, StreamsProcessOutput;

    protected function runInit(): int
    {
        return $this->deployN8n();
    }

    protected function deployN8n(): int
    {
        $engine = 'n8n';
        $toolBrand = $this->tool()->brandName();
        $env = $this->resolveEnvironment();
        $context = $this->resolveToolContext($env, $this->option('context'));
        $this->plexContext = $context;
        $kubectl = Kubectl::forContext($context)->prefix();

        [$customEnvSet, $customEnvSetErrors] = $this->parseEnvPairs((array) $this->option('custom-env'));
        [$customEnvSetSecret, $customEnvSetSecretErrors] = $this->parseEnvPairs((array) $this->option('custom-env-secret'));
        $customEnvErrors = [...$customEnvSetErrors, ...$customEnvSetSecretErrors];
        if ($customEnvErrors !== []) {
            $this->laraKubeError('Malformed --custom-env/--custom-env-secret KEY=VALUE pair(s): '.implode(', ', $customEnvErrors));

            return 1;
        }

        [$host, $instance] = $this->resolveInstanceAwareHost(SharedClusterService::N8N, $this->tool(), $env, $kubectl, $toolBrand);

        $dbChoice = strtolower(trim((string) $this->option('db')));
        if ($dbChoice !== '' && ! in_array($dbChoice, ['postgres', 'sqlite'], true)) {
            $this->laraKubeError("Unsupported --db='{$dbChoice}'. Choose postgres or sqlite.");

            return 1;
        }

        $names = ToolInstance::forHost($this->tool(), $host, $engine);
        $ns = $names->namespace();
        $noPlex = (bool) $this->option('no-plex') || $dbChoice === 'sqlite';
        $vpnOnly = (bool) $this->option('vpn-only');
        $cluster = Kubectl::forContext(($context ?? '') !== '' ? $context : null);

        if ($vpnOnly && ! $this->ensureVpnMiddleware($this->tool(), $kubectl, $names->instance, $names->engine)) {
            $this->laraKubeError('Failed to create the VPN-only Middleware — check kubectl access to the cluster above and re-run.');

            return 1;
        }

        if (! $noPlex) {
            if (! $this->ensureCommons(['postgres'])) {
                return 1;
            }
        }

        // Reused on every re-run: a new encryption key would make every
        // credential saved in n8n undecryptable.
        $dbPassword = $cluster->secretValue($ns, $names->secret(), 'db-password') ?? Str::random(24);
        $encryptionKey = $cluster->secretValue($ns, $names->secret(), 'encryption-key') ?? Str::random(32);
        // Shared by n8n and its task-runner sidecar; reused so a re-run doesn't
        // restart both just to swap a token.
        $runnersAuthToken = $cluster->secretValue($ns, $names->secret(), 'runners-auth-token') ?? Str::random(48);

        $dbName = $names->database();

        if (! $noPlex) {
            $driver = DatabaseDriver::POSTGRESQL;

            if (! $this->allocateDatabase($driver, $dbName, $dbPassword)) {
                return 1;
            }
        }

        $this->withSpin("Ensuring namespace {$ns}...", fn () => $cluster->apply((string) json_encode([
            'apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => $ns],
        ]))->ok);

        $this->withSpin('Syncing secrets...', fn () => $cluster->putSecret($ns, $names->secret(), [
            'encryption-key' => $encryptionKey,
            'db-password' => $dbPassword,
            'runners-auth-token' => $runnersAuthToken,
        ], $names->labels()));

        $customEnv = $this->seedCustomEnvAtInit($cluster, $names, $kubectl, $env, $customEnvSet, $customEnvSetSecret);

        $manifest = view("k8s.{$engine}.shared", [
            'volumeSize' => $this->volumeSizeResolver($kubectl, $ns),
            'engine' => $engine,
            'names' => $names,
            'host' => $host,
            'dbName' => $dbName,
            'dbPassword' => $dbPassword,
            'plexNamespace' => $this->plexNamespace(),
            'noPlex' => $noPlex,
            'vpnOnly' => $vpnOnly,
            'isLocal' => $env === 'local',
            'proxied' => $this->resolveProxied($env === 'local'),
            'customEnvConfigMap' => $customEnv['configMap'],
            'customEnvSecret' => $customEnv['secret'],
        ])->render();

        if (! $this->guardPreInstall($kubectl, $manifest)) {
            return 1;
        }

        if (! $this->kubectlStep("Applying {$toolBrand} manifests...", fn () => $cluster->apply($manifest))
            || ! $this->kubectlStep("Waiting for {$toolBrand}...", fn () => $cluster->rolloutStatus($ns, $names->deployment(), timeoutSeconds: 420))) {
            return 1;
        }

        $this->registerDeployedTool($this->tool(), $kubectl, $host, instance: $instance, extra: ['engine' => $engine]);

        $this->laraKubeNewLine();
        $this->laraKubeInfo("✅ {$toolBrand} stack is live.");
        $this->newLine();
        $this->line("  <fg=gray>Access URL:</>              <fg=blue>https://{$host}</>");

        $this->newLine();

        return 0;
    }

    protected function resolveEnvironment(): string
    {
        return $this->resolveToolEnvironment($this->tool());
    }
}
