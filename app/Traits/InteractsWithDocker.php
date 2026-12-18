<?php

namespace App\Traits;

use App\Data\ConfigData;
use App\Enums\AppFramework;
use App\Services\Kubectl;
use App\Services\Scaffolding\BuilderImage;
use Illuminate\Support\Facades\Process;

trait InteractsWithDocker
{
    use InteractsWithProjectConfig, PullsContainerImages, ResolvesContainerRuntime, StreamsProcessOutput;

    /**
     * Whether a freshly built image must be sideloaded into a local cluster's
     * container runtime, decided from the active kube-context. Pure (no I/O)
     * so the routing is unit-testable.
     *
     * True only for the LOCAL native k3s context that cluster:setup creates.
     * False for remote/registry-backed clusters (including remote k3s, named
     * "larakube-<ip>") and for clusters sharing the host Docker daemon
     * (OrbStack, Docker Desktop), where the image is already visible.
     */
    public function resolveSideloadTarget(string $context): bool
    {
        return trim($context) === 'k3s-larakube';
    }

    /**
     * Whether a container-runtime image listing contains the given tag. Pure (no
     * I/O) so the matching is unit-testable. Handles the common decorations: a
     * `docker.io/library/` prefix, or the name and tag appearing separately.
     */
    public function clusterImageListContains(string $list, string $imageTag): bool
    {
        if (trim($list) === '' || trim($imageTag) === '') {
            return false;
        }

        if (str_contains($list, $imageTag) || str_contains($list, "docker.io/library/$imageTag")) {
            return true;
        }

        [$name, $tag] = array_pad(explode(':', $imageTag), 2, 'latest');

        return str_contains($list, $name) && str_contains($list, $tag);
    }

    /**
     * Why `preview:*` cannot run here, or null when it can. Pure, so the rule
     * is testable without driving either command's handle().
     *
     * Preview is local-only by construction — there is no environment arm to
     * check, because neither command takes an environment. Shipping the real
     * thing is `cloud:deploy`.
     *
     * @return array{0: string, 1: list<string>}|null [error, detail lines]
     */
    public function previewModeRefusal(?AppFramework $framework): ?array
    {
        // Static SPAs, Next.js and Laravel Go/Rust run their own dev server locally but a
        // built image in production, so both have a serving layer worth
        // rehearsing. The PHP stacks run the same image in both, so preview is
        // meaningless for them.
        if (($framework?->isStaticSpa() ?? false) || $framework === AppFramework::NEXTJS || $framework?->rebuildScripts()) {
            return null;
        }

        $label = $framework?->getLabel() ?? 'This project';

        return [
            'preview is for stacks whose local and production serving differ (Vite, Astro, Docusaurus, Next.js, Laravel Go, Laravel Rust).',
            [
                "{$label} already serves through the same image locally and in production —",
                'there is no separate serving layer to rehearse. Use `larakube up` instead.',
            ],
        ];
    }

