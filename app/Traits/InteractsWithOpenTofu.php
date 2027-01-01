<?php

namespace App\Traits;

use App\Enums\CliTool;
use App\Facades\State;
use App\Support\Os;
use Closure;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

use function Laravel\Prompts\confirm;

use RuntimeException;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Throwable;

/**
 * Drives OpenTofu (or a Terraform fallback) for the `cloud:create` / `cloud:destroy`
 * flows. OpenTofu is treated as a NATIVE host binary (like kubectl), not a
 * containerized tool — it's a single static Go binary, and being stateful (state +
 * provider-plugin cache) it fits a host install far better than the Docker-wrapped
 * `gh` pattern.
 *
 * Storage is GLOBAL and per-stack: ~/.larakube/tofu/<stack>/ holds the rendered HCL
 * plus state, so multiple projects/environments can share one stack. With OpenTofu,
 * state is encrypted at rest (PBKDF2 passphrase from the global config, injected via
 * TF_ENCRYPTION so it never lands in committed HCL). Terraform has no native
 * encryption, so its state stays plaintext in the same machine-local dir.
 */
trait InteractsWithOpenTofu
{
    use DetectsWsl, InteractsWithGlobalConfig, InteractsWithOs, StreamsProcessOutput;

    /** The end of what the last streamed tofu command printed, so a caller can tell why it failed. */
    protected string $tofuLogTail = '';

    /**
     * Resolve a native tofu/terraform binary. Prefers OpenTofu; falls back to
     * Terraform (the same HCL runs on either). Returns ['path' => ..., 'isOpenTofu'
     * => bool] or null when neither is installed.
     *
     * Delegates to `CliTool::TOFU->resolveBinary()` — the Windows-aware
     * detection (`.exe` suffix, candidate-path fallback instead of an
     * unguarded `command -v`) already built for the Setup page's tool
     * installers — rather than keeping a second, older implementation of
     * the same lookup that never gained that awareness.
     *
     * @return array{path: string, isOpenTofu: bool}|null
     */
    protected function resolveTofuBinary(): ?array
    {
        $path = CliTool::TOFU->resolveBinary();

        if ($path === null) {
            return null;
        }

        return ['path' => $path, 'isOpenTofu' => ! str_starts_with(basename($path), 'terraform')];
    }

    /**
     * Resolve the binary, offering to install OpenTofu when nothing is found.
     * Returns the resolved binary info or null if still unavailable (caller errors).
     *
     * @return array{path: string, isOpenTofu: bool}|null
     */
    protected function ensureTofu(): ?array
    {
        if ($bin = $this->resolveTofuBinary()) {
            return $bin;
        }

        $this->laraKubeWarn('OpenTofu (or Terraform) was not found on your PATH.');

        if ($this->offerTofuInstall()) {
            return $this->resolveTofuBinary();
        }

        $this->laraKubeError('OpenTofu is required. Install it: https://opentofu.org/docs/intro/install/');

        return null;
    }

    /**
     * Offer a platform-appropriate native install. Never forced — we prompt, then
     * stream the official installer. Homebrew is preferred on macOS purely
     * because it manages upgrades; its absence is not a dead end, since the
     * official standalone installer is uname-generic and resolves the darwin
     * archive for the running architecture just as it does the linux one.
     */
    protected function offerTofuInstall(): bool
    {
        if ($this->isDarwin()) {
            $brew = trim(Process::run('command -v brew')->output());
            if ($brew !== '') {
                if (! confirm('Install OpenTofu now via Homebrew (brew install opentofu)?', true)) {
                    return false;
                }

                return $this->runStreaming('brew install opentofu') === 0;
            }

            $this->laraKubeInfo('Homebrew not found — using OpenTofu\'s official standalone installer instead (needs sudo).');
            if (! confirm('Install OpenTofu now via the official install script?', true)) {
                return false;
            }

            // macOS ships unzip, so no ensureUnzip() detour here.
            return $this->installTofuStandalone();
        }

        if ($this->isLinux()) {
            $where = $this->isWsl() ? 'WSL2' : 'Linux';
            $this->laraKubeInfo("Detected {$where}. The official installer needs sudo.");
            if (! confirm('Install OpenTofu now via the official install script (curl … | sudo bash)?', true)) {
                return false;
            }
            if (! $this->ensureUnzip()) {
                return false;
            }

            return $this->installTofuStandalone();
        }

        if (Os::isWindows()) {
            if (! confirm('Install OpenTofu now?', true)) {
                return false;
            }

            return CliTool::TOFU->install();
        }

        $this->laraKubeWarn('Automatic install is unavailable on this OS. See https://opentofu.org/docs/intro/install/');

        return false;
    }

