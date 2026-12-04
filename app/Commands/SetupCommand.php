<?php

namespace App\Commands;

use App\Enums\CliTool;
use App\Services\Kubectl;
use App\Services\WslBridge;
use App\Traits\CollectsReminders;
use App\Traits\ConfiguresWslNetworking;
use App\Traits\DetectsWsl;
use App\Traits\InstallsK9s;
use App\Traits\InstallsPodman;
use App\Traits\InteractsWithOs;
use App\Traits\InteractsWithTrust;
use App\Traits\LaraKubeOutput;
use App\Traits\ResolvesContainerRuntime;
use App\Traits\StreamsProcessOutput;
use Illuminate\Support\Facades\Process;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\select;

use LaravelZero\Framework\Commands\Command;

class SetupCommand extends Command
{
    use CollectsReminders, ConfiguresWslNetworking, DetectsWsl, InstallsK9s, InstallsPodman, InteractsWithOs, InteractsWithTrust, LaraKubeOutput, ResolvesContainerRuntime, StreamsProcessOutput;

    protected $signature = 'setup
        {--profile= : What this machine is for — "local" (development, needs a container runtime) or "remote" (Cluster Tools and cloud clusters only)}
        {--runtime= : Container runtime to install without prompting (podman or docker)}
        {--tool=* : Specific CLI tool(s) to install without running full setup (k9s, tofu, gcloud, gh, tea, aws)}
        {--tools= : Comma-separated list of CLI tools to install without running full setup}
        {--update : Update the named tool(s) instead of only installing them if missing}';

    protected $description = 'First-time setup: kubectl and developer CLI tools, plus a local cluster when this machine is for development';

    public function handle(): int
    {
        $this->renderHeader();
        $this->laraKubeInfo('LaraKube Environment Setup');

        if ($this->isWindows()) {
            $requestedTools = $this->resolveRequestedTools();

            // A scoped --tools/--tool request naming only tools with a native
            // Windows installer skips the WSL distro entirely — this is the
            // path Desktop's per-tool Install/Update buttons already use
            // (ToolInstallController), so no WSL enable/reboot/import is
            // needed just to get kubectl. A bare `setup` (full interactive
            // onboarding) or a list containing a WSL-only tool (podman,
            // hcloud/gh/tea) keeps the existing WSL-forwarding behavior.
            if ($requestedTools !== null && $this->allNativelyInstallableOnWindows($requestedTools)) {
                return $this->handleTargetedToolInstalls($requestedTools);
            }

            return $this->handleWindowsSetup();
        }

        $requestedTools = $this->resolveRequestedTools();
        if ($requestedTools !== null) {
            return $this->handleTargetedToolInstalls($requestedTools);
        }

        if (! $this->isLinux() && ! $this->isDarwin()) {
            $this->laraKubeError('larakube setup only runs on Linux, WSL2, and macOS.');
            $this->newLine();
            $this->line('  <fg=gray>On Windows outside WSL2, open a WSL2 terminal and run this command there.</>');

            return 1;
        }

        $profile = $this->resolveProfile();
        if ($profile === null) {
            return 1;
        }

        if ($profile === 'remote') {
            return $this->setupRemoteProfile();
        }

        if ($this->isDarwin()) {
            // macOS doesn't get a Docker/k3s install of its own: a desktop app
            // (OrbStack, Docker Desktop, Kiri, ...) provides both, and installing
            // either here would conflict with whichever the user runs.
            $this->laraKubeInfo('macOS detected — Docker and the Kubernetes cluster come from a desktop app (OrbStack, Docker Desktop, Kiri, …), not larakube.');
            $this->line('  <fg=gray>Make sure one is running with Kubernetes enabled before continuing.</>');
            $this->newLine();

            if (! $this->useReachableLocalCluster()) {
                return 1;
            }
        } else {
            // Step 1 — container runtime (Linux/WSL2 only). Rootless Podman is
            // preferred here — daemonless, no privileged socket, nothing to
            // `systemctl start` — with Docker Engine as the alternative.
            if ($this->podmanIsFunctional()) {
                $this->line('  <fg=green>✓</> Rootless Podman already installed and functional.');
            } elseif ($this->dockerIsFunctional()) {
                $this->line('  <fg=green>✓</> Docker Engine already installed and functional.');
            } else {
                if (! $this->ensureContainerRuntimeInstalled()) {
                    return 1;
                }
            }

            $this->newLine();

            // Step 2 — k3s cluster (Linux/WSL2 only; delegates entirely to cluster:setup)
            if ($this->isClusterRunning()) {
                $this->line('  <fg=green>✓</> Kubernetes cluster already running and reachable.');
            } else {
                $result = $this->call('cluster:setup');

                if ($result !== 0) {
                    return $result;
                }
            }

            $this->newLine();
        }

        // Step 3 — Traefik ingress controller (delegates entirely to traefik:setup)
        if ($this->isTraefikRunning()) {
            $this->line('  <fg=green>✓</> Traefik ingress controller already installed.');
        } else {
            $localContext = $this->resolveLocalClusterContext();
            $params = ['environment' => 'local'];
            if ($localContext !== null) {
                $params['--context'] = $localContext;
            }
            $result = $this->call('traefik:setup', $params);

            if ($result !== 0) {
                return $result;
            }
        }

        $this->newLine();

        // Step 4 — WSL2 mirrored networking (WSL only; self-guards otherwise).
        // With mirrored networking active, Windows and WSL share 127.0.0.1 on
        // ports 80/443, so Windows hosts entries point to a permanent 127.0.0.1
        // that never goes stale across reboots.
        $this->ensureMirroredNetworking();
        $this->newLine();

        // Step 5 — dnsmasq (wildcard *.{tld} DNS on macOS/Linux). On WSL2,
        // Windows svchost.exe owns UDP 0.0.0.0:53 on the host, so Windows
        // browsers resolve via 127.0.0.1 entries in the Windows hosts file.
        if ($this->isWsl()) {
            $this->line('  <fg=gray>Local DNS: `larakube up` keeps the Windows hosts file in sync per project.</>');
        } elseif ($this->isDnsmasqConfigured()) {
            $this->line('  <fg=green>✓</> Wildcard DNS (dnsmasq) already configured.');
        } else {
            $this->setupDnsmasq();
        }

        $this->newLine();

        // Step 6 — Developer CLI tools (k9s, tofu, gcloud, gh, tea)
        $this->setupDeveloperTools();

        $this->renderReminders();

        return 0;
    }

