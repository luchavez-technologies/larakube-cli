<?php

namespace App\Traits;

use App\Data\CloudData;
use App\Data\ConfigData;
use App\Enums\AppFramework;
use App\Enums\LaravelFeature;
use App\Enums\RegistryProvider;
use App\Enums\StorageDriver;
use App\Services\CertificateMethod;
use App\Services\Kubectl;
use App\Services\Project\ProjectBrowser;
use App\Support\EnvKeyClassifier;
use App\Support\SshKeyPath;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Throwable;

/**
 * Deploy a project to a remote VPS WITHOUT a container registry: build the image
 * locally, stream it into the node's k3s containerd over SSH (`docker save | ssh
 * … k3s ctr images import`), then apply manifests against the environment's OWN
 * kube-context (never the global current-context, so local dev on another context
 * is undisturbed).
 *
 * The command-builders are pure (no I/O) so they're unit-testable; the
 * orchestration runs them.
 */
trait InteractsWithRemoteDeploy
{
    use DeploysMonitoringExporters, InteractsWithGitForge, InteractsWithKustomize, ReadsEnvSources, ResolvesContainerRuntime, StreamsProcessOutput;
    use EnsuresNamespace;
    use InteractsWithScopedRbac, ResolvesEnvironmentContext;

    /** The kube-context cloud:init creates for a host. Pure. */
    public function remoteContextName(string $ip): string
    {
        return 'larakube-'.$ip;
    }

    /**
     * SSH base command for a host (no remote command appended yet). Pure,
     * except that a Windows key path seen from inside the larakube-ubuntu
     * distro is made usable there (SshKeyPath::forThisSide()).
     */
    public function sshBaseCommand(string $user, string $ip, int $port, string $key): string
    {
        return 'ssh -o StrictHostKeyChecking=no -i '.escapeshellarg(SshKeyPath::forThisSide($key)).' -p '.$port.' '.escapeshellarg($user.'@'.$ip);
    }

    /**
     * Build the production image for the NODE's architecture. The dev Mac is
     * often arm64 while the droplet is amd64, so we cross-build with buildx and
     * `--load` it into the local docker so `docker save` can stream it. The
     * platform is resolved from the target node (see resolveDeployPlatform), so
     * an arm64 Pi gets a native arm64 build instead of an unrunnable amd64 one.
     * When $dotenvPath is provided it is mounted as a BuildKit secret (id=dotenv)
     * so VITE_* vars reach Vite without being baked into any image layer. Pure.
     */
    public function buildProductionImageCommand(string $image, string $dockerfile, string $path, string $platform = 'linux/amd64', string $dotenvPath = '', string $target = '--target deploy '): string
    {
        return $this->buildImageCommand($image, $dockerfile, $path, $platform, $dotenvPath, $target);
    }

    public function runPreDeploymentSteps(ConfigData $config): bool
    {
        // Nothing to prepare: a static site has no composer, no artisan, and its
        // npm install happens inside the image build (see Dockerfile.static).
        if ($config->framework?->isStaticSpa()) {
            return true;
        }

        $this->laraKubeInfo('Running Pre-Deployment Build Steps...');

        $hasLocalPod = $this->hasRunningLocalWebPod($config);
        $bin = escapeshellarg($_SERVER['argv'][0] ?? 'larakube');
        $pm = $config->getPackageManager()->value;

        // 1. Composer install
        $this->line('  <fg=gray>📦 composer install</>');
        if ($hasLocalPod) {
            $composerCmd = "$bin composer install --optimize-autoloader --no-interaction --no-progress";
            $code = $this->runStreaming($composerCmd);
        } else {
            $code = $this->runComposerWithoutPod($config);
        }

        if ($code !== 0) {
            $this->laraKubeError('Composer install failed. Please verify dependencies or start your local container runtime.');

            return false;
        }

        // Bedrock has no package.json and no artisan: composer install is its whole build.
        if ($config->framework === AppFramework::WORDPRESS) {
            $this->newLine();

            return true;
        }

        // 2. Node install (needed so node_modules exist for the Docker COPY context)
        $this->line("  <fg=gray>🛠  {$pm} install</>");
        if ($hasLocalPod) {
            $installCmd = $config->getPackageManager()->installCommand();
            $installCmdStr = preg_replace('/^([a-z]+)\b/', "$bin $1", $installCmd);
            $code = $this->runStreaming($installCmdStr);
            if ($code !== 0) {
                $this->laraKubeError('Node dependencies install failed.');

                return false;
            }
        } else {
            $code = $this->runNodeWithoutPod($config);
            if ($code !== 0) {
                $this->laraKubeError('Node dependencies install failed.');

                return false;
            }
        }

        // 3. Wayfinder — generates TypeScript route types that Vite needs before
        //    npm run build.
        if ($config->usesWayfinder()) {
            $this->line('  <fg=gray>🏎  wayfinder:generate</>');
            if ($hasLocalPod) {
                $code = $this->runStreaming("$bin php artisan wayfinder:generate --with-form");
            } else {
                $code = $this->runArtisanWithoutPod($config, 'wayfinder:generate --with-form');
            }

            if ($code !== 0) {
                $this->laraKubeError('Wayfinder generation failed.');

                return false;
            }
        }

        // 4. npm run build is intentionally skipped here. The `assets` Docker
        //    stage runs it with the correct per-environment VITE_* build-args
        //    (passed via --build-arg), so the right hostnames are always baked
        //    and the developer's local public/build/ is left untouched.
        $this->line("  <fg=gray>💎 {$pm} run build → deferred to Docker assets stage</>");

        $this->newLine();

        return true;
    }