    /**
     * The container in a `docker inspect` listing (`/name ip ip...` per line) that holds
     * $ip. Pure, so the matching is unit-testable.
     */
    public function containerWithIp(string $listing, string $ip): ?string
    {
        foreach (preg_split('/\R/', trim($listing)) as $line) {
            $fields = preg_split('/\s+/', trim($line));
            $name = ltrim((string) array_shift($fields), '/');

            if ($name !== '' && in_array($ip, $fields, true)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Get the base Docker run command for a specific type (php or node).
     */
    protected function getDockerCommand(string $path, string $type = 'php', string $envs = '', ?string $image = null): string
    {

        $appName = basename($path);
        $localImage = "$appName:local";

        // Check if we have a local image, otherwise fallback to base
        $imageExists = Process::run($this->imageQuietLookupCommand($localImage))->output();
        $image ??= $imageExists !== '' ? $localImage : ($this->getProjectConfig($path)?->getPhpImage(true) ?? 'docker.io/serversideup/php:8.4-fpm-nginx-alpine');

        $baseEnvs = BuilderImage::cacheArguments().' -e COMPOSER_ALLOW_SUPERUSER=1 -e COMPOSER_IGNORE_PLATFORM_REQS=1 -e SHOW_WELCOME_MESSAGE=false';

        return $this->containerRuntime()." run --rm --init -v $path:/var/www/html -w /var/www/html --user root $baseEnvs $envs {$image} ";
    }

    protected function imageExists(string $image): bool
    {
        $id = Process::run($this->imageQuietLookupCommand($image))->output();

        return trim($id) !== '';
    }

    /**
     * Build the local project image.
     */
    protected function buildImage(ConfigData $config): bool
    {
        // The container user must own the project files, so it takes the real uid and gid of whoever runs this.
        $uid = $this->hostUid();
        $gid = $this->hostGid();
        $appName = $config->getName();
        $path = $config->getPath();

        // Build Primary Project Image using framework-designated Dockerfile.
        $framework = $config->framework ?? AppFramework::LARAVEL;
        $dockerfile = "{$path}/{$framework->dockerfile()}";

        return $this->buildTargetedImage("$appName:local", $dockerfile, $path, $uid, $gid);
    }

    /**
     * Build the production static image for a LOCAL rehearsal (`up --preview`).
     *
     * Deliberately the same Dockerfile.static and the same BuildKit dotenv
     * secret the deploy uses, so the preview exercises the real serving layer
     * rather than an approximation of it. Two differences, both required:
     *
     *  - the mounted env file is the project's local `.env`, because VITE_* are
     *    compiled into the bundle and a local preview must talk to the local
     *    backend;
     *  - STRICT_HOSTS=0, since that same local `.env` is exactly what the
     *    Dockerfile's ship-guard is built to reject.
     *
     * Returns false (already reported) when the build fails.
     */
    protected function buildStaticPreviewImage(ConfigData $config): bool
    {
        $path = $config->getPath();

        // Next.js previews the standalone Node image (multi-stage → `deploy`);
        // the static frameworks preview the single-stage Caddy image. Same
        // {name}:preview tag and dotenv secret either way; only the Dockerfile,
        // the build target, and the static-only STRICT_HOSTS guard differ.
        $framework = $config->framework ?? AppFramework::LARAVEL;
        $dockerfile = "{$path}/{$framework->dockerfile()}";
        $dockerfileLabel = basename($dockerfile);

        if (! file_exists($dockerfile)) {
            $this->laraKubeError("No {$dockerfileLabel} found — run `larakube heal` to regenerate it.");

            return false;
        }

        $imageTag = $config->getName().':preview';
        $dotenv = "$path/.env";

        $this->laraKubeInfo("Building preview image '$imageTag' from {$dockerfileLabel}...");

        $targetArg = $framework->buildTarget() ? "--target {$framework->buildTarget()} " : '';
        $buildArgs = $framework->isStaticSpa() ? '--build-arg STRICT_HOSTS=0' : '';

        $code = $this->runStreaming(
            $this->buildImageCommand(
                image: $imageTag,
                dockerfile: $dockerfile,
                path: $path,
                dotenvPath: file_exists($dotenv) ? $dotenv : '',
                target: $targetArg,
                buildArgs: $buildArgs,
            ),
        );

        if ($code !== 0) {
            $this->laraKubeError('Preview build failed.');

            return false;
        }

        $this->sideloadToActiveCluster($imageTag);

        return true;
    }

    protected function buildTargetedImage(string $imageTag, string $dockerfile, string $path, int $uid, int $gid): bool
    {
        if (! file_exists($dockerfile)) {
            return true;
        }

        $this->laraKubeInfo("Building local image '$imageTag'...");

        $target = '';
        $buildArgs = '';
        $content = file_get_contents($dockerfile);

        if (str_contains($content, 'AS development')) {
            $target = '--target development';
            $buildArgs = "--build-arg USER_ID=$uid --build-arg GROUP_ID=$gid";
        }

        // Plain `build` (no BuildKit/cross-arch features here) aliases cleanly
        // between the runtimes, so a straight binary swap is enough.
        // Named the way the cluster will look it up (Podman would otherwise call it localhost/<name>).
        $code = $this->runStreaming($this->containerRuntime()." build $target $buildArgs -t ".escapeshellarg($this->localImageRef($imageTag))." -f $dockerfile $path");

        if ($code !== 0) {
            $this->laraKubeError("Build failed for '$imageTag'.");

            return false;
        }

        // --- 🛡 LOCAL IMAGE BRIDGE ---
        // Images built on the host Docker engine are invisible to a local
        // cluster's container runtime until imported. Route the freshly built
        // image to whichever local engine is active so `larakube up` "just
        // works" without a registry. Remote/registry-backed clusters need
        // nothing here.
        return $this->sideloadToActiveCluster($imageTag);
    }

    /**
     * Import a host-built image into whichever local cluster is active so pods
     * can run it without a registry. No-op for remote/registry-backed clusters
     * (and OrbStack, which reads host Docker images directly).
     */
    protected function sideloadToActiveCluster(string $imageTag): bool
    {
        $context = trim(Process::run(Kubectl::current()->prefix().' config current-context')->output());

        if ($this->resolveSideloadTarget($context)) {
            return $this->sideloadIntoK3s($imageTag);
        }

        if (($node = $this->localNodeContainer($context)) !== null) {
            return $this->sideloadIntoNodeContainer($imageTag, $node);
        }

        return true; // Remote/registry-backed, or a cluster that reads host Docker images itself.
    }

    /**
     * The Docker container a local cluster's node runs in (Kiri, kind, k3d), found by
     * matching the node's InternalIP to a running container's IP. Null when the node is
     * not a container on this Docker (OrbStack, Docker Desktop, remote clusters): those
     * either see host images already or pull from a registry.
     */
    protected function localNodeContainer(string $context): ?string
    {
        if (! Kubectl::isLocalContextName($context) || $this->resolveSideloadTarget($context)) {
            return null;
        }

        $ip = trim(Kubectl::forContext($context)->raw(['get', 'nodes', '-o', 'jsonpath={.items[0].status.addresses[?(@.type=="InternalIP")].address}'])->output);
        $ids = trim(Process::run('docker ps -q')->output());

        if ($ip === '' || $ids === '') {
            return null;
        }

        $listing = Process::run("docker inspect -f '{{.Name}}{{range .NetworkSettings.Networks}} {{.IPAddress}}{{end}}' ".implode(' ', array_map('escapeshellarg', preg_split('/\s+/', $ids))))->output();

        return $this->containerWithIp($listing, $ip);
    }

    /** Stream a host-built image into the containerd of a node that runs as a container. */
    protected function sideloadIntoNodeContainer(string $imageTag, string $node): bool
    {
        $this->laraKubeInfo("Importing '{$imageTag}' into the cluster node '{$node}'...");

        $code = $this->runStreaming($this->saveImageCommand($imageTag).' | docker exec -i '.escapeshellarg($node).' ctr -n k8s.io images import -');

        if ($code !== 0) {
            $this->laraKubeError("Could not import '{$imageTag}' into '{$node}'.");
            $this->line('  The image is not visible to the cluster, so pods will likely fail with ImagePullBackOff.');
        }

        return $code === 0;
    }

    /**
     * Whether the active local cluster's container runtime already has the image.
     *
     * Returns true/false when determinable, or null when it can't be checked
     * without side effects (native k3s needs sudo and it isn't cached) — callers
     * should treat null as "can't tell, don't force a re-import". Remote/registry
     * clusters (and clusters sharing the host Docker daemon — OrbStack, Docker
     * Desktop) return true: there
     * is no separate cluster store to seed.
     */
    protected function imageInActiveCluster(string $imageTag): ?bool
    {
        $context = trim(Process::run(Kubectl::current()->prefix().' config current-context')->output());

        if (($node = $this->localNodeContainer($context)) !== null) {
            return $this->clusterImageListContains(
                Process::run('docker exec '.escapeshellarg($node).' ctr -n k8s.io images ls -q')->output(),
                $imageTag,
            );
        }

        if (! $this->resolveSideloadTarget($context)) {
            return true; // Nothing to sideload into.
        }

        // Native k3s: containerd is root-owned, so checking needs sudo. Only look
        // when sudo is already cached — never trigger a password prompt to check
        // (`-n` fails immediately instead of prompting).
        if (! Process::run('sudo -n true')->successful()) {
            return null;
        }
        $images = Process::run('sudo -n k3s ctr -n k8s.io images ls -q')->output();

        return $this->clusterImageListContains($images, $imageTag);
    }

    /**
     * Sideload a host-built image into native k3s. k3s uses containerd (not
     * Docker), so stream the image straight into its store with `k3s ctr images
     * import`. Requires sudo because the k3s containerd socket is root-owned.
     */
    protected function sideloadIntoK3s(string $imageTag): bool
    {
        $this->laraKubeInfo("Importing '$imageTag' into k3s (containerd)...");
        $this->line('  <fg=gray>k3s uses containerd; importing requires sudo.</>');

        // Pre-warm sudo so the credential prompt is interactive (the import runs
        // through a pipe where a prompt would otherwise be swallowed). The
        // runningUnitTests() guard is belt-and-braces now that this goes
        // through the Process facade — Process::fake() intercepts it — but a
        // suite that forgets to fake still must not stop on a password prompt.
        if (! app()->runningUnitTests()) {
            $this->warmSudo();
        }

        // Streamed via the Process facade (not passthru) so it's fakeable and
        // caught by the suite's stray-process guard. `<runtime> save` emits a
        // docker-archive tarball either way, which `k3s ctr` imports.
        $code = $this->runStreaming($this->saveImageCommand($imageTag).' | sudo k3s ctr images import -');

        if ($code !== 0) {
            $this->laraKubeError("Could not sideload '$imageTag' into k3s.");
            $this->line('  The local image is not visible to k3s, so pods will likely fail');
            $this->line('  with ImagePullBackOff.');
        }

        return $code === 0;
    }

    /**
     * Get the PHP image string based on project config.
     */
    protected function getProjectPhpImage(string $path): string
    {
        $configPath = $path.'/.larakube.json';
        $phpVersion = '8.5';
        $osSuffix = '-alpine';

        if (file_exists($configPath)) {
            $config = json_decode(file_get_contents($configPath), true);
            $phpVersion = $config['phpVersion'] ?? $phpVersion;
            $os = $config['os'] ?? 'alpine';
            $osSuffix = $os === 'alpine' ? '-alpine' : '';
        }

        return "docker.io/serversideup/php:{$phpVersion}-cli{$osSuffix}";
    }

    /**
     * Get the command to install Node.js and NPM based on the image OS.
     */
    protected function getNodeInstallationCommand(string $image): string
    {
        return str_contains($image, 'alpine')
            ? 'apk add --no-cache nodejs npm'
            : 'apt-get update && apt-get install -y nodejs npm';
    }

    /**
     * Run a command inside a Docker container.
     */
    protected function runInContainer(string $command, string $path, string $type = 'php', string $envs = '', ?string $image = null): void
    {
        $base = $this->getDockerCommand($path, $type, $envs, $image);
        $this->runStreaming($base."sh -c '$command'");
    }

    /**
     * The host user's uid/gid, resolved reliably even when the posix extension isn't
     * compiled into the larakube binary. The old `posix_getuid() ?: 1000` fallback chowned
     * scaffolded files to uid 1000 when posix was absent (or the user wasn't 1000), leaving
     * a root/foreign-owned project you'd need sudo to manage — the WSL `larakube new` bug.
     * `id` is present on every Linux/macOS/WSL shell, so prefer it.
     */
    protected function hostUid(): int
    {
        $uid = trim(Process::run('id -u')->output());

        if ($uid !== '' && ctype_digit($uid)) {
            return (int) $uid;
        }

        return function_exists('posix_getuid') ? posix_getuid() : 1000;
    }

    protected function hostGid(): int
    {
        $gid = trim(Process::run('id -g')->output());

        if ($gid !== '' && ctype_digit($gid)) {
            return (int) $gid;
        }

        return function_exists('posix_getgid') ? posix_getgid() : 1000;
    }

    /**
     * True when this process's active group list doesn't include `docker`, even
     * though the system group database says the user IS a member — the classic
     * "usermod -aG docker ran (setup / installDockerEngine), but this shell
     * never picked it up" trap. `docker` commands then fail with a permission-
     * denied error on the socket that reads like Docker itself is broken, when
     * the fix is just `newgrp docker` or a new terminal. Shells out to
     * `id`/`getent` rather than the posix extension — it isn't compiled into
     * the standalone binary (see hostUid() above). Never blocks: returns false
     * when docker/getent aren't available, no `docker` group exists on this
     * system, or the user isn't a member at all (a different problem entirely).
     */
    protected function dockerGroupNeedsRefresh(): bool
    {
        $groupEntry = trim(Process::run('getent group docker')->output());

        if ($groupEntry === '') {
            return false;
        }

        $user = trim(Process::run('id -un')->output());

        if ($user === '') {
            return false;
        }

        // getent group docker → "docker:x:999:alice,bob" — 4th field is the member list.
        $fields = explode(':', $groupEntry);
        $members = isset($fields[3]) && $fields[3] !== '' ? explode(',', $fields[3]) : [];
        $primaryGroup = trim(Process::run('id -gn')->output());

        $isMember = in_array($user, $members, true) || $primaryGroup === 'docker';

        if (! $isMember) {
            return false;
        }

        $activeGroups = explode(' ', trim(Process::run('id -Gn')->output()));

        return ! in_array('docker', $activeGroups, true);
    }

    /**
     * Fix file ownership in the project directory back to the host user.
     */
    protected function chownToHostUser(string $path): void
    {
        $uid = $this->hostUid();
        $gid = $this->hostGid();

        $appName = basename($path);
        $image = "$appName:local";

        // Fallback if image doesn't exist
        $imageExists = Process::run($this->imageQuietLookupCommand($image))->output();
        if (trim($imageExists) === '') {
            $image = $this->getProjectConfig($path)->getPhpImage(true);
        }

        $this->runStreaming($this->containerRuntime()." run --rm --init -v $path:/var/www/html -w /var/www/html --user root -e SHOW_WELCOME_MESSAGE=false $image chown -R {$this->containerChownSpec($uid, $gid)} .");
    }
}