    /** Validate the --runtime flag, or null when unset/unrecognised. Pure. */
    public function normalizeRuntimeFlag(?string $flag): ?string
    {
        if ($flag === null) {
            return null;
        }

        $flag = strtolower(trim($flag));

        return in_array($flag, ['podman', 'docker'], true) ? $flag : null;
    }

    /**
     * Ensure a functional container runtime exists on this Linux/WSL2 host,
     * preferring rootless Podman. Returns false (already reported) when nothing
     * usable could be installed.
     */
    protected function ensureContainerRuntimeInstalled(): bool
    {
        // Already functional? Prefer Podman, accept an existing Docker.
        if ($this->podmanIsFunctional()) {
            $this->laraKubeInfo('Rootless Podman already installed and functional.');
            // A Podman someone installed earlier has no Docker Hub short names either.
            $this->configurePodmanShortNames();

            return true;
        }

        if ($this->dockerIsFunctional()) {
            // Hand off to the Docker path, which keeps its Docker-Desktop-in-WSL
            // guidance and service-start handling.
            return $this->ensureDockerInstalled();
        }

        return $this->chooseRuntimeToInstall() === 'docker'
            ? $this->ensureDockerInstalled()
            : $this->installRootlessPodman();
    }

    /**
     * Which runtime to install when none is functional yet. `--runtime` decides
     * headlessly; otherwise prompt, defaulting to Podman.
     */
    protected function chooseRuntimeToInstall(): string
    {
        if (($flag = $this->normalizeRuntimeFlag($this->option('runtime'))) !== null) {
            return $flag;
        }

        $this->laraKubeInfo('No functional container runtime found yet.');
        $this->newLine();
        $this->line('  <fg=yellow>Rootless Podman</> — daemonless, no root socket, nothing to start (recommended on WSL/Linux).');
        $this->line('  <fg=yellow>Docker Engine</> — the classic daemon; needs a running service.');
        $this->newLine();

        return select(
            label: 'Which container runtime should larakube install?',
            options: ['podman' => 'Rootless Podman (recommended)', 'docker' => 'Docker Engine'],
            default: 'podman',
        );
    }

