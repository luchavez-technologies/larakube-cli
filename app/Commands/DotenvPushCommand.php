<?php

namespace App\Commands;

use App\Enums\StorageDriver;
use App\Services\CertificateMethod;
use App\Services\Kubectl;
use App\Services\PlexService;
use App\Services\PushedEnvNextStep;
use App\Services\Storage\StorageLogin;
use App\Support\EnvKeyClassifier;
use App\Traits\EmitsJsonOutput;
use App\Traits\InteractsWithProjectConfig;
use App\Traits\InteractsWithRemoteDeploy;
use App\Traits\InteractsWithSecrets;
use App\Traits\LaraKubeOutput;
use App\Traits\PushesBuildEnvToCi;
use App\Traits\ReadsEnvSources;
use App\Traits\ResolvesEnvironmentContext;
use App\Traits\SyncsClusterSecrets;
use LaravelZero\Framework\Commands\Command;

class DotenvPushCommand extends Command
{
    use EmitsJsonOutput, InteractsWithProjectConfig, InteractsWithRemoteDeploy, InteractsWithSecrets, LaraKubeOutput, PushesBuildEnvToCi, ReadsEnvSources, ResolvesEnvironmentContext, SyncsClusterSecrets;

    protected $signature = 'dotenv:push
        {environment? : The environment to push — omit to pick from the project\'s envs}
        {--app= : App name OpenBao secrets are scoped under (defaults to this project\'s name)}
        {--context= : Override the kube-context to push to}
        {--json : Emit machine-readable JSON output}';

    protected $description = "Write .env.<environment>'s secret keys into the cluster (laravel-secrets) directly from this machine — never through CI. Uses OpenBao when present, a direct kubectl apply otherwise.";

    public function handle(): int
    {
        if ($this->option('json')) {
            $this->enableJsonMode();
        } else {
            $this->renderHeader();
        }

        $config = $this->getProjectConfig(getcwd());
        if ($config === null) {
            if ($this->option('json')) {
                $this->jsonOutput(['success' => false, 'error' => 'Run `dotenv:push` inside a LaraKube project.']);
            } else {
                $this->laraKubeError('Run `dotenv:push` inside a LaraKube project.');
            }

            return 1;
        }

        $arg = (string) ($this->argument('environment') ?? '');
        $env = $arg !== '' ? $arg : ($this->option('json') || ! $this->input->isInteractive() ? ($config->getEnvironments()[0] ?? null) : $this->pickEnvironment($config));
        if ($env === null) {
            if ($this->option('json')) {
                $this->jsonOutput(['success' => false, 'error' => 'This project has no cloud environments yet.']);
            } else {
                $this->laraKubeWarn('This project has no cloud environments yet — add one with `larakube env <name>`.');
            }

            return 0;
        }
        if ($config->getEnvironment($env) === null) {
            if ($this->option('json')) {
                $this->jsonOutput(['success' => false, 'error' => "No '{$env}' environment in this project."]);
            } else {
                $this->laraKubeError("No '{$env}' environment in this project — run `larakube env {$env}` first.");
            }

            return 1;
        }

        $envFile = $config->getPath().($env === 'local' ? '/.env' : '/.env.'.$env);
        if (! is_file($envFile)) {
            if ($this->option('json')) {
                $this->jsonOutput(['success' => false, 'error' => "No '{$envFile}' on disk — nothing to push."]);
            } else {
                $this->laraKubeError("No '{$envFile}' on disk — nothing to push.");
            }

            return 1;
        }

        $namespace = $config->getNamespace($env);

        // Static SPAs (Docusaurus, Vite, Astro) run Caddy with zero runtime
        // Secret/ConfigMap — push all .env.<env> variables to CI ({ENV}_BUILD_ENV).
        if ($config->framework?->isStaticSpa() && $env !== 'local') {
            $local = $this->parseDotenvVars((string) file_get_contents($envFile));
            if ($local === []) {
                if ($this->option('json')) {
                    $this->jsonOutput([
                        'success' => true,
                        'environment' => $env,
                        'namespace' => $namespace,
                        'backend' => $this->detectCiPlatform($config, $env),
                        'pushed' => 0,
                        'keys' => [],
                        'message' => "No variables found in '{$envFile}' — nothing to push.",
                    ]);
                } else {
                    $this->laraKubeWarn("No variables found in '{$envFile}' — nothing to push.");
                }

                return 0;
            }

            $ciResult = $this->pushBuildEnvToCi($config, $env, $config->getPath());
            if (! $ciResult['pushed']) {
                $error = $ciResult['error'] ?? 'Failed to upload CI build environment.';
                if ($this->option('json')) {
                    $this->jsonOutput([
                        'success' => false,
                        'environment' => $env,
                        'backend' => $ciResult['platform'],
                        'secretName' => $ciResult['secretName'],
                        'error' => $error,
                    ]);
                } else {
                    $this->laraKubeError($error);
                }

                return 1;
            }

            if ($this->option('json')) {
                $this->jsonOutput([
                    'success' => true,
                    'environment' => $env,
                    'namespace' => $namespace,
                    'backend' => $ciResult['platform'],
                    'secretName' => $ciResult['secretName'],
                    'pushed' => $ciResult['count'],
                    'keys' => $ciResult['keys'],
                    'next' => $this->completeNextStep(PushedEnvNextStep::rebuild($env), $env),
                ]);
            } else {
                $this->laraKubeInfo("Pushed {$ciResult['count']} build-time variable(s) from .env.{$env} to {$ciResult['platform']} secret '{$ciResult['secretName']}'.");
                $this->reportNextStep($this->completeNextStep(PushedEnvNextStep::rebuild($env), $env));
            }

            return 0;
        }

        $context = $this->option('context') ?: $this->environmentContextOrCurrent($config, $env);
        $kubectl = Kubectl::forContext($context)->prefix();
        $this->ensureNamespace($kubectl, $namespace);
        $app = (string) ($this->option('app') ?: $config->getName());

        StorageDriver::ensureStandaloneGarageSecret(Kubectl::fromPrefix($kubectl), $config, $namespace, $env);

        if (! $this->option('json')) {
            $this->line('  <fg=gray>Environment:</> <fg=cyan>'.$env.'</>  <fg=gray>·</> <fg=cyan>'.$namespace.'</>  <fg=gray>·</> <fg=cyan>app='.$app.'</>');
            $this->laraKubeNewLine();
        }

        $local = $this->parseDotenvVars((string) file_get_contents($envFile));
        $classifier = new EnvKeyClassifier($config, $env);
        $classified = $classifier->classifyAll($local);

        // .env.<env> is the one source of an environment's runtime settings (ADR 0041): its secrets go to
        // OpenBao (or the app Secret), everything else to the app's ConfigMap. The deploy workflow no
        // longer writes that ConfigMap, so nothing else replaces what is pushed here.
        $toPush = array_filter(
            $local,
            fn (string $value, string $key): bool => $classified[$key]->secret,
            ARRAY_FILTER_USE_BOTH,
        );
        $settings = array_diff_key($local, $toPush);

        // Plex/OpenBao owns these regardless of what the local file happens to
        // hold — a manually-added or stale DB_PASSWORD must never overwrite a
        // rotated credential. Excluded from $toPush, not just masked, per the
        // plan's precedence rule (secrets:push skips overwriting DB_PASSWORD).
        $plexManaged = array_values(array_filter(
            array_keys($toPush),
            fn (string $key): bool => $classified[$key]->managed && $classifier->isPlexManaged($key),
        ));
        $toPush = array_diff_key($toPush, array_flip($plexManaged));

        // Shared Commons credentials (the search key) have no OpenBao source of their own, so
        // the cluster's live value is pushed in place of the local copy; without it they never arrive.
        $fromCommons = $classifier->plexManagedKeys() === [] ? [] : array_intersect_key(
            (new PlexService($context))->sharedTenantSecrets(),
            array_flip($classifier->plexManagedKeys()),
        );
        $toPush = [...$toPush, ...$fromCommons];
        $plexManaged = array_values(array_diff($plexManaged, array_keys($fromCommons)));

        if (! $this->option('json')) {
            if ($fromCommons !== []) {
                $this->laraKubeInfo(implode(', ', array_keys($fromCommons)).' — read from the Plex Commons, not .env.'.$env.'.');
            }
            if ($plexManaged !== []) {
                $this->laraKubeWarn(implode(', ', $plexManaged).' — managed by Plex/OpenBao, excluded from push (the local value is never authoritative for these).');
            }
        }

        $missingFromCommons = array_values(array_diff(
            array_intersect(['MEILISEARCH_KEY'], $classifier->plexManagedKeys()),
            array_keys($fromCommons),
        ));
        if ($missingFromCommons !== [] && ! $this->option('json')) {
            $this->laraKubeWarn(implode(', ', $missingFromCommons).' — could not be read from the Plex Commons (plex-admin), so the app will not have them.');
        }

        if ($toPush === [] && $settings === []) {
            $ciSync = $this->syncHybridBuildEnvIfConfigured($config, $env);
            if ($ciSync !== null && $ciSync['pushed']) {
                if ($this->option('json')) {
                    $this->jsonOutput([
                        'success' => true,
                        'environment' => $env,
                        'namespace' => $namespace,
                        'backend' => $ciSync['platform'],
                        'secretName' => $ciSync['secretName'],
                        'pushed' => $ciSync['count'],
                        'keys' => $ciSync['keys'],
                        'ci' => $ciSync,
                        'next' => $this->completeNextStep(PushedEnvNextStep::rebuild($env), $env),
                    ]);
                } else {
                    $this->laraKubeInfo("Pushed {$ciSync['count']} build-time variable(s) from .env.{$env} to {$ciSync['platform']} secret '{$ciSync['secretName']}'.");
                    $this->reportNextStep($this->completeNextStep(PushedEnvNextStep::rebuild($env), $env));
                }

                return 0;
            }

            if ($this->option('json')) {
                $this->jsonOutput(['success' => true, 'pushed' => 0, 'keys' => [], 'message' => "No known secret keys found in '{$envFile}' — nothing to push."]);
            } else {
                $this->laraKubeWarn("No known secret keys found in '{$envFile}' — nothing to push.");
            }

            return 0;
        }

        app(CertificateMethod::class)->recordForProject(Kubectl::fromPrefix($kubectl), $namespace, $config?->getWebHosts($env) ?? []);

        $nextStep = new PushedEnvNextStep(
            Kubectl::fromPrefix($kubectl),
            $namespace,
            $this->resolveSecretName($namespace, $kubectl, $config),
            $this->resolveConfigMapName($namespace, $kubectl, $config),
        );

        if ($this->isOpenBaoBootstrapped($kubectl, $this->secretsNamespace())) {
            if ($settings !== []) {
                $configMap = $this->resolveConfigMapName($namespace, $kubectl, $config);
                if (! Kubectl::fromPrefix($kubectl)->putConfigMap($namespace, $configMap, $settings)->ok) {
                    $error = "Could not write the settings to ConfigMap '{$configMap}' in '{$namespace}'.";
                    $this->option('json')
                        ? $this->jsonOutput(['success' => false, 'error' => $error])
                        : $this->laraKubeError($error);

                    return 1;
                }
                if (! $this->option('json')) {
                    $this->laraKubeInfo('Wrote '.count($settings)." setting(s) to ConfigMap '{$configMap}' in '{$namespace}'.");
                }
            }

            $moved = $this->removeSettingsFromOpenBao($kubectl, $env, $app, array_keys($settings));

            if ($toPush === [] && $moved === 0) {
                $this->dropOldStorageLogin($kubectl, $namespace, $config, $env, $local);
                $next = $this->completeNextStep($nextStep->decide(), $env);
                $this->option('json')
                    ? $this->jsonOutput([
                        'success' => true,
                        'environment' => $env,
                        'namespace' => $namespace,
                        'backend' => 'configmap',
                        'pushed' => count($settings),
                        'keys' => array_keys($settings),
                        'next' => $next,
                    ])
                    : $this->reportNextStep($next);

                return 0;
            }

            return $this->pushToOpenBao($kubectl, $namespace, $env, $app, $toPush, $nextStep, $config, array_keys($settings));
        }

        if (! $this->option('json')) {
            $this->laraKubeInfo('OpenBao not detected on this cluster — writing directly to the cluster Secret.');
        }
        $this->syncRemoteEnv($config, $env, $context, $namespace);
        $this->dropOldStorageLogin($kubectl, $namespace, $config, $env, $local);
        $ciSync = $this->syncHybridBuildEnvIfConfigured($config, $env);
        $next = $this->completeNextStep($nextStep->decide(), $env, $ciSync);

        if ($this->option('json')) {
            $payload = [
                'success' => true,
                'environment' => $env,
                'namespace' => $namespace,
                'backend' => 'secret',
                'pushed' => count($toPush),
                'keys' => array_keys($toPush),
                'next' => $next,
            ];
            if ($ciSync !== null) {
                $payload['ci'] = $ciSync;
            }
            $this->jsonOutput($payload);
        } else {
            $targetSecret = $this->resolveSecretName($namespace, $kubectl, $config);
            $targetConfig = $this->resolveConfigMapName($namespace, $kubectl, $config);
            $this->laraKubeInfo("Pushed .env.{$env} to '{$targetSecret}'/'{$targetConfig}' in '{$namespace}'.");
            $this->reportHybridCiSync($ciSync);
            $this->reportNextStep($next);
        }

        return 0;
    }

    /**
     * @param  array<string, string>  $toPush
     * @param  list<string>  $settingKeys  the settings already written to the ConfigMap
     */
    protected function pushToOpenBao(string $kubectl, string $namespace, string $env, string $app, array $toPush, PushedEnvNextStep $nextStep, ?\App\Data\ConfigData $config = null, array $settingKeys = []): int
    {
        $targetSecret = $this->resolveSecretName($namespace, $kubectl, $config);
        $ok = true;
        $failed = [];
        $pushAction = function () use (&$ok, &$failed, $kubectl, $env, $app, $toPush): void {
            foreach ($toPush as $key => $value) {
                // Each write opens its own port-forward, which now and then isn't ready in time: one retry.
                if (! $this->pushClusterSecret($kubectl, "{$app}/{$key}", $value, $env)
                    && ! $this->pushClusterSecret($kubectl, "{$app}/{$key}", $value, $env)) {
                    $ok = false;
                    $failed[$key] = $this->lastSecretsBackendError ?? 'OpenBao refused the write';
                }
            }
        };

        if ($this->option('json')) {
            $pushAction();
        } else {
            $this->withSpin('Pushing '.count($toPush)." secret key(s) to OpenBao ({$app}/{$env})...", $pushAction);
        }

        if (! $ok) {
            $written = count($toPush) - count($failed);
            if ($this->option('json')) {
                $this->jsonOutput(['success' => false, 'error' => count($failed).' key(s) failed to write to OpenBao.', 'failed' => $failed, 'written' => $written]);
            } else {
                $this->laraKubeError(count($failed).' of '.count($toPush)." key(s) failed to write to OpenBao ({$written} written). Push again to retry; writes are safe to repeat.");
                foreach ($failed as $key => $reason) {
                    $this->line("  <fg=red>{$key}</>: {$reason}");
                }
            }

            return 1;
        }

        $syncAction = function () use (&$ok, $kubectl, $namespace, $env, $app, $targetSecret): void {
            $ok = $this->syncClusterSecretToNamespace($kubectl, $namespace, $targetSecret, $env, prefix: $app);
        };

        if ($this->option('json')) {
            $syncAction();
        } else {
            $this->withSpin("Syncing '{$targetSecret}' in '{$namespace}' from OpenBao...", $syncAction);
        }

        if (! $ok) {
            if ($this->option('json')) {
                $this->jsonOutput(['success' => false, 'error' => "Could not sync '{$targetSecret}' into '{$namespace}' from OpenBao."]);
            } else {
                $this->laraKubeError("Could not sync '{$targetSecret}' into '{$namespace}' from OpenBao.");
            }

            return 1;
        }

        if ($config !== null) {
            $this->dropOldStorageLogin($kubectl, $namespace, $config, $env, $toPush + array_flip($settingKeys));
        }

        $ciSync = $config !== null ? $this->syncHybridBuildEnvIfConfigured($config, $env) : null;
        $next = $this->completeNextStep($nextStep->decide(), $env, $ciSync);

        if ($this->option('json')) {
            $payload = [
                'success' => true,
                'environment' => $env,
                'namespace' => $namespace,
                'backend' => 'openbao',
                'pushed' => count($toPush),
                'keys' => array_keys($toPush),
                'next' => $next,
            ];
            if ($ciSync !== null) {
                $payload['ci'] = $ciSync;
            }
            $this->jsonOutput($payload);
        } else {
            $this->laraKubeInfo('Pushed '.count($toPush)." key(s) to OpenBao and synced '{$targetSecret}' in '{$namespace}'.");
            $this->reportHybridCiSync($ciSync);
            $this->reportNextStep($next);
        }

        return 0;
    }

    /**
     * Best-effort sync of build-time prefix vars (VITE_*, NEXT_PUBLIC_*, PUBLIC_*)
     * to CI ({ENV}_BUILD_ENV) when a workflow exists for this environment.
     *
     * @return array{pushed: bool, platform: string, secretName: string, count: int, keys: list<string>, error: ?string}|null
     */
    protected function syncHybridBuildEnvIfConfigured(\App\Data\ConfigData $config, string $env): ?array
    {
        $path = $config->getPath();
        if ($env === 'local' || ! $path || ! $this->hasConfiguredCiWorkflow($path, $env)) {
            return null;
        }

        if ($this->buildEnvPayload($config, $env, $path) === '') {
            return null;
        }

        return $this->pushBuildEnvToCi($config, $env, $path);
    }

    /**
     * @param  array{pushed: bool, platform: string, secretName: string, count: int, keys: list<string>, error: ?string}|null  $ciSync
     */
    protected function reportHybridCiSync(?array $ciSync): void
    {
        if ($ciSync === null) {
            return;
        }

        if ($ciSync['pushed']) {
            $this->laraKubeInfo("Synced {$ciSync['count']} build-time variable(s) to {$ciSync['platform']} secret '{$ciSync['secretName']}'.");
        } elseif ($ciSync['error']) {
            $this->laraKubeWarn("Cluster push succeeded, but CI build env sync skipped: {$ciSync['error']}");
        }
    }

    /**
     * An app whose files are in an outside bucket gets that bucket's key from its own settings. Pods load
     * the shared storage's login last, so left behind it would replace the key that was just pushed.
     *
     * @param  array<string, mixed>  $pushed
     */
    private function dropOldStorageLogin(string $kubectl, string $namespace, \App\Data\ConfigData $config, string $env, array $pushed): void
    {
        if ($config->storesFilesOutside($env) && isset($pushed['AWS_ACCESS_KEY_ID'], $pushed['AWS_SECRET_ACCESS_KEY'])) {
            Kubectl::fromPrefix($kubectl)->raw(['delete', 'secret', StorageLogin::DELIVERY_SECRET, '-n', $namespace, '--ignore-not-found']);
        }
    }

    /**
     * Adds what the command alone knows: the restart command, and that build-time values wait for a build.
     *
     * @param  array{action: string, message: string, workloads: list<string>}  $next
     * @param  array{pushed: bool, platform: string, secretName: string, count: int, keys: list<string>, error: ?string}|null  $ciSync
     * @return array{action: string, message: string, workloads: list<string>, command: ?string}
     */
    private function completeNextStep(array $next, string $env, ?array $ciSync = null): array
    {
        if ($ciSync !== null && $ciSync['pushed']) {
            $next['message'] .= ' Changes to build-time values show after the next build and deploy.';
        }

        // `restart` reads the environment's own cluster, so it can't be offered for another --context.
        $next['command'] = $next['action'] === PushedEnvNextStep::RESTART && ! $this->option('context')
            ? "larakube restart {$env}"
            : null;

        return $next;
    }

    /** @param  array{action: string, message: string, workloads: list<string>, command: ?string}  $next */
    private function reportNextStep(array $next): void
    {
        $message = "Next: {$next['message']}";
        $next['action'] === PushedEnvNextStep::RESTART ? $this->laraKubeWarn($message) : $this->laraKubeInfo($message);

        if ($next['command'] !== null) {
            $this->line("  <fg=gray>Run</> <fg=yellow>{$next['command']}</>");
        }
    }

    /**
     * Settings now pushed to the ConfigMap that an earlier push stored in OpenBao: deleted there, so the
     * app Secret (synced from OpenBao, and read after the ConfigMap) stops overriding them with an old
     * value. Returns how many were removed.
     *
     * @param  list<string>  $settingKeys
     */
    private function removeSettingsFromOpenBao(string $kubectl, string $env, string $app, array $settingKeys): int
    {
        $token = $this->readOpenBaoBootstrapSecret($kubectl, $this->secretsNamespace(), 'root-token');
        if ($token === null || $settingKeys === []) {
            return 0;
        }

        $listed = $this->openBaoApi($kubectl, 'GET', "/v1/secret/metadata/{$env}/{$app}?list=true", null, $token)['data']['keys'] ?? [];
        $stale = array_values(array_intersect($settingKeys, is_array($listed) ? $listed : []));
        foreach ($stale as $key) {
            $this->openBaoApi($kubectl, 'DELETE', "/v1/secret/metadata/{$env}/{$app}/{$key}", null, $token);
        }

        if ($stale !== [] && ! $this->option('json')) {
            $this->laraKubeInfo('Moved '.count($stale).' setting(s) that are not secret out of OpenBao and into the ConfigMap.');
        }

        return count($stale);
    }
}