    /**
     * OpenTofu's official standalone installer, shared by macOS and Linux.
     *
     * A hardcoded /tmp path here would let any local user race it with a
     * symlink before `sudo` executes it. A 0700 directory (no group/other
     * execute bit — no traversal, so nothing to symlink over) plus a
     * cryptographically random name (not TemporaryDirectory's default
     * mt_rand()+microtime(), which a local attacker could feasibly predict)
     * closes that.
     */
    protected function installTofuStandalone(): bool
    {
        $temporaryDirectory = (new TemporaryDirectory)
            ->name(bin2hex(random_bytes(16)))
            ->permission(0700)
            ->deleteWhenDestroyed()
            ->create();
        $scriptPath = $temporaryDirectory->path().'/install.sh';

        $script = 'curl -fsSL https://get.opentofu.org/install-opentofu.sh -o '.escapeshellarg($scriptPath)
            .' && chmod +x '.escapeshellarg($scriptPath)
            .' && sudo '.escapeshellarg($scriptPath).' --install-method standalone'
            .'; rm -f '.escapeshellarg($scriptPath);
        $code = $this->runInteractive($script);
        $temporaryDirectory->delete();

        return $code === 0;
    }

    /**
     * The OpenTofu install script's `--install-method standalone` path shells out
     * to `unzip` to extract the release archive and dies with a bare "unzip is
     * required" if it's missing. Fix that ourselves rather than let the
     * third-party script fail with an unhelpful mid-stream error.
     */
    protected function ensureUnzip(): bool
    {
        if (trim(Process::run('command -v unzip')->output()) !== '') {
            return true;
        }

        $this->laraKubeWarn('unzip is required by the OpenTofu installer but is not installed.');
        if (file_exists('/usr/bin/apt-get')) {
            $code = $this->runInteractive('sudo apt-get update -y && sudo apt-get install -y unzip');
        } elseif (file_exists('/usr/bin/dnf')) {
            $code = $this->runInteractive('sudo dnf install -y unzip');
        } elseif (file_exists('/usr/bin/pacman')) {
            $code = $this->runInteractive('sudo pacman -Sy --noconfirm unzip');
        } else {
            $this->laraKubeError('Could not detect a package manager. Install unzip manually, then re-run.');

            return false;
        }

        return $code === 0;
    }

    /** The global per-stack Tofu working dir, created (0700) on demand. */
    protected function tofuWorkdir(string $stack): string
    {
        $dir = home_path('.larakube/tofu/'.$stack);
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        return $dir;
    }

    /**
     * Write rendered HCL files into the stack workdir.
     *
     * @param  array<string, string>  $files  filename => contents (e.g. 'main.tf' => '…')
     */
    protected function writeTofuFiles(string $stack, array $files): string
    {
        $dir = $this->tofuWorkdir($stack);
        foreach ($files as $name => $contents) {
            file_put_contents($dir.'/'.$name, $contents);
        }

        if ($remote = $this->remoteStateConfig($stack)) {
            file_put_contents($dir.'/backend.tf', view('tofu.backend-s3', $remote + ['stack' => $stack, 'stateId' => $this->tofuStateId($stack)])->render());
        } elseif (file_exists($dir.'/backend.tf')) {
            // Env/config removed since the last run — don't leave a stale backend behind.
            @unlink($dir.'/backend.tf');
        }

        return $dir;
    }