    /**
     * A fresh WSL2 distro's apt cache can be stale enough to make a package
     * install misbehave, so refresh it before installing Podman — the
     * InstallsPodman hook `setup` opts into (the `up` menu skips it).
     */
    protected function beforePodmanInstall(): void
    {
        $this->updateSystemPackages();
    }

    protected function ensureDockerInstalled(): bool
    {
        $hasDocker = trim(Process::run('command -v docker')->output()) !== '';

        if ($hasDocker) {
            $dockerInfoOk = Process::run('docker info')->successful();

            if ($dockerInfoOk) {
                $os = trim(Process::run('docker info --format \'{{.OperatingSystem}}\'')->output());

                if (str_contains($os, 'Docker Desktop')) {
                    $this->laraKubeWarn('Docker Desktop detected.');
                    $this->line('  LaraKube works with it, but Docker Engine installed directly in WSL2 is more reliable.');
                    $this->line('  See: <fg=cyan>https://docs.larakube.app/docs/onboarding/operating-systems/windows</>');
                } else {
                    $this->laraKubeInfo('Docker Engine already installed and running.');
                }

                return true;
            }

            // No docker.service unit means the docker CLI comes from Docker Desktop's
            // WSL integration — there is no local daemon to start via systemctl.
            $hasDockerService = trim(Process::run('systemctl cat docker')->output()) !== '';

            if (! $hasDockerService) {
                $this->laraKubeWarn('Docker Desktop is installed but not running.');
                $this->line('  Docker Desktop\'s daemon cannot be started from WSL2.');
                $this->newLine();
                $this->line('  You have two options:');
                $this->line('  <fg=yellow>A)</> Start Docker Desktop from Windows and re-run <fg=cyan>larakube setup</>.');
                $this->line('  <fg=yellow>B)</> Install Docker Engine natively in WSL2 (works even when Docker Desktop is off).');
                $this->newLine();

                if (! confirm('Install Docker Engine natively now?', default: true)) {
                    $this->line('  <fg=gray>Start Docker Desktop from Windows, then re-run larakube setup.</>');

                    return false;
                }

                return $this->installDockerEngine();
            }

            $this->laraKubeInfo('Docker Engine found — starting the service...');
            $startCode = $this->runInteractive('sudo systemctl start docker 2>/dev/null');

            if ($startCode !== 0) {
                $this->laraKubeError('Could not start Docker. Run: sudo systemctl start docker');

                return false;
            }

            $this->laraKubeInfo('✅ Docker Engine running.');

            return true;
        }

        return $this->installDockerEngine();
    }

    protected function installDockerEngine(): bool
    {
        // If the docker-ce package is already installed (e.g. a prior run that left
        // the service stopped), skip the installer and just enable the service.
        $alreadyInstalled = trim(Process::run('dpkg -l docker-ce | grep -c "^ii"')->output()) === '1';

        if ($alreadyInstalled) {
            $this->laraKubeInfo('Docker Engine package found — enabling service...');
            Process::run('sudo systemctl enable --now docker');
            $this->laraKubeInfo('✅ Docker Engine running.');

            return true;
        }

        $this->updateSystemPackages();

        $this->laraKubeInfo('Installing Docker Engine...');
        // The official installer runs its own built-in "press Ctrl+C to abort"
        // safety pause (~20s, sometimes twice — once for an existing docker CLI,
        // once for WSL2) before it continues. It even prints a raw shell trace
        // line like `+ sleep 20` while doing so, which can look like a hang —
        // it isn't; it always resumes on its own.
        $this->line('  <fg=gray>Docker\'s official installer pauses for a built-in ~20s safety check (maybe twice)</>');
        $this->line('  <fg=gray>before continuing — a line like `+ sleep 20` sitting there is expected, not a hang.</>');
        $this->newLine();
        $installCode = $this->runInteractive('curl -fsSL https://get.docker.com | sh');

        if ($installCode !== 0) {
            $this->laraKubeError('Docker Engine installation failed. See output above.');

            return false;
        }

        Process::run('sudo systemctl enable --now docker');

        $this->laraKubeInfo('✅ Docker Engine installed.');

        $user = getenv('USER') ?: get_current_user();
        if ($user) {
            $this->ensureUserInDockerGroup((string) $user);
        }

        return true;
    }