    public function hasRunningLocalWebPod(ConfigData $config): bool
    {
        try {
            $namespace = $config->getName().'-local';
            $kubectl = $this->environmentKubectl($config, 'local');

            $result = Process::run("{$kubectl} get pods -n {$namespace} -l app=web --field-selector=status.phase=Running --request-timeout=2s -o jsonpath='{.items[0].metadata.name}'");

            return $result->successful() && trim($result->output()) !== '';
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Collect VITE_* key-value pairs for a given environment from the project
     * config. Used by createDotenvBuildSecret to augment the .env file that is
     * mounted into the Docker assets stage, ensuring the correct hostnames are
     * baked into the JS bundle without touching the host's .env files.
     *
     * @return array<string, string>
     */
    public function collectViteBuildArgs(ConfigData $config, string $environment, ?string $reverbAppKey = null): array
    {
        $webHost = $config->getWebHost($environment);
        if (empty($webHost)) {
            return [];
        }

        $appUrl = 'https://'.$webHost;
        $args = [
            'VITE_APP_URL' => $appUrl,
            'VITE_ASSET_URL' => $appUrl,
        ];

        $reverbHost = $config->getHost($environment, 'reverb');
        if ($reverbHost && $config->hasFeature(LaravelFeature::REVERB, $environment)) {
            $args['VITE_REVERB_HOST'] = $reverbHost;
            $args['VITE_REVERB_PORT'] = '443';
            $args['VITE_REVERB_SCHEME'] = 'https';
            if ($reverbAppKey !== null && $reverbAppKey !== '') {
                $args['VITE_REVERB_APP_KEY'] = $reverbAppKey;
            }
        }

        return $args;
    }

    /**
     * Stream a local image into the remote node's k3s containerd. `k3s ctr`
     * needs root, hence sudo (the larakube user must have passwordless sudo for
     * it — set up by cloud:init). Pure.
     */
    public function sideloadOverSshCommand(string $image, string $sshBase): string
    {
        return $this->saveImageCommand($image).' | '.$sshBase.' '.escapeshellarg('sudo k3s ctr images import -');
    }

    /**
     * `kustomize build | sed image-rewrite | kubectl apply`, the apply against the
     * env's context. Mirrors what the GHA workflow does, but for the sideloaded
     * local tag instead of a registry image. The build half uses the resolved
     * kustomize (standalone when the host's embedded one is too old for `patches:`,
     * e.g. k3s/WSL) — it renders locally, so it needs no context.
     */
    public function applyWithImageRewriteCommand(string $context, string $overlayPath, string $fromImage, string $toImage): string
    {
        return $this->kustomizeBuildCommand($overlayPath)
            .' | sed '.escapeshellarg('s|image: '.$fromImage.'|image: '.$toImage.'|g')
            .' | '.Kubectl::forContext($context)->prefix().' apply -f -';
    }

    /**
     * Same build|sed|apply, but the apply is driven by a standalone (scoped)
     * kubeconfig file instead of a named admin context — used for the dogfooded
     * deploy where the namespace-locked `deployer` token does the apply. The build
     * half renders locally via the resolved kustomize, so it carries no kubeconfig.
     */
    public function applyWithImageRewriteUsingKubeconfig(string $kubeconfigPath, string $overlayPath, string $fromImage, string $toImage, string $certResolver = CertificateMethod::DEFAULT): string
    {
        $kc = Kubectl::forKubeconfig($kubeconfigPath)->prefix();

        return $this->kustomizeBuildCommand($overlayPath)
            .' | sed '.escapeshellarg('s|image: '.$fromImage.'|image: '.$toImage.'|g')
            .($certResolver === CertificateMethod::DEFAULT ? '' : ' | sed '.escapeshellarg(CertificateMethod::rewriteRule($certResolver)))
            .' | '.$this->dropNamespaceDocCommand()
            .' | '.$kc.' apply -f -';
    }

    /**
     * An awk filter that drops any `kind: Namespace` document from a multi-doc
     * YAML stream. The cluster-scoped Namespace is created by admin before the
     * scoped apply; the namespaced `deployer` Role can't get/apply it, so it must
     * not reach the scoped `kubectl apply`. Everything else in the overlay is
     * namespaced and applies fine. Pure.
     */
    public function dropNamespaceDocCommand(): string
    {
        return 'awk '.escapeshellarg(
            'function flush(){if(!drop&&doc!=""){printf "%s",doc} doc="";drop=0}'
            .' /^---[ \t\r]*$/{flush();print;next}'
            .' {doc=doc $0 "\n"; if($0 ~ /^kind:[ \t]+Namespace[ \t\r]*$/)drop=1}'
            .' END{flush()}',
        );
    }

    /**
     * A unique, rollout-triggering image tag. ALWAYS includes the timestamp so
     * each deploy gets a fresh tag — otherwise a manual deploy of UNCOMMITTED
     * changes (e.g. after `larakube add horizon`) would reuse the last commit's
     * SHA tag, and the cluster (imagePullPolicy: IfNotPresent) would run the stale
     * cached image. The SHA is kept as a prefix for traceability. Pure.
     */
    public function formatImageTag(?string $gitSha, int $timestamp): string
    {
        $sha = $gitSha !== null ? trim($gitSha) : '';

        return $sha !== '' ? $sha.'-'.$timestamp : 'build-'.$timestamp;
    }

    /**
     * Split .env lines into ConfigMap (public) and Secret values. A key is a
     * secret if it's a known blueprint secret or looks like one
     * (PASSWORD/SECRET/KEY/TOKEN). Pure.
     *
     * @param  array<int, string>  $lines
     * @param  array<int, string>  $knownSecrets
     * @return array{public: array<string, string>, secret: array<string, string>}
     */
    public function splitEnvForK8s(array $lines, array $knownSecrets): array
    {
        $public = [];
        $secret = [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            if ($key === '') {
                continue;
            }

            $isSecret = EnvKeyClassifier::isSecretByName($key, $knownSecrets)
                || EnvKeyClassifier::hasEmbeddedCredentials($value);

            if ($isSecret) {
                $secret[$key] = $value;
            } else {
                $public[$key] = $value;
            }
        }

        return ['public' => $public, 'secret' => $secret];
    }

    /**
     * Build a registry image reference command (build + push). Pure.
     * Cross-compiles for the resolved target platform (the cluster nodes' arch
     * for a managed context; defaults to linux/amd64), then pushes to registry.
     * When $dotenvPath is provided it is mounted as a BuildKit secret (id=dotenv).
     */
    public function buildAndPushImageCommand(string $registryImage, string $dockerfile, string $path, string $platform = 'linux/amd64', string $dotenvPath = '', string $target = '--target deploy ', string $digestFile = ''): string
    {
        // Podman has no `buildx`/`--push`: build to local storage (via the shared
        // builder), then a separate `podman push`. `--digestfile` writes the
        // registry-assigned manifest digest so the deploy can pin repo@sha256
        // (parity with Docker's `buildx imagetools`) — see resolvePushedDigest().
        if ($this->runtimeIsPodman()) {
            $push = 'podman push'
                .($digestFile !== '' ? ' --digestfile '.escapeshellarg($digestFile) : '')
                .' '.escapeshellarg($registryImage);

            return $this->buildImageCommand($registryImage, $dockerfile, $path, $platform, $dotenvPath, $target)
                .' && '.$push;
        }

        $secret = $dotenvPath !== '' ? '--secret id=dotenv,src='.escapeshellarg($dotenvPath).' ' : '';

        return 'docker buildx build --platform '.$platform.' '.$target
            .'-t '.escapeshellarg($registryImage).' -f '.escapeshellarg($dockerfile).' '
            .$secret
            .escapeshellarg($path).' --push';
    }

    /**
     * Create a temporary .env file for the Docker assets stage BuildKit secret.
     * Reads the project's .env.{environment} (APP_KEY and all runtime vars), then
     * appends the VITE_* values derived from the project config so they are baked
     * into the JS bundle. Holds real secrets, so the containing directory is
     * 0700 (owner-only). The caller is responsible for deleting it (use a
     * try/finally block calling ->delete()).
     */
    public function createDotenvBuildSecret(ConfigData $config, string $environment, ?string $reverbAppKey = null): TemporaryDirectory
    {
        $envPath = $config->getPath().'/.env.'.$environment;
        $content = file_exists($envPath) ? (string) file_get_contents($envPath) : '';

        $viteVars = $this->collectViteBuildArgs($config, $environment, $reverbAppKey);
        foreach ($viteVars as $key => $value) {
            $content .= "\n{$key}={$value}";
        }

        $temporaryDirectory = (new TemporaryDirectory)->permission(0700)->deleteWhenDestroyed()->create();
        file_put_contents($temporaryDirectory->path().'/dotenv-build-secret', $content);

        return $temporaryDirectory;
    }

    /**
     * Map a raw architecture token — from `uname -m`, a kubectl nodeInfo
     * architecture, or a user's `cloud.arch` override — to a docker `--platform`
     * value. Returns null for anything unrecognised so callers can fall back.
     * Allowlist by design: only known platforms ever reach the build command,
     * so the resolved string is safe to interpolate unescaped. Pure.
     */
    public function normalizeArch(?string $raw): ?string
    {
        return match (strtolower(trim((string) $raw))) {
            'amd64', 'x86_64', 'x64', 'linux/amd64' => 'linux/amd64',
            'arm64', 'aarch64', 'linux/arm64' => 'linux/arm64',
            'armv7l', 'armhf', 'arm', 'linux/arm/v7' => 'linux/arm/v7',
            default => null,
        };
    }

    /** Log in to a registry with the active runtime (`podman`/`docker login`). Pure. */
    public function dockerLoginCommand(string $registryHost, string $username, string $password): string
    {
        return $this->loginCommand($registryHost, $username, $password);
    }

    protected function hasHostCommand(string $command): bool
    {
        return Process::run('which '.escapeshellarg($command))->successful();
    }

    protected function runComposerWithoutPod(ConfigData $config): int
    {
        $path = getcwd();
        $runtime = $this->containerRuntime();

        // 1. Try container runtime (Docker / Podman) with the project's base PHP image
        if ($runtime && Process::run("{$runtime} info")->successful()) {
            $image = $config->getPhpImage(true);
            $cmd = "{$runtime} run --rm -v "
                .escapeshellarg("{$path}:/var/www/html")
                .' -w /var/www/html'
                .' -e COMPOSER_ALLOW_SUPERUSER=1'
                .' -e COMPOSER_CACHE_DIR=/dev/null'
                .' -e COMPOSER_IGNORE_PLATFORM_REQS=1'
                .' -e SHOW_WELCOME_MESSAGE=false '
                .escapeshellarg($image)
                .' composer install --optimize-autoloader --no-interaction --no-progress';

            $code = $this->runStreaming($cmd);
            if ($code === 0) {
                return 0;
            }
        }

        // 2. Try host composer if available
        if ($this->hasHostCommand('composer')) {
            $code = $this->runStreaming('composer install --optimize-autoloader --no-interaction --no-progress');
            if ($code === 0) {
                return 0;
            }
        }

        // 3. Fallback: if vendor/autoload.php already exists on disk, we can proceed
        if (file_exists("{$path}/vendor/autoload.php")) {
            $this->laraKubeWarn('Could not run composer install in container or host, but vendor/autoload.php exists. Proceeding with existing dependencies.');

            return 0;
        }

        return 1;
    }

    protected function runNodeWithoutPod(ConfigData $config): int
    {
        $path = getcwd();
        $pm = $config->getPackageManager()->value;

        // 1. If host package manager (npm/yarn/pnpm/bun) is available, use it
        if ($this->hasHostCommand($pm)) {
            return $this->runStreaming($config->getPackageManager()->installCommand());
        }

        // 2. If node_modules already exists on the host, we can safely proceed
        // (the Dockerfile assets stage runs its own clean `npm ci && npm run build` inside Docker)
        if (file_exists("{$path}/node_modules")) {
            $this->line('  <fg=gray>   ↳ Using existing node_modules (Docker assets stage builds clean)</>');

            return 0;
        }

        // 3. Try container runtime (Docker / Podman) with node image
        $runtime = $this->containerRuntime();
        if ($runtime && Process::run("{$runtime} info")->successful()) {
            $installCmd = $config->getPackageManager()->installCommand();
            $cmd = "{$runtime} run --rm -v "
                .escapeshellarg("{$path}:/app")
                .' -w /app node:22-alpine '
                .'sh -c '.escapeshellarg($installCmd);

            $code = $this->runStreaming($cmd);
            if ($code === 0) {
                return 0;
            }
        }

        // 4. If nothing else, defer to Docker assets stage
        $this->line('  <fg=gray>   ↳ Deferred to Docker assets stage</>');

        return 0;
    }

    protected function runArtisanWithoutPod(ConfigData $config, string $artisanCommand): int
    {
        $path = getcwd();
        $runtime = $this->containerRuntime();

        // 1. Try container runtime (Docker / Podman) with project's base PHP image
        if ($runtime && Process::run("{$runtime} info")->successful()) {
            $image = $config->getPhpImage(true);
            $cmd = "{$runtime} run --rm -v "
                .escapeshellarg("{$path}:/var/www/html")
                .' -w /var/www/html'
                .' -e COMPOSER_ALLOW_SUPERUSER=1'
                .' -e COMPOSER_CACHE_DIR=/dev/null'
                .' -e SHOW_WELCOME_MESSAGE=false '
                .escapeshellarg($image)
                ." php artisan {$artisanCommand}";

            $code = $this->runStreaming($cmd);
            if ($code === 0) {
                return 0;
            }
        }

        // 2. Try host php if available
        if ($this->hasHostCommand('php')) {
            $code = $this->runStreaming("php artisan {$artisanCommand}");
            if ($code === 0) {
                return 0;
            }
        }

        // 3. If Wayfinder generated files already exist in resources/js/
        if (file_exists("{$path}/resources/js/routes") || file_exists("{$path}/resources/js/actions")) {
            $this->laraKubeWarn('Could not run artisan in container or host, but generated Wayfinder routes exist. Proceeding.');

            return 0;
        }

        return 1;
    }

    /**
     * Executes necessary local commands (composer install, wayfinder) before
     * building the docker image. `npm run build` is intentionally NOT run here —
     * the `assets` Docker stage handles it with the correct VITE_* values sourced
     * from the mounted .env secret, keeping the host's public/build/ untouched.
     */
    /**
     * Which Dockerfile builds this project's image.
     *
     * A static site builds its bundle in Node and serves it from Caddy, so it
     * has no PHP image and no `deploy` stage to target.
     */
    protected function dockerfileFor(ConfigData $config, string $path): string
    {
        return "{$path}/".($config->framework ?? AppFramework::LARAVEL)->dockerfile();
    }

    protected function buildTargetFor(ConfigData $config): string
    {
        $target = ($config->framework ?? AppFramework::LARAVEL)->buildTarget();

        return $target === null ? '' : "--target {$target} ";
    }

    /** Resolve the rollout-triggering image tag for a project. */
    protected function resolveImageTag(string $path): string
    {
        $sha = trim(Process::run('git -C '.escapeshellarg($path).' rev-parse --short HEAD')->output());

        return $this->formatImageTag($sha !== '' ? $sha : null, time());
    }

    /** Is the env's context present and reachable (without touching the global one)? */
    protected function remoteContextReachable(string $context): bool
    {
        return Process::run(Kubectl::forContext($context)->prefix().' cluster-info --request-timeout=5s')->successful();
    }

    /**
     * Detect the target node's docker platform over SSH (`uname -m`). Used by the
     * VPS/sideload path, where we already SSH into the single node. Returns null
     * if SSH fails or the arch is unrecognised, so the caller can fall back.
     */
    protected function detectNodePlatformOverSsh(string $sshBase): ?string
    {
        $raw = trim(Process::run($sshBase.' '.escapeshellarg('uname -m'))->output());

        return $this->normalizeArch($raw);
    }

    /**
     * Detect the target platform from a managed cluster's NODES via kubectl —
     * the registry path has no SSH. Reads each node's reported architecture and
     * only returns a platform when they AGREE (a mixed-arch pool is ambiguous →
     * null, so we fall back to the safe default rather than guessing). Returns
     * null on any failure too.
     */
    protected function detectNodePlatformViaKubectl(string $context): ?string
    {
        $raw = trim(Process::run(
            Kubectl::forContext($context)->prefix()
            .' get nodes -o '.escapeshellarg('jsonpath={.items[*].status.nodeInfo.architecture}'),
        )->output());
        if ($raw === '') {
            return null;
        }

        $platforms = array_unique(array_filter(array_map(
            fn (string $a): ?string => $this->normalizeArch($a),
            preg_split('/\s+/', $raw) ?: [],
        )));

        return count($platforms) === 1 ? (string) reset($platforms) : null;
    }

    /**
     * Resolve the docker `--platform` for a deploy. Precedence:
     *   1. an explicit `cloud.arch` override (skips detection),
     *   2. detection — SSH `uname -m` when $sshBase is given (VPS/sideload),
     *      else the managed cluster's node arch via kubectl,
     *   3. linux/amd64 (the historical default) when nothing resolves.
     * Emits one line so the chosen platform + source is never a mystery.
     */
    protected function resolveDeployPlatform(?CloudData $cloud, string $context, ?string $sshBase): string
    {
        if ($cloud && $cloud->arch) {
            $override = $this->normalizeArch($cloud->arch);
            if ($override !== null) {
                $this->line("  <fg=gray>Target arch:</> <fg=cyan>{$override}</> <fg=gray>(cloud.arch override)</>");

                return $override;
            }
            $this->laraKubeWarn("Unrecognised cloud.arch '{$cloud->arch}' — ignoring and auto-detecting.");
        }

        $detected = $sshBase !== null
            ? $this->detectNodePlatformOverSsh($sshBase)
            : $this->detectNodePlatformViaKubectl($context);

        if ($detected !== null) {
            $source = $sshBase !== null ? 'SSH uname' : 'cluster nodes';
            $this->line("  <fg=gray>Target arch:</> <fg=cyan>{$detected}</> <fg=gray>(detected via {$source})</>");

            return $detected;
        }

        $this->line('  <fg=gray>Target arch:</> <fg=cyan>linux/amd64</> <fg=gray>(default — detection unavailable)</>');

        return 'linux/amd64';
    }

    /**
     * Deploy a project to its remote VPS via SSH-sideload, targeting the env's
     * own kube-context. Returns a command exit code.
     */
    protected function deployViaSshSideload(ConfigData $config, string $environment): int
    {
        $cloud = $config->getCloud($environment);

        if (! $cloud || ! $cloud->ip) {
            $this->laraKubeError("No cloud connection configured for '{$environment}'. Run `larakube cloud:init` first.");

            return 1;
        }

        $context = $this->remoteContextName($cloud->ip);
        $name = $config->getName();
        $path = $config->getPath();
        $namespace = $config->getNamespace($environment);

        $this->line("  <fg=gray>Target:</> <fg=cyan>{$context}</>  <fg=gray>namespace:</> <fg=cyan>{$namespace}</>");

        if (! $this->remoteContextReachable($context)) {
            $this->laraKubeError("Context '{$context}' is missing or unreachable. Re-run `larakube cloud:init`.");

            return 1;
        }

        $tag = $this->resolveImageTag($path);
        $image = "{$name}:{$tag}";
        $dockerfile = $this->dockerfileFor($config, $path);
        $ssh = $this->sshBaseCommand($cloud->user, $cloud->ip, $cloud->port, $cloud->key);

        // Pre-flight check: verify SSH access early (before spending minutes building the image).
        if (! $this->testSshConnection($cloud->user, $cloud->ip, $cloud->port, $cloud->key)) {
            $resolved = $this->resolveSshDetails($cloud->ip, $context);
            if ($resolved && $resolved['key'] !== $cloud->key && $this->testSshConnection($cloud->user, $cloud->ip, $cloud->port, $resolved['key'])) {
                $this->laraKubeInfo("Self-healing SSH key: updated .larakube.local.json to use {$resolved['key']} (resolved from ~/.ssh/config).");
                $data = $config->toArray();
                $data['environments'][$environment]['cloud']['key'] = $resolved['key'];
                ConfigData::from($data)->saveToFile($path);
                $config = $this->getProjectConfigObject($path);
                $cloud = $config->getCloud($environment);
                if (! $cloud) {
                    $this->laraKubeError("Failed to reload cloud config for '{$environment}'.");

                    return 1;
                }
                $ssh = $this->sshBaseCommand($cloud->user, $cloud->ip, $cloud->port, $cloud->key);
            } else {
                $this->laraKubeError("SSH connection to {$cloud->user}@{$cloud->ip} failed with key {$cloud->key}. Check SSH access and public keys before deploying.");

                return 1;
            }
        }

        if (! $this->runPreDeploymentSteps($config)) {
            return 1;
        }

        // 1. Build the production image for the node's architecture (resolved
        //    over SSH, so an arm64 node gets a native arm64 build).
        $platform = $this->resolveDeployPlatform($cloud, $context, $ssh);
        $dotenvTemporaryDirectory = $this->createDotenvBuildSecret($config, $environment);
        $dotenvPath = $dotenvTemporaryDirectory->path().'/dotenv-build-secret';
        $this->laraKubeInfo("Building production image '{$image}' ({$platform})...");
        try {
            $code = $this->runStreaming($this->buildProductionImageCommand($image, $dockerfile, $path, $platform, $dotenvPath, $this->buildTargetFor($config)));
        } finally {
            $dotenvTemporaryDirectory->delete();
        }
        if ($code !== 0) {
            $this->laraKubeError('Image build failed.');

            return 1;
        }

        // 2. SSH-sideload it into the remote node's k3s containerd (no registry).
        $this->laraKubeInfo('Sideloading the image into the remote cluster...');
        $code = $this->runStreaming($this->sideloadOverSshCommand($image, $ssh));
        if ($code !== 0) {
            $this->laraKubeError('Image sideload failed — check SSH access and passwordless sudo for `k3s` on the host.');

            return 1;
        }

        // 3. Namespace — ADMIN only (cluster-scoped; the scoped SA can't create it).
        $kubectl = Kubectl::forContext($context)->prefix();
        $ns = escapeshellarg($namespace);
        $this->ensureNamespace($kubectl, $namespace);

        // 4-5. env-sync + apply + rollout THROUGH a namespace-scoped credential.
        $result = $this->applyScopedDeploy($config, $environment, $context, $namespace, "{$name}:{$environment}-latest", $image);

        if ($result === 0) {
            $this->ensureMonitoringExporters($config, $namespace, $kubectl);
        }

        return $result;
    }

    /**
     * Deploy a project to a remote cluster via container registry push, targeting the
     * env's own kube-context. Returns a command exit code.
     */
    protected function deployViaRegistry(ConfigData $config, string $environment): int
    {
        $registry = $config->getRegistry($environment);
        if (! $registry) {
            $this->laraKubeError("No registry configured for '{$environment}'.");

            return 1;
        }

        // VPS (larakube-<ip>) OR managed (cloud.context) — resolved one way.
        $context = $this->environmentContextOrCurrent($config, $environment);
        if (! $context) {
            $this->laraKubeError("No cluster context for '{$environment}'. Run `cloud:configure` or `cloud:init` first.");

            return 1;
        }

        $name = $config->getName();
        $path = $config->getPath();
        $namespace = $config->getNamespace($environment);
        $tag = $this->resolveImageTag($path);
        $registryImage = $registry->getFullImageReference($tag);

        $this->line("  <fg=gray>Target:</> <fg=cyan>{$context}</>  <fg=gray>namespace:</> <fg=cyan>{$namespace}</>");
        $this->line('  <fg=gray>Registry:</> <fg=cyan>'.$registry->getRegistryHost().'</>');

        if (! $this->remoteContextReachable($context)) {
            $this->laraKubeError("Context '{$context}' is missing or unreachable.");

            return 1;
        }

        $dockerfile = $this->dockerfileFor($config, $path);

        // 1. Verify Docker login to registry.
        // For now, assume credentials are in environment or docker config.
        // In future, we could prompt for credentials.
        $this->laraKubeInfo('Verifying registry credentials...');
        // Try a simple docker info to check if already logged in. If not, the push will fail with clear error.

        if (! $this->runPreDeploymentSteps($config)) {
            return 1;
        }

        // 2. Build and push the production image to registry, for the cluster's
        //    node architecture (no SSH here — read it from the nodes via kubectl).
        $platform = $this->resolveDeployPlatform($config->getCloud($environment), $context, null);
        $dotenvTemporaryDirectory = $this->createDotenvBuildSecret($config, $environment);
        $dotenvPath = $dotenvTemporaryDirectory->path().'/dotenv-build-secret';
        // Podman writes the pushed manifest digest here (Docker resolves it via
        // buildx imagetools instead); read back below to pin repo@sha256.
        $digestTemporaryDirectory = (new TemporaryDirectory)->permission(0700)->deleteWhenDestroyed()->create();
        $digestFile = $digestTemporaryDirectory->path().'/digest';
        $this->laraKubeInfo("Building and pushing image to {$registry->getRegistryHost()} ({$platform})...");
        try {
            $code = $this->runStreaming($this->buildAndPushImageCommand($registryImage, $dockerfile, $path, $platform, $dotenvPath, $this->buildTargetFor($config), $digestFile));
        } finally {
            $dotenvTemporaryDirectory->delete();
        }
        if ($code !== 0) {
            $digestTemporaryDirectory->delete();
            $this->laraKubeError('Image build/push failed. Ensure Docker credentials are configured and you have push access.');

            return 1;
        }

        // Pin the deploy to the immutable digest the registry just assigned, not the
        // mutable tag — an attacker with push access can repoint a tag, never a digest.
        // Fall back to the tag (with a warning) if the digest can't be resolved.
        $deployImage = $registryImage;
        if (($digest = $this->resolvePushedDigest($registryImage, $digestFile)) !== null) {
            $deployImage = $registry->getDigestReference($digest);
            $this->line('  <fg=gray>Pinned digest:</> <fg=cyan>'.$digest.'</>');
        } else {
            $this->laraKubeWarn('Could not resolve the pushed image digest — deploying by tag (mutable).');
        }
        $digestTemporaryDirectory->delete();

        // 3. Namespace — ADMIN only (cluster-scoped; the scoped SA can't create it).
        $kubectl = Kubectl::forContext($context)->prefix();
        $ns = escapeshellarg($namespace);
        $this->ensureNamespace($kubectl, $namespace);

        // GHCR packages are private in LaraKube, so the cluster always needs a pull
        // secret — create it here (admin context) so manual deploys work without a
        // separate `cloud:configure --only=ci` run or a public package.
        if ($registry->provider === RegistryProvider::GHCR) {
            $this->ensureGhcrPullSecret($context, $namespace);
        } elseif ($registry->provider === RegistryProvider::FORGEJO) {
            $this->ensureForgejoPullSecret($context, $namespace, $environment);
        }

        // 4-5. env-sync + apply + rollout THROUGH a namespace-scoped credential.
        return $this->applyScopedDeploy($config, $environment, $context, $namespace, "{$name}:{$environment}-latest", $deployImage);
    }

    /**
     * The immutable digest the registry assigned to the just-pushed image, so the
     * deploy can pin `repo@sha256:…` instead of a mutable `:tag`. Null when the
     * digest can't be resolved (caller falls back to the tag with a warning).
     *
     * Docker reads it back via `buildx imagetools`; Podman reads the `--digestfile`
     * that buildAndPushImageCommand() had `podman push` write (no skopeo dependency).
     */
    protected function resolvePushedDigest(string $registryImage, string $digestFile = ''): ?string
    {
        // Podman: the digest was captured at push time into $digestFile.
        if ($this->runtimeIsPodman()) {
            if ($digestFile === '' || ! is_file($digestFile)) {
                return null;
            }

            $digest = trim((string) file_get_contents($digestFile));

            return preg_match('/^sha256:[0-9a-f]{64}$/', $digest) === 1 ? $digest : null;
        }

        $digest = trim(Process::run(
            'docker buildx imagetools inspect '.escapeshellarg($registryImage)
            .' --format '.escapeshellarg('{{.Manifest.Digest}}'),
        )->output());

        return preg_match('/^sha256:[0-9a-f]{64}$/', $digest) === 1 ? $digest : null;
    }

    /**
     * Create/refresh the `ghcr-login` image-pull secret in the namespace using the
     * GitHub CLI token (run in Docker — zero local deps). GHCR packages are private
     * in LaraKube, so the cluster always needs this to pull. Best-effort: warns and
     * skips if gh isn't authenticated rather than failing the deploy.
     */
    protected function ensureGhcrPullSecret(string $context, string $namespace): void
    {
        $gh = $this->getGhCommand();
        $user = trim(Process::run("{$gh} api user -q .login")->output());
        $token = trim(Process::run("{$gh} auth token")->output());

        if ($user === '' || $token === '') {
            $this->laraKubeWarn('Skipped the GHCR pull secret — run `larakube gha:login` (private images will fail to pull until then).');

            return;
        }

        $kubectl = Kubectl::forContext($context)->prefix();
        $ns = escapeshellarg($namespace);
        Process::run(
            "{$kubectl} create secret docker-registry ghcr-login -n {$ns}"
            .' --docker-server=https://ghcr.io'
            .' --docker-username='.escapeshellarg($user)
            .' --docker-password='.escapeshellarg($token)
            ." --dry-run=client -o yaml | {$kubectl} apply -f -",
        );
        $this->laraKubeInfo("Ensured GHCR pull secret (ghcr-login) in '{$namespace}'.");
    }

    /**
     * Create/refresh the laravel-config ConfigMap + laravel-secrets Secret from
     * .env.{env}, on the env's context.
     */
    protected function syncRemoteEnv(ConfigData $config, string $environment, ?string $context, string $namespace, ?string $kubeconfigPath = null): void
    {
        $envPath = $config->getPath().'/.env.'.$environment;

        if (! file_exists($envPath)) {
            $this->laraKubeWarn("No .env.{$environment} found — skipping config injection.");

            return;
        }

        $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $knownSecrets = array_keys($config->getAllSecretEnvironmentVariables($environment));
        ['public' => $public, 'secret' => $secret] = $this->splitEnvForK8s($lines, $knownSecrets);

        // Drive kubectl either via the scoped kubeconfig (dogfood) or, as a
        // fallback, a named admin context.
        $kube = $kubeconfigPath !== null
            ? Kubectl::forKubeconfig($kubeconfigPath)
            : Kubectl::forContext((string) $context);

        $this->putLaravelEnv($kube, $namespace, ProjectBrowser::withAddress($kube, $config, $namespace, $environment, $public), $secret, $config);
    }

    /**
     * Write the app's ConfigMap and Secret (canonical app-config/app-secrets or legacy laravel-config/laravel-secrets).
     * The values travel on stdin, never in argv.
     *
     * @param  array<string, string>  $public
     * @param  array<string, string>  $secret
     */
    protected function putLaravelEnv(Kubectl $kubectl, string $namespace, array $public, array $secret, ?ConfigData $config = null): void
    {
        $kPrefix = $kubectl->prefix();
        if ($public !== []) {
            $configName = $this->resolveConfigMapName($namespace, $kPrefix, $config);
            $kubectl->putConfigMap($namespace, $configName, $public);
        }
        if ($secret !== []) {
            $secretName = $this->resolveSecretName($namespace, $kPrefix, $config);
            $kubectl->putSecret($namespace, $secretName, $secret);
        }
    }

    /**
     * The shared "scoped tail" for both deploy paths: with the image already in
     * place (sideloaded or pushed), use the LOCAL ADMIN context to bootstrap the
     * namespace-scoped `deployer` SA/Role/RoleBinding and mint a short token, then
     * run env-sync + manifest apply + rollout THROUGH that token. Dogfooding the
     * scoped credential means any RBAC gap surfaces here, where we still hold admin
     * to widen the Role — and guarantees the same creds will work in CI.
     *
     * Namespace creation stays with the caller (admin) — it's cluster-scoped and
     * the scoped SA deliberately can't create namespaces.
     */
    protected function applyScopedDeploy(
        ConfigData $config,
        string $environment,
        string $adminContext,
        string $namespace,
        string $fromImage,
        string $toImage,
    ): int {
        $name = $config->getName();

        // 1. Bootstrap SA + namespaced Role + RoleBinding with ADMIN (idempotent).
        $this->laraKubeInfo('Granting namespace-scoped deploy credentials...');
        if (! $this->ensureScopedRbac($adminContext, $namespace, $name, $environment)) {
            $this->laraKubeError('Failed to grant scoped RBAC (kubectl apply of the SA/Role/RoleBinding failed).');

            return 1;
        }

        // 2. Mint a short-lived token (admin) for the dogfooded apply.
        $token = trim(Process::run($this->createTokenCommand($adminContext, $namespace, null, 1800))->output());
        if ($token === '') {
            $this->laraKubeError('Failed to mint a scoped token — needs kubectl >= 1.24 on a cluster >= 1.24.');

            return 1;
        }

        // 3. Read server + CA from the admin context to assemble a standalone kubeconfig.
        $server = $this->clusterServer($adminContext);
        $caData = $this->clusterCaData($adminContext);
        if ($server === '' || $caData === '') {
            $this->laraKubeError('Could not read cluster server/CA from the admin context.');

            return 1;
        }

        // 4. Write the namespace-locked kubeconfig to a 0700-directory-protected
        //    0600 temp file.
        $kubeconfig = $this->assembleScopedKubeconfig($adminContext, $server, $caData, $namespace, $token);
        $kubeconfigTemporaryDirectory = (new TemporaryDirectory)->permission(0700)->deleteWhenDestroyed()->create();
        $kubeconfigPath = $kubeconfigTemporaryDirectory->path().'/kubeconfig';
        file_put_contents($kubeconfigPath, $kubeconfig);
        @chmod($kubeconfigPath, 0600);

        try {
            $this->line('  <fg=gray>Deploying as</> <fg=cyan>deployer</> <fg=gray>— namespace-locked to</> <fg=cyan>'.$namespace.'</>');

            // 5. env ConfigMap/Secret — THROUGH the scoped credential.
            $this->syncRemoteEnv($config, $environment, null, $namespace, $kubeconfigPath);
            StorageDriver::ensureStandaloneGarageSecret(Kubectl::forKubeconfig($kubeconfigPath), $config, $namespace, $environment);

            // 6. Apply the overlay via the scoped credential, retrying briefly for
            //    RBAC propagation lag right after the RoleBinding was created.
            //    Ensure a kustomize that can build our multi-doc patches first (installs a
            //    pinned standalone when this machine's kustomize can't, e.g. k3s/WSL).
            $this->ensureKustomizeReady();
            // Asked with the admin context: the scoped credential can't read the router.
            $certResolver = app(CertificateMethod::class)->for(Kubectl::forContext($adminContext), $config->getWebHosts($environment), installed: true);
            $overlay = $config->getK8sPath().'/overlays/'.$environment;
            $applyCmd = $this->applyWithImageRewriteUsingKubeconfig($kubeconfigPath, $overlay, $fromImage, $toImage, $certResolver);
            $this->laraKubeInfo('Applying Kubernetes manifests...');

            $result = null;
            for ($attempt = 1; $attempt <= 3; $attempt++) {
                $result = Process::run($applyCmd);
                if ($result->successful()) {
                    break;
                }
                if ($attempt < 3) {
                    $this->line('  <fg=gray>RBAC not effective yet — retrying ('.$attempt.'/2)...</>');
                    Sleep::sleep(2);
                }
            }
            if (! $result->successful()) {
                $this->laraKubeError("kubectl apply failed under the scoped credential:\n".trim($result->output().$result->errorOutput()));

                return 1;
            }

            // 7. Wait for the web rollout (scoped). Bounded a bit past the command's
            // own --timeout=180s so kubectl's own timeout fires first.
            $workload = ($config->framework ?? AppFramework::LARAVEL)->workloadName($config->getName());
            $this->runStreaming(Kubectl::forKubeconfig($kubeconfigPath)->prefix().' rollout status deploy/'.escapeshellarg($workload).' -n '.escapeshellarg($namespace).' --timeout=180s', 190);
        } finally {
            $kubeconfigTemporaryDirectory->delete();
        }

        // Deploy monitoring exporters if monitoring is active on this cluster.
        $this->ensureMonitoringExporters($config, $namespace, Kubectl::forContext($adminContext)->prefix());

        $this->laraKubeInfo("✅ Deployed '{$name}' to '{$environment}' (namespace-scoped, ns: {$namespace}).");

        return 0;
    }
}