    /**
     * The folder a stack's state lives under in the remote bucket. An orchestrator sets
     * LARAKUBE_TOFU_STATE_ID to a server's unique ID, so two servers with the same name
     * can never share state.
     */
    protected function tofuStateId(string $stack): string
    {
        $id = getenv('LARAKUBE_TOFU_STATE_ID');

        if ($id === false || $id === '') {
            return $stack;
        }

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{7,63}$/', $id) !== 1) {
            throw new RuntimeException('LARAKUBE_TOFU_STATE_ID must be 8 to 64 letters, digits or hyphens.');
        }

        return $id;
    }

    /**
     * Detect when a local OpenTofu/Terraform binary is too old for S3 native
     * locking (`use_lockfile = true` requires >= 1.10.0). Returns the detected
     * version string when outdated, or null when OK / unknown.
     */
    protected function outdatedTofuVersion(?string $binaryPath): ?string
    {
        if ($binaryPath === null || $binaryPath === '') {
            return null;
        }

        $res = Process::timeout(5)->run(escapeshellarg($binaryPath).' version');
        $out = trim($res->output());
        if (preg_match('/(?:OpenTofu|Terraform)\s+v(\d+\.\d+\.\d+)/i', $out, $m) === 1
            && version_compare($m[1], \App\Services\CliTools\TofuTool::MIN_S3_LOCKFILE_VERSION, '<')) {
            return $m[1];
        }

        return null;
    }

    /**
     * Opt-in S3-compatible remote state: env vars take precedence (for headless
     * jobs), then GlobalConfigData (Cloudflare R2). Existing stacks with local
     * `terraform.tfstate` and no `backend.tf` stay local unless migrating.
     *
     * @return array{bucket: string, endpoint: string, region: string, accessKey?: string, secretKey?: string, credentialsFile?: string, profile?: string}|null
     */
    protected function remoteStateConfig(?string $stack = null, bool $ignoreLocalState = false): ?array
    {
        $bucket = getenv('LARAKUBE_TOFU_STATE_BUCKET') ?: null;
        $endpoint = getenv('LARAKUBE_TOFU_STATE_ENDPOINT') ?: null;

        if ($bucket && $endpoint) {
            $config = [
                'bucket' => $bucket,
                'endpoint' => $endpoint,
                'region' => getenv('LARAKUBE_TOFU_STATE_REGION') ?: 'us-east-1',
            ];

            $accessKey = trim((string) (getenv('LARAKUBE_TOFU_STATE_ACCESS_KEY_ID') ?: ''));
            $secretKey = trim((string) (getenv('LARAKUBE_TOFU_STATE_SECRET_ACCESS_KEY') ?: ''));
            if ($accessKey !== '' && $secretKey !== '') {
                State::registerSecret($secretKey);
                $config['accessKey'] = $accessKey;
                $config['secretKey'] = $secretKey;
            }

            return $config;
        }

        $config = $this->getGlobalConfig();
        if (! $config->tofuStateEnabled || ! $config->tofuStateBucket || ! $config->tofuStateEndpoint) {
            return null;
        }

        if (! $ignoreLocalState && $stack !== null) {
            $dir = home_path('.larakube/tofu/'.$stack);
            if (file_exists($dir.'/terraform.tfstate') && ! file_exists($dir.'/backend.tf')) {
                return null;
            }
        }

        $credentialsFile = home_path(\App\Services\Cloudflare\CloudflareR2Service::CREDENTIALS_FILE);
        if (! file_exists($credentialsFile) && $config->tofuStateAccessKeyId && $config->tofuStateSecretAccessKey) {
            app(\App\Services\Cloudflare\CloudflareR2Service::class)->writeCredentialsFile(
                $config->tofuStateAccessKeyId,
                $config->tofuStateSecretAccessKey,
            );
        }

        return [
            'bucket' => $config->tofuStateBucket,
            'endpoint' => $config->tofuStateEndpoint,
            'region' => 'auto',
            'credentialsFile' => $credentialsFile,
            'profile' => 'r2',
        ];
    }

    /**
     * Delete a stack's local Tofu workdir entirely — including its (now stale)
     * encrypted state file. Called once `cloud:destroy` forgets a stack, so its
     * per-stack passphrase (GlobalConfigData::removeStack() clears it) is never
     * left orphaned alongside ciphertext it can no longer decrypt. Without this,
     * re-running `cloud:create` under the SAME stack name mints a fresh
     * passphrase but `tofu init` still finds the old encrypted terraform.tfstate
     * on disk — decryption fails outright ("cipher: message authentication
     * failed"), since the new key was never used to encrypt it.
     */
    protected function removeTofuWorkdir(string $stack): void
    {
        $this->deleteDirectoryRecursive(home_path('.larakube/tofu/'.$stack));
    }

    /**
     * Delete a stack's state from the R2 remote backend, as removeTofuWorkdir() does locally. Its
     * passphrase goes with the stack, so the object could never be decrypted again, and a later
     * cloud:create under the same name would fail on it ("cipher: message authentication failed").
     * Returns the object's key when it could not be deleted, so it can be removed by hand, and null
     * when it is gone or remote state isn't in use.
     */
    protected function removeRemoteTofuState(string $stack): ?string
    {
        $config = $this->getGlobalConfig();
        $key = "tofu-state/{$stack}/terraform.tfstate";

        if (! $config->tofuStateEnabled || ! $config->tofuStateBucket) {
            return null;
        }

        if (! $config->tofuStateApiToken || ! $config->tofuStateAccountId) {
            return "{$config->tofuStateBucket}/{$key}";
        }

        $connector = \App\Http\Integrations\Cloudflare\CloudflareConnector::make($config->tofuStateApiToken);
        foreach ([$key, "{$key}.tflock"] as $object) {
            try {
                $response = $connector->send(new \App\Http\Integrations\Cloudflare\Requests\DeleteR2ObjectRequest($config->tofuStateAccountId, $config->tofuStateBucket, $object));
            } catch (Throwable) {
                return "{$config->tofuStateBucket}/{$key}";
            }

            // A lock file only exists mid-run, so a missing one is expected; a missing state is fine too.
            if (! $response->successful() && $response->status() !== 404) {
                return "{$config->tofuStateBucket}/{$key}";
            }
        }

        return null;
    }

    /** True once a stack has real state (i.e. it has been applied at least once). */
    protected function tofuStateExists(string $stack): bool
    {
        // With a remote backend the local workdir has no tfstate even after an
        // apply — let `tofu destroy` consult the real (remote) state instead of
        // callers concluding there's nothing to tear down.
        if ((getenv('LARAKUBE_TOFU_STATE_BUCKET') && getenv('LARAKUBE_TOFU_STATE_ENDPOINT'))
            || file_exists($this->tofuWorkdir($stack).'/backend.tf')) {
            return true;
        }

        $state = $this->tofuWorkdir($stack).'/terraform.tfstate';

        return file_exists($state) && filesize($state) > 0;
    }

    /**
     * The OpenTofu state-encryption config for TF_ENCRYPTION (PBKDF2). Empty string
     * for Terraform (no native encryption) — its state stays plaintext on disk.
     */
    protected function tofuEncryptionEnv(string $stack, bool $isOpenTofu, bool $allowUnencryptedFallback = false): string
    {
        if (! $isOpenTofu) {
            return '';
        }

        // A headless job container gets a fresh HOME per job — a passphrase
        // minted there would make remote state written by one job unreadable
        // by the next. LARAKUBE_TOFU_PASSPHRASE lets the orchestrator supply
        // a stable per-stack passphrase instead; never persisted here.
        if ($passphrase = getenv('LARAKUBE_TOFU_PASSPHRASE')) {
            if (strlen($passphrase) < 16) {
                throw new RuntimeException('LARAKUBE_TOFU_PASSPHRASE must be at least 16 characters (PBKDF2).');
            }
        } else {
            // Load ONCE, mint-if-missing, persist, and use that same value — getGlobalConfig()
            // reloads from disk each call, so reusing one instance avoids minting two
            // different random passphrases (returning one while saving another).
            $config = $this->getGlobalConfig();
            $passphrase = $config->ensureTofuPassphrase($stack);
            $config->save();
        }

        if ($allowUnencryptedFallback) {
            return <<<HCL
key_provider "pbkdf2" "larakube" {
  passphrase = "{$passphrase}"
}
method "aes_gcm" "larakube" {
  keys = key_provider.pbkdf2.larakube
}
method "unencrypted" "migrate" {}
state {
  method = method.aes_gcm.larakube
  fallback {
    method = method.unencrypted.migrate
  }
}
plan {
  method = method.aes_gcm.larakube
  fallback {
    method = method.unencrypted.migrate
  }
}
HCL;
        }

        return <<<HCL
key_provider "pbkdf2" "larakube" {
  passphrase = "{$passphrase}"
}
method "aes_gcm" "larakube" {
  keys = key_provider.pbkdf2.larakube
}
state {
  method = method.aes_gcm.larakube
}
plan {
  method = method.aes_gcm.larakube
}
HCL;
    }

    /**
     * An access token for the chosen Google Cloud account, or null to fall back to the credentials
     * found. Only when no service-account key was given: a key names its own account, while gcloud's
     * Application Default Credentials file is whichever account last ran `application-default login`.
     */
    protected function gcpAccountAccessToken(?string $credentials): ?string
    {
        $provided = trim((string) getenv('GOOGLE_OAUTH_ACCESS_TOKEN'));
        if ($provided !== '') {
            // Handed over by the caller (LaraKube Cloud, ADR 0039); it names its own account.
            State::registerSecret($provided);

            return $provided;
        }

        $account = $this->getGcpAccount();
        $adc = home_path('.config/gcloud/application_default_credentials.json');

        if ($account === null || $account === '' || ($credentials !== null && $credentials !== $adc) || ! CliTool::GCLOUD->isInstalled()) {
            return null;
        }

        $gcloud = Os::quoteExecutable(CliTool::GCLOUD->resolveBinary() ?? 'gcloud');
        $result = Process::run("{$gcloud} auth print-access-token --account=".escapeshellarg($account).Os::silenceStderr());
        $token = trim($result->output());

        if (! $result->successful() || $token === '') {
            return null;
        }

        // Kept out of any output that echoes the environment.
        State::registerSecret($token);

        return $token;
    }

    /**
     * The env vars for a Tofu invocation: the DO token plus (OpenTofu only)
     * the encryption config. Extra per-call vars merge in. Passed via
     * Process::env(), which MERGES over the inherited environment — so e.g.
     * AWS_ACCESS_KEY_ID/AWS_SECRET_ACCESS_KEY for a remote state backend
     * pass through from the parent process untouched when
     * LARAKUBE_TOFU_STATE_ACCESS_KEY_ID/LARAKUBE_TOFU_STATE_SECRET_ACCESS_KEY
     * are not set.
     *
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    protected function tofuEnv(string $stack, bool $isOpenTofu, array $extra = [], bool $allowUnencryptedFallback = false): array
    {
        $env = [];

        $stateSecret = trim((string) (getenv('LARAKUBE_TOFU_STATE_SECRET_ACCESS_KEY') ?: ''));
        if ($stateSecret !== '') {
            State::registerSecret($stateSecret);
        }

        if ($token = $this->getDoToken()) {
            $env['TF_VAR_do_token'] = $token;
        }

        if ($hcloudToken = $this->getHetznerToken()) {
            $env['HCLOUD_TOKEN'] = $hcloudToken;
            $env['TF_VAR_hcloud_token'] = $hcloudToken;
        }

        if ($projectId = $this->getGcpProjectId()) {
            $env['TF_VAR_gcp_project_id'] = $projectId;
        }

        $creds = $this->getGcpCredentials();
        if (($gcpToken = $this->gcpAccountAccessToken($creds)) !== null) {
            // The account chosen for this stack, by its own token. gcloud's Application Default
            // Credentials belong to whoever last ran `application-default login`, not to that account.
            $env['GOOGLE_OAUTH_ACCESS_TOKEN'] = $gcpToken;
        } elseif ($creds) {
            if (file_exists($creds)) {
                $env['GOOGLE_APPLICATION_CREDENTIALS'] = $creds;
                $env['TF_VAR_gcp_credentials'] = file_get_contents($creds);
            } else {
                $env['GOOGLE_CREDENTIALS'] = $creds;
                $env['TF_VAR_gcp_credentials'] = $creds;
            }
        }

        if ($profile = $this->getAwsProfile()) {
            $env['AWS_PROFILE'] = $profile;
        }

        $hasExplicitFlagKeys = (bool) State::transientAwsAccessKeyId();
        if ($hasExplicitFlagKeys || ! State::transientAwsProfile()) {
            if ($accessKeyId = $this->getAwsAccessKeyId()) {
                $env['AWS_ACCESS_KEY_ID'] = $accessKeyId;
            }

            if ($secretAccessKey = $this->getAwsSecretAccessKey()) {
                $env['AWS_SECRET_ACCESS_KEY'] = $secretAccessKey;
            }
        }

        if ($awsRegion = $this->getAwsRegion()) {
            $env['AWS_DEFAULT_REGION'] = $awsRegion;
            $env['AWS_REGION'] = $awsRegion;
        }

        $encryption = $this->tofuEncryptionEnv($stack, $isOpenTofu, $allowUnencryptedFallback);
        if ($encryption !== '') {
            $env['TF_ENCRYPTION'] = $encryption;
        }

        $env = array_merge($env, $extra);

        // Non-interactive provider installs; never prompt for input mid-run.
        $env['TF_IN_AUTOMATION'] = '1';

        // One copy of each provider plugin for every stack. Without it each new server downloads its
        // own (Google's is well over 100 MB), so every create and retry waited on the download again.
        // A caller's own cache directory wins.
        if (! isset($env['TF_PLUGIN_CACHE_DIR']) && ! getenv('TF_PLUGIN_CACHE_DIR')) {
            $cache = home_path('.larakube/tofu-plugin-cache');
            if (is_dir($cache) || @mkdir($cache, 0755, true)) {
                $env['TF_PLUGIN_CACHE_DIR'] = $cache;
                // A new stack has no lock file yet, and without this a cached plugin is only used when
                // the lock file already lists its checksum: the cache would fill but never be read.
                $env['TF_PLUGIN_CACHE_MAY_BREAK_DEPENDENCY_LOCK_FILE'] = 'true';
            }
        }

        return $env;
    }

    /**
     * Run a tofu subcommand against a stack workdir (via -chdir, so no `cd`).
     * Streams output by default; set $capture to return trimmed stdout instead.
     *
     * @param  array<int, string>  $args
     * @param  array<string, string>  $env
     */
    protected function runTofu(array $bin, string $stack, string $subcommand, array $args = [], array $env = [], bool $capture = false): array
    {
        $dir = $this->tofuWorkdir($stack);
        $envVars = $this->tofuEnv($stack, $bin['isOpenTofu'], $env);
        $cmd = escapeshellarg($bin['path']).' -chdir='.escapeshellarg($dir).' '.$subcommand;
        foreach ($args as $a) {
            $cmd .= ' '.$a;
        }

        if ($capture) {
            $result = Process::env($envVars)->run($cmd);

            return ['code' => $result->exitCode(), 'output' => trim($result->output()), 'error' => trim($result->errorOutput())];
        }

        return ['code' => $this->runTofuSurvivingInterrupts($cmd, $envVars), 'output' => ''];
    }

    /**
     * Stream a long-running tofu command without tying its life to ours.
     *
     * tofu writes to a log file this process tails, never to a pipe: if
     * larakube is killed (a GUI's Cancel, a Job's SIGTERM, a terminal Ctrl+C)
     * tofu can no longer die of SIGPIPE mid-apply, which would leave cloud
     * resources created but missing from state — invisible to `cloud:destroy`.
     * Where pcntl exists, SIGTERM/SIGINT are also caught: tofu gets ONE SIGINT
     * (its graceful stop: finish in-flight calls, persist state) and we wait
     * for it. A second SIGINT would force-quit tofu, so a terminal Ctrl+C —
     * which already reached tofu through the process group — is not forwarded.
     *
     * @param  array<string, string>  $env
     */
    protected function runTofuSurvivingInterrupts(string $command, array $env): int
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'larakube-tofu-');
        $offset = 0;
        $interrupted = false;
        $pendingSigint = false;
        $logHandle = null;

        $process = null;

        // Handlers go in BEFORE the spawn: a handled signal resets to default
        // across exec, an ignored one would stay ignored and untrappable in tofu.
        $restoreHandlers = $this->forwardInterruptsToTofu($process, $interrupted, $pendingSigint);

        if (Os::isWindows()) {
            // `forwardInterruptsToTofu()` already no-ops above (pcntl doesn't
            // exist on Windows PHP builds), so `exec`'s whole purpose here —
            // making tofu itself the signalled PID instead of a shell wrapper
            // — has nothing to preserve on this platform; `exec`/`2>&1` also
            // aren't understood by cmd.exe regardless. Stream tofu's output
            // straight to the log file via Process's own callback instead of
            // shell redirection.
            $logHandle = fopen($log, 'wb');
            $process = Process::forever()->env($env)->start($command, function (string $type, string $buffer) use ($logHandle): void {
                fwrite($logHandle, $buffer);
            });
        } else {
            // `exec` makes tofu itself the signalled PID rather than an `sh -c` wrapper.
            $process = Process::forever()->env($env)->start('exec '.$command.' > '.escapeshellarg($log).' 2>&1');
        }

        if ($pendingSigint) {
            $pendingSigint = false;
            $process->signal(SIGINT);
        }

        try {
            while ($process->running()) {
                if ($pendingSigint) {
                    $pendingSigint = false;
                    $process->signal(SIGINT);
                }
                $offset = $this->relayTofuLog($log, $offset);
                Sleep::usleep(200_000);
            }

            $code = $process->wait()->exitCode() ?? 1;
            $this->relayTofuLog($log, $offset);
        } finally {
            $restoreHandlers();
            if ($logHandle !== null) {
                @fclose($logHandle);
            }
            $this->tofuLogTail = substr((string) @file_get_contents($log), -20000);
            @unlink($log);
        }

        if ($interrupted) {
            State::setLastError('Interrupted — OpenTofu stopped after saving its state. Run cloud:destroy to remove anything it created.');

            return $code === 0 ? 130 : $code;
        }

        return $code;
    }

    /** `tofu init` — downloads the provider plugins into the stack workdir. */
    protected function tofuInit(array $bin, string $stack): bool
    {
        $args = ['-input=false'];

        // A workdir initialized with local state would otherwise hit the
        // interactive backend-migration prompt when a remote backend appears;
        // -reconfigure is a no-op on a fresh workdir.
        if ($this->remoteStateConfig() !== null) {
            $args[] = '-reconfigure';
        }

        return $this->runTofu($bin, $stack, 'init', $args)['code'] === 0;
    }

    /**
     * `tofu apply` — creates/updates infra. Auto-approve by default (we confirm in the command).
     * $refresh = false plans from saved state, so it needs no provider read access beyond the change.
     */
    protected function tofuApply(array $bin, string $stack, bool $autoApprove = true, bool $refresh = true): bool
    {
        $args = ['-input=false'];
        if ($autoApprove) {
            $args[] = '-auto-approve';
        }
        if (! $refresh) {
            $args[] = '-refresh=false';
        }

        return $this->runTofu($bin, $stack, 'apply', $args)['code'] === 0;
    }

    /** `tofu destroy` — tears the stack down. $refresh = false works from saved state alone. */
    protected function tofuDestroy(array $bin, string $stack, bool $autoApprove = true, bool $refresh = true): bool
    {
        $args = ['-input=false'];
        if ($autoApprove) {
            $args[] = '-auto-approve';
        }
        if (! $refresh) {
            $args[] = '-refresh=false';
        }

        return $this->runTofu($bin, $stack, 'destroy', $args)['code'] === 0;
    }

    /**
     * Whether this stack's state holds nothing yet. False when that can't be read, so nobody
     * clears away a stack on a guess.
     */
    protected function tofuStateIsEmpty(array $bin, string $stack): bool
    {
        $res = $this->runTofu($bin, $stack, 'state list', [], [], capture: true);

        return $res['code'] === 0
            ? $res['output'] === ''
            : str_contains($res['error'], 'No state file was found');
    }

    /** Read a single `output -raw <key>` value, or null when unavailable. */
    protected function tofuOutput(array $bin, string $stack, string $key): ?string
    {
        $res = $this->runTofu($bin, $stack, 'output', ['-raw', escapeshellarg($key)], [], capture: true);

        return ($res['code'] === 0 && $res['output'] !== '') ? $res['output'] : null;
    }

    /**
     * @return Closure(): void restores the previous handlers
     */
    private function forwardInterruptsToTofu(?InvokedProcess &$process, bool &$interrupted, bool &$pendingSigint): Closure
    {
        if (! function_exists('pcntl_signal') || ! function_exists('pcntl_async_signals')) {
            return static function (): void {};
        }

        $previous = [SIGINT => pcntl_signal_get_handler(SIGINT), SIGTERM => pcntl_signal_get_handler(SIGTERM)];
        $previousAsync = pcntl_async_signals(true);

        $handler = function (int $signal) use (&$process, &$interrupted, &$pendingSigint): void {
            if (! $interrupted) {
                $this->writeTofuStream(PHP_EOL.'Stopping — waiting for OpenTofu to finish its current step and save state...'.PHP_EOL);

                if ($signal === SIGTERM) {
                    if ($process !== null) {
                        $process->signal(SIGINT);
                    } else {
                        $pendingSigint = true;
                    }
                }
            }

            $interrupted = true;
        };

        pcntl_signal(SIGINT, $handler);
        pcntl_signal(SIGTERM, $handler);

        return static function () use ($previous, $previousAsync): void {
            foreach ($previous as $signal => $prior) {
                pcntl_signal($signal, $prior ?: SIG_DFL);
            }

            pcntl_async_signals($previousAsync);
        };
    }

    private function relayTofuLog(string $log, int $offset): int
    {
        clearstatcache(true, $log);
        $size = @filesize($log);

        if ($size === false || $size <= $offset) {
            return $offset;
        }

        $chunk = (string) @file_get_contents($log, false, null, $offset, $size - $offset);
        $this->writeTofuStream($chunk);

        return $offset + strlen($chunk);
    }

    private function writeTofuStream(string $output): void
    {
        State::isJsonMode() ? State::writeStderr($output) : State::writeStdout($output);
    }

    /** Recursive delete — the workdir includes a nested .terraform/ provider cache. */
    private function deleteDirectoryRecursive(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        foreach ((array) glob("{$dir}/*", GLOB_NOSORT) as $item) {
            is_dir((string) $item) ? $this->deleteDirectoryRecursive((string) $item) : @unlink((string) $item);
        }
        // Dotfiles/dotdirs (.terraform/, .terraform.lock.hcl) aren't matched above.
        foreach ((array) glob("{$dir}/.*", GLOB_NOSORT) as $item) {
            if (in_array(basename((string) $item), ['.', '..'], true)) {
                continue;
            }
            is_dir((string) $item) ? $this->deleteDirectoryRecursive((string) $item) : @unlink((string) $item);
        }
        @rmdir($dir);
    }
}