    /**
     * Refresh and upgrade system packages before installing the container
     * runtime (Podman or Docker) — a fresh WSL2 distro's apt cache (and
     * kernel-adjacent tooling) can be stale enough to make an installer
     * misbehave. Best-effort: a failed/interrupted upgrade only warns, since the
     * subsequent apt install / vendor installer refreshes indexes regardless.
     */
    protected function updateSystemPackages(): void
    {
        if (! confirm('Update system packages before installing the container runtime? (recommended on a fresh system)', default: true)) {
            return;
        }

        $this->laraKubeInfo('Updating system packages...');
        $code = $this->runInteractive('sudo apt-get update && sudo DEBIAN_FRONTEND=noninteractive apt-get upgrade -y');

        if ($code !== 0) {
            $this->laraKubeWarn('System package upgrade failed or was interrupted — continuing with the install anyway.');
        }

        $this->newLine();
    }

    /**
     * Add $user to the docker group and confirm it actually took, instead of
     * firing the sudo usermod call and hoping — a silently-swallowed sudo prompt
     * (or running before the docker group existed) used to leave the user with
     * no group membership and no indication anything had gone wrong.
     */
    protected function ensureUserInDockerGroup(string $user): void
    {
        if ($this->userInDockerGroup($user)) {
            return;
        }

        // passthru (not shell_exec) so a sudo password prompt is actually visible
        // instead of being captured silently into the output buffer.
        $code = $this->runInteractive('sudo usermod -aG docker '.escapeshellarg($user));

        if ($code !== 0 || ! $this->userInDockerGroup($user)) {
            $this->laraKubeWarn('Could not confirm you were added to the docker group.');
            $this->line("  Run manually: <fg=cyan>sudo usermod -aG docker {$user}</>");

            $this->reminders[] = "Run <fg=cyan>sudo usermod -aG docker {$user}</> — automatic setup could not confirm the docker group was granted.";

            return;
        }

        $this->line('  You\'ve been added to the <fg=cyan>docker</> group, but your current shell session');
        $this->line('  won\'t pick it up until you run: <fg=cyan>newgrp docker</> (or open a new terminal).');

        $this->reminders[] = 'Run <fg=cyan>newgrp docker</> (or open a new terminal) — your shell hasn\'t picked up the docker group yet. Skipping this will make `docker`/`larakube up --build` fail with a permission error.';
    }

    protected function userInDockerGroup(string $user): bool
    {
        $groups = preg_split('/\s+/', trim(Process::run('id -nG '.escapeshellarg($user))->output()));

        return in_array('docker', $groups, true);
    }

    protected function ensureK9sInstalled(): void
    {
        if (CliTool::K9S->isInstalled()) {
            $this->laraKubeInfo('k9s already installed.');

            return;
        }

        $this->installK9s();
    }

    /**
     * Which track this machine is being set up for.
     *
     * A functional container runtime is strong evidence of local development
     * and its absence of the Cluster-Tools-only track — but it decides the
     * DEFAULT answer, never the outcome. Plenty of people run setup before
     * installing OrbStack, meaning to do local work, and silently routing them
     * into a cloud-only setup would be wrong. Returns null when --profile
     * carried something unrecognised (already reported).
     */
    protected function resolveProfile(): ?string
    {
        $flag = strtolower(trim((string) $this->option('profile')));

        if (in_array($flag, ['local', 'remote'], true)) {
            return $flag;
        }

        if ($flag !== '') {
            $this->laraKubeError("Unknown profile '{$flag}'. Use --profile=local or --profile=remote.");

            return null;
        }

        $hasRuntime = $this->podmanIsFunctional() || $this->dockerIsFunctional();
        $default = $hasRuntime ? 'local' : 'remote';

        if (! $this->input->isInteractive()) {
            $this->laraKubeInfo("No --profile given — using '{$default}'.");
            $this->line('  <fg=gray>'.($hasRuntime ? 'A container runtime is running.' : 'No container runtime found.').'</>');

            return $default;
        }

        if (! $hasRuntime) {
            $this->laraKubeWarn('No container runtime found (OrbStack, Docker Desktop, Podman).');
            $this->newLine();
        }

        return select(
            label: 'What is this machine for?',
            options: [
                'remote' => 'Cluster Tools and remote clusters — kubectl and OpenTofu, nothing local',
                'local' => 'Local development — needs a container runtime with Kubernetes',
            ],
            default: $default,
        );
    }

    /**
     * The Cluster-Tools track: a machine that talks to clusters it does not
     * host. No container runtime, no k3s, no dnsmasq, no local Traefik — those
     * exist to run YOUR apps on this machine, and `{tool}:init` never builds an
     * image (ADR 0014). kubectl is the one hard requirement, so a failure to
     * install it fails the command rather than warning.
     */
    protected function setupRemoteProfile(): int
    {
        $this->laraKubeInfo('Setting this machine up for Cluster Tools and remote clusters.');
        $this->line('  <fg=gray>No container runtime needed — nothing is built or run locally on this track.</>');
        $this->newLine();

        if (CliTool::KUBECTL->isInstalled()) {
            $this->line('  <fg=green>✓</> kubectl already installed at: '.(CliTool::KUBECTL->resolveBinary() ?? 'kubectl'));
        } else {
            $this->line('  Installing kubectl...');
            if (! CliTool::KUBECTL->install()) {
                $this->laraKubeError('Could not install kubectl, and every cluster command needs it.');
                $this->newLine();
                $this->line('  <fg=gray>Install it manually: https://kubernetes.io/docs/tasks/tools/</>');

                return 1;
            }
            $this->line('  <fg=green>✓</> kubectl installed.');
        }

        // OpenTofu is offered rather than installed: it is only needed to
        // PROVISION a cluster, and someone pointing this machine at a cluster
        // they already have never touches it.
        $this->newLine();
        if (CliTool::TOFU->isInstalled()) {
            $tofuPath = CliTool::TOFU->resolveBinary() ?? 'tofu';
            $this->line('  <fg=green>✓</> OpenTofu already installed at: '.$tofuPath);
            $tofuVersion = CliTool::TOFU->service()->version($tofuPath);
            if ($tofuVersion !== null && version_compare(ltrim($tofuVersion, 'v'), \App\Services\CliTools\TofuTool::MIN_S3_LOCKFILE_VERSION, '<')) {
                $this->laraKubeWarn("OpenTofu v{$tofuVersion} is older than ".\App\Services\CliTools\TofuTool::MIN_S3_LOCKFILE_VERSION.' (required for R2/S3 remote state locking). Upgrade with: brew upgrade opentofu or larakube setup:reinstall tofu');
            }
        } elseif (! $this->input->isInteractive()) {
            $this->line('  <fg=gray>OpenTofu is not installed — `larakube setup --tools=tofu` adds it when you want cloud:create.</>');
        } elseif (confirm('Install OpenTofu too? (needed only to provision new servers with cloud:create)', default: true)) {
            if (CliTool::TOFU->install()) {
                $this->line('  <fg=green>✓</> OpenTofu installed.');
            } else {
                $this->laraKubeWarn('Could not install OpenTofu. You can retry with: larakube setup --tools=tofu');
            }
        }

        $this->laraKubeNewLine();
        $this->laraKubeInfo('✅ Ready for Cluster Tools.');
        $this->newLine();
        $this->line('  <fg=gray>Provision a server:</>   <fg=yellow>larakube cloud:create production</>');
        $this->line('  <fg=gray>Or use a cluster you already have, then install a tool:</>');
        $this->line('  <fg=gray></>                     <fg=yellow>larakube tool:init --tool=zitadel production</>');
        $this->newLine();
        $this->line('  <fg=gray>Provider CLIs, when you need them:</> <fg=yellow>larakube setup --tools=gcloud,aws,hcloud</>');
        $this->newLine();

        $this->renderReminders();

        return 0;
    }

    /**
     * @param  list<string>  $slugs
     */
    protected function allNativelyInstallableOnWindows(array $slugs): bool
    {
        foreach ($slugs as $slug) {
            $tool = CliTool::tryFrom(strtolower(trim($slug)));
            // Only tools whose class implements InstallsOnWindows have a
            // verified native installer; the rest go through WSL.
            if ($tool === null || ! $tool->installsOnWindows()) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>|null
     */
    protected function resolveRequestedTools(): ?array
    {
        $toolOption = $this->option('tool');
        $toolsOption = $this->option('tools');

        $tools = [];
        if (! empty($toolOption)) {
            $tools = array_merge($tools, (array) $toolOption);
        }
        if ($toolsOption) {
            $tools = array_merge($tools, explode(',', (string) $toolsOption));
        }

        $tools = array_values(array_filter(array_map('trim', $tools)));

        return empty($tools) ? null : $tools;
    }

    /**
     * @param  list<string>  $slugs
     */
    protected function handleTargetedToolInstalls(array $slugs): int
    {
        $validTools = [];
        $validToolNames = implode(', ', array_map(fn (CliTool $c) => $c->value, CliTool::cases()));

        foreach ($slugs as $slug) {
            $tool = CliTool::tryFrom(strtolower($slug));
            if ($tool === null) {
                $this->laraKubeError("Unknown tool '{$slug}'. Valid tools are: {$validToolNames}");

                return 1;
            }
            $validTools[] = $tool;
        }

        $update = (bool) $this->option('update');

        foreach ($validTools as $tool) {
            $this->laraKubeInfo("Configuring {$tool->label()}...");

            if ($update && $tool->isInstalled()) {
                $this->line("  Updating {$tool->label()}...");
                if (! $tool->update()) {
                    $this->laraKubeError("Failed to update {$tool->label()}.".$this->installFailureDetail($tool));

                    return 1;
                }
                $this->line("  <fg=green>✓</> {$tool->label()} updated successfully.");
            } elseif ($tool->isInstalled()) {
                $binPath = $tool->resolveBinary() ?? $tool->binary();
                $this->line("  <fg=green>✓</> Already installed at: {$binPath}");
            } else {
                $this->line("  Installing {$tool->label()}...");
                $ok = $tool->install();
                if (! $ok) {
                    $this->laraKubeError("Failed to install {$tool->label()}.".$this->installFailureDetail($tool));

                    return 1;
                }
                $this->line("  <fg=green>✓</> {$tool->label()} installed successfully.");
            }

            if ($tool === CliTool::GCLOUD || $tool === CliTool::AWS) {
                $tool->ensureAuth(prompt: $this->input->isInteractive());
            }
            if ($tool === CliTool::GCLOUD) {
                $this->installGkeAuthPluginQuietly();
            }
        }

        return 0;
    }

    /**
     * The real reason behind a generic "Failed to install/update X.", when
     * the installer captured one (currently: AWS's MSI exit code + log
     * tail — see AwsTool::installOnWindows()) — confirmed live
     * (2026-10-30): without this, every failure here read identically
     * regardless of cause, leaving no way to tell an environment-level
     * block from a transient network error.
     */
    protected function installFailureDetail(CliTool $tool): string
    {
        $detail = $tool->lastError();

        return $detail === null ? '' : "\n{$detail}";
    }

    protected function setupDeveloperTools(): void
    {
        $this->laraKubeInfo('Developer CLI Tools');

        $options = [];
        $defaultSelected = [];

        foreach (CliTool::cases() as $tool) {
            $status = $tool->isInstalled() ? ' [installed]' : '';
            $options[$tool->value] = "{$tool->label()}{$status}";

            if ($tool->isInstalled() || $tool->isDefault()) {
                $defaultSelected[] = $tool->value;
            }
        }

        $selected = multiselect(
            label: 'Select developer CLI tools to install/verify:',
            options: $options,
            default: $defaultSelected,
        );

        foreach ($selected as $value) {
            $tool = CliTool::from($value);
            $available = true;

            if ($tool->isInstalled()) {
                $this->line("  <fg=green>✓</> {$tool->label()} already installed.");
            } else {
                $this->line("  Installing {$tool->label()}...");
                $available = $tool->install();
                if ($available) {
                    $this->line("  <fg=green>✓</> {$tool->label()} installed successfully.");
                } else {
                    $this->laraKubeWarn("Could not install {$tool->label()}. You can install it manually or retry later.");
                }
            }

            // Only when the binary is actually there. Asking to open a browser
            // and log in to a tool whose install just failed offers a step that
            // cannot work, right after saying the tool is missing.
            if ($available && ($tool === CliTool::GCLOUD || $tool === CliTool::AWS)) {
                $tool->ensureAuth(prompt: $this->input->isInteractive());
            }
            if ($available && $tool === CliTool::GCLOUD) {
                $this->installGkeAuthPluginQuietly();
            }
        }
    }

    /**
     * gke-gcloud-auth-plugin authenticates kubectl against a GKE cluster —
     * required since client-go v1.26, and NOT symlinked onto PATH by a
     * Homebrew-cask gcloud install, confirmed live. Installed quietly here,
     * right alongside gcloud itself, so a GKE user never hits the
     * "every kubectl call fails" wall this caused in production before this
     * was added. Best-effort: failure here doesn't fail setup — a later
     * GKE command still catches and fixes a missing plugin on its own
     * (EnsuresGkeAuthPlugin), this just means they don't need to.
     */
    protected function installGkeAuthPluginQuietly(): void
    {
        $bin = CliTool::GCLOUD->resolveBinary();

        if ($this->isWindows()) {
            if ($bin !== null && is_file(dirname($bin).DIRECTORY_SEPARATOR.'gke-gcloud-auth-plugin.exe')) {
                return;
            }
            if (trim(Process::run('where gke-gcloud-auth-plugin.exe')->output()) !== '') {
                return;
            }
        } elseif (trim(Process::run('command -v gke-gcloud-auth-plugin')->output()) !== '') {
            return;
        }

        $gcloud = \App\Support\Os::quoteExecutable($bin ?? 'gcloud');
        Process::forever()->run("{$gcloud} components install gke-gcloud-auth-plugin --quiet");
    }

    /**
     * Make a reachable local cluster the current kube-context, because everything local
     * (Traefik here, then `up`) lands on the current context. Keeps the current one when
     * it is local and answers; otherwise offers the local clusters that do answer.
     */
    protected function useReachableLocalCluster(): bool
    {
        $current = trim(Kubectl::forContext(null)->raw(['config', 'current-context'])->output);
        $reachable = array_values(array_filter(
            $this->localClusterContexts(),
            fn (string $context): bool => Kubectl::forContext($context)->raw(['cluster-info', '--request-timeout=2s'])->ok,
        ));

        if (in_array($current, $reachable, true)) {
            $this->line("  <fg=green>✓</> Local cluster: <fg=cyan>{$current}</>");

            return true;
        }

        if ($reachable === []) {
            $this->laraKubeError('No local Kubernetes cluster is answering.');
            $this->line('  <fg=gray>Start your desktop app with Kubernetes enabled, then run</> <fg=yellow>larakube setup</> <fg=gray>again.</>');

            return false;
        }

        $chosen = count($reachable) === 1 || ! $this->input->isInteractive()
            ? $reachable[0]
            : select(
                label: 'Which local cluster should LaraKube use?',
                options: array_combine($reachable, $reachable),
                default: $reachable[0],
            );

        if (! Kubectl::forContext(null)->raw(['config', 'use-context', $chosen])->ok) {
            $this->laraKubeError("Could not switch kubectl to '{$chosen}'. Run: kubectl config use-context {$chosen}");

            return false;
        }

        $from = $current !== '' ? " (was '{$current}', which isn't a running local cluster)" : '';
        $this->line("  <fg=green>✓</> Local cluster: <fg=cyan>{$chosen}</> — now kubectl's current context{$from}.");

        return true;
    }

    /**
     * Local-cluster contexts in kubeconfig, the current one first.
     *
     * @return list<string>
     */
    protected function localClusterContexts(): array
    {
        $current = trim(Kubectl::forContext(null)->raw(['config', 'current-context'])->output);
        $contexts = array_filter(array_map('trim', explode("\n", Kubectl::forContext(null)->raw(['config', 'get-contexts', '-o', 'name'])->output)));
        $local = array_values(array_filter($contexts, fn (string $context): bool => Kubectl::isLocalContextName($context)));

        usort($local, fn (string $a, string $b): int => ($b === $current) <=> ($a === $current));

        return $local;
    }

    protected function resolveLocalClusterContext(): ?string
    {
        $current = trim(Kubectl::forContext(null)->raw(['config', 'current-context'])->output);
        if ($current !== '' && Kubectl::isLocalContextName($current)) {
            return $current;
        }

        $contexts = array_values(array_filter(array_map('trim', explode("\n", Kubectl::forContext(null)->raw(['config', 'get-contexts', '-o', 'name'])->output))));

        if (in_array('k3s-larakube', $contexts, true)) {
            return 'k3s-larakube';
        }

        foreach ($contexts as $ctx) {
            if (Kubectl::isLocalContextName($ctx)) {
                return $ctx;
            }
        }

        return null;
    }

    protected function isClusterRunning(): bool
    {
        $localContext = $this->resolveLocalClusterContext();
        if ($localContext === null) {
            return false;
        }

        return Kubectl::forContext($localContext)->raw(['cluster-info', '--request-timeout=2s'])->ok;
    }

    protected function isTraefikRunning(): bool
    {
        $localContext = $this->resolveLocalClusterContext();
        if ($localContext === null) {
            return false;
        }

        $kubectl = Kubectl::forContext($localContext);
        $res = $kubectl->raw(['get', 'svc', '-n', 'traefik', 'traefik', '-o', 'name']);
        if ($res->ok && trim($res->output) !== '') {
            if ($this->isWsl()) {
                $hostNet = $kubectl->raw(['get', 'deployment', 'traefik', '-n', 'traefik', '-o', 'jsonpath={.spec.template.spec.hostNetwork}']);

                return $hostNet->ok && trim($hostNet->output) === 'true';
            }

            return true;
        }

        $res2 = $kubectl->raw(['get', 'svc', '-A', '-l', 'app.kubernetes.io/name=traefik', '-o', 'name']);

        return $res2->ok && trim($res2->output) !== '';
    }

    protected function handleWindowsSetup(): int
    {
        $this->laraKubeInfo('Windows host detected — configuring WSL2 environment...');
        $this->newLine();

        $bridge = app(WslBridge::class);

        if (! $bridge->isWslInstalled()) {
            $this->laraKubeError('Windows Subsystem for Linux (WSL2) is not installed or enabled yet.');
            $this->newLine();
            $this->line('  Run this in PowerShell as Administrator to install WSL:');
            $this->line('    <fg=cyan>wsl --install --no-distribution</>');
            $this->newLine();

            return 1;
        }

        // Configure mirrored networking in %USERPROFILE%\.wslconfig
        $this->laraKubeInfo('WSL networking: mirrored mode is recommended.');
        $this->line('  <fg=gray>It shares localhost between Windows and WSL, so your Windows browser reaches the cluster at a stable</> <fg=cyan>127.0.0.1</><fg=gray>.</>');
        $this->line('  <fg=gray>Without it, WSL\'s IP changes on every reboot and the Windows hosts entry goes stale.</>');

        $restartNeeded = false;
        if (! $bridge->mirroredNetworkingRequested()) {
            if (confirm('Enable WSL mirrored networking now? (writes ~/.wslconfig)', default: true)) {
                if ($bridge->ensureMirroredNetworking()) {
                    $this->laraKubeInfo('✅ Enabled mirrored networking in ~/.wslconfig.');
                    $restartNeeded = true;
                } else {
                    $this->laraKubeWarn('Could not write ~/.wslconfig automatically.');
                }
            }
        } else {
            $this->line('  <fg=green>✓</> Mirrored networking is already configured in ~/.wslconfig.');
            if ($bridge->mirroredRestartPending()) {
                $restartNeeded = true;
            }
        }

        // If a restart is needed to activate mirrored networking, do it cleanly from outside WSL
        if ($restartNeeded && $bridge->mirroredRestartPending()) {
            $others = $bridge->otherRunningDistros();
            if ($others === []) {
                $this->laraKubeInfo('🔄 Restarting WSL to activate mirrored networking...');
                $bridge->shutdown();
                $this->laraKubeInfo('✅ WSL restarted with mirrored networking active.');
            } else {
                $names = implode(', ', $others);
                if (confirm("Other WSL distros are currently running ({$names}). Restart WSL now to activate mirrored networking?", default: false)) {
                    $this->laraKubeInfo('🔄 Restarting WSL...');
                    $bridge->shutdown();
                    $this->laraKubeInfo('✅ WSL restarted with mirrored networking active.');
                } else {
                    $this->laraKubeWarn('Mirrored networking is configured but not active yet.');
                    $this->line('  Run <fg=cyan>wsl --shutdown</> from Windows PowerShell when convenient to activate it.');
                }
            }
        }

        // Check distro
        if (! $bridge->distroExists()) {
            $this->newLine();
            $this->laraKubeWarn("LaraKube Linux ('{$bridge->distroName()}' in WSL) is not installed yet.");
            $this->line('  LaraKube Desktop can install it for you, or you can import it.');
            $this->line('  If you are using a standard Ubuntu distro, set <fg=cyan>LARAKUBE_WSL_DISTRO=Ubuntu</>.');
            $this->newLine();

            return 1;
        }

        $this->newLine();
        $this->laraKubeInfo('🚀 Dispatching setup into LaraKube Linux...');
        $this->newLine();

        return $bridge->dispatchToWsl($_SERVER['argv']);
    }
}
