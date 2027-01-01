<?php

namespace App\Traits;

use App\Contracts\HasKubernetesFiles;
use App\Contracts\RemovableWhenManaged;
use App\Data\ConfigData;
use App\Data\GlobalConfigData;
use App\Enums\AppFramework;
use App\Enums\Blueprint;
use App\Enums\CacheDriver;
use App\Enums\DatabaseDriver;
use App\Enums\DeploymentStrategy;
use App\Enums\LaravelFeature;
use App\Services\Development\SourceBuild;
use App\Services\Images\PhpDockerfile;
use App\Services\Scaffolding\RustCrateFeatures;
use App\Support\EnvKeyClassifier;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Random\RandomException;
use Symfony\Component\Yaml\Yaml;

trait GeneratesProjectInfrastructure
{
    // installComponents() is called from this trait (feature install), but was
    // only reachable when the composing command happened to pull the defining
    // trait in as well — 22 of them did not, so the call was a latent
    // "method does not exist" fatal (hit first by nextjs:new).
    use InteractsWithArchitecturalEngine;
    use InteractsWithDocker;
    use InteractsWithHosts, InteractsWithProjectConfig, LaraKubeOutput;
    use ManagesLocalCa;
    use ResolvesStaticScripts;

    /** Marks a `server` block this CLI owns, so re-runs realign instead of advising. */
    public const VITE_MANAGED_SENTINEL = 'larakube:managed';

    /**
     * Caddy is the origin behind Traefik; pinned like every other vendored
     * image. Checked against Docker Hub (2026-11-02): 2.11.7 is current —
     * bumped from the stale 2.11.4 pin that shipped a CRITICAL Alpine CVE,
     * confirmed live. Dockerfile.static also runs `apk upgrade` on top of
     * whatever this pin resolves to, so re-check this periodically rather
     * than relying on that alone to cover drift between tag rebuilds.
     */
    protected const CADDY_VERSION = '2.11.7';

    /**
     * Dev-server config for a STANDALONE Vite/Astro SPA, where the framework's
     * own dev server is the app rather than an asset pipeline beside Laravel.
     * Deliberately separate from hardenViteConfig(): that one rewrites
     * `inertia()` and targets the `vite.{app}` host, neither of which applies.
     */
    /**
     * Point a static framework's dev server at the host Traefik will proxy.
     *
     * Vite and Astro need it for different files: hardenStaticViteConfig() only
     * ever looked for vite.config.*, so an Astro project — whose config is
     * astro.config.mjs — was skipped silently and its dev server rejected every
     * proxied request. Docusaurus is webpack, not Vite, and takes its host and
     * polling from command flags instead (see devServerFlags()).
     */
    public function hardenStaticDevConfig(ConfigData $config): void
    {
        match ($config->framework) {
            AppFramework::ASTRO => $this->hardenAstroConfig($config),
            default => $this->hardenStaticViteConfig($config),
        };
    }

    /**
     * Inject the same server block into astro.config.mjs, nested under `vite`,
     * which is where Astro forwards Vite options.
     */
    public function hardenAstroConfig(ConfigData $config): void
    {
        $projectPath = $config->getPath();

        $configFile = collect(['astro.config.mjs', 'astro.config.ts', 'astro.config.js'])
            ->map(fn (string $name) => "{$projectPath}/{$name}")
            ->first(fn (string $path) => file_exists($path));

        if ($configFile === null) {
            return;
        }

        $content = (string) file_get_contents($configFile);
        $appHost = $config->getWebHost('local');
        $harden = view('k8s.static.astro-server', ['appHost' => $appHost])->render();

        // Recognise our own block structurally, so a re-run after `config:tld`
        // re-aligns the host instead of leaving HMR pointed at a dead name.
        if (str_contains($content, 'allowedHosts: [') && str_contains($content, 'usePolling: true')) {
            $content = preg_replace("/allowedHosts:\s*\['[^']*'\]/", "allowedHosts: ['{$appHost}']", $content, 1);
            $content = preg_replace("/(hmr:\s*\{(?:[^}]*?)host:\s*)'[^']*'/", "$1'{$appHost}'", $content, 1);
            file_put_contents($configFile, (string) $content);

            return;
        }

        // create-astro emits `defineConfig({});` — an empty object, so there is
        // no key to append after and a naive comma insert produces invalid JS.
        if (preg_match('/defineConfig\s*\(\s*\{\s*\}\s*\)/', $content)) {
            $content = preg_replace('/defineConfig\s*\(\s*\{\s*\}\s*\)/', "defineConfig({\n{$harden}})", $content, 1);
            file_put_contents($configFile, (string) $content);

            return;
        }

        if (preg_match('/(defineConfig\s*\(\s*\{)/', $content)) {
            $content = preg_replace('/(defineConfig\s*\(\s*\{)/', "$1\n{$harden}", $content, 1);
            file_put_contents($configFile, (string) $content);

            return;
        }

        // Hand-written config — advise, never rewrite.
        $this->laraKubeNewLine();
        $this->laraKubeWarn(" ⚠ ASTRO ADVISORY: Your {$configFile} looks custom.");
        $this->laraKubeLine('   For HMR through Traefik, your config needs:');
        $this->laraKubeNewLine();
        $this->laraKubeLine($harden);
        $this->laraKubeNewLine();
    }

    public function hardenStaticViteConfig(ConfigData $config): void
    {
        $projectPath = $config->getPath();
        $viteFile = file_exists("$projectPath/vite.config.ts")
            ? "$projectPath/vite.config.ts"
            : "$projectPath/vite.config.js";

        if (! file_exists($viteFile)) {
            return;
        }

        $content = (string) file_get_contents($viteFile);
        $appHost = $config->getWebHost('local');
        $harden = view('k8s.static.vite-server', [
            'appHost' => $appHost,
            'devPort' => $config->framework?->devServerPort() ?? 5173,
        ])->render();

        // Recognise our own managed block structurally rather than by hostname,
        // so a re-run after `config:tld` or a rename re-aligns the host instead
        // of leaving HMR pointed at a name that no longer resolves.
        $isManagedTemplate = str_contains($content, 'allowedHosts: [')
            && str_contains($content, 'strictPort: true')
            && str_contains($content, 'usePolling: true');

        if (! str_contains($content, 'server: {')) {
            // Blade strips the leading whitespace of a template's first line,
            // so re-indent it — this lands in a file the user reads and edits.
            $content = preg_replace('/(defineConfig\s*\(\s*\{)/', "$1\n    {$harden}", $content, 1);
            file_put_contents($viteFile, (string) $content);

            return;
        }

        if ($isManagedTemplate) {
            $content = preg_replace("/allowedHosts:\s*\['[^']*'\]/", "allowedHosts: ['{$appHost}']", $content, 1);
            $content = preg_replace("/(hmr:\s*\{\s*(?:\/\/[^\n]*\n\s*)*host:\s*)'[^']*'/", "$1'{$appHost}'", $content, 1);
            file_put_contents($viteFile, (string) $content);

            return;
        }

        // Custom config — advise, never rewrite.
        $this->laraKubeNewLine();
        $this->laraKubeWarn(" ⚠ VITE ADVISORY: Your {$viteFile} looks custom.");
        $this->laraKubeLine('   For HMR through Traefik, your `server` block needs:');
        $this->laraKubeNewLine();
        $this->laraKubeLine($harden);
        $this->laraKubeNewLine();
    }

    public function hardenViteConfig(ConfigData $config): void
    {
        $projectPath = $config->getPath();
        $viteFile = file_exists("$projectPath/vite.config.ts") ? "$projectPath/vite.config.ts" : "$projectPath/vite.config.js";

        if (! file_exists($viteFile)) {
            return;
        }

        $content = file_get_contents($viteFile);
        $viteHost = $config->getServiceHost('vite', 'local');

        // 1. Aggressive Cleanups (ONLY for new scaffolding)
        if ($config->isScaffolding) {
            $this->laraKubeInfo('Hardening Vite configuration for Kubernetes...');

            // Wayfinder is intentionally left in place. The asset build now runs
            // in the PHP image, so the Vite plugin can shell out to
            // `php artisan wayfinder:generate` itself — stripping it was only
            // necessary when the build ran in a pure-Node image with no PHP.

            // Disable Inertia SSR
            $content = preg_replace('/inertia\(\)/', 'inertia({ ssr: false })', $content);
        }

        // 2. Network Alignment. Recognise our own managed `server: {}` block by its
        // structural markers (not by hostname, which changes with the TLD/app name)
        // so re-running heal after `config:tld` or a rename re-aligns the host
        // instead of leaving it stale and merely advising.
        // The sentinel is authoritative; the three structural markers stay as the
        // legacy signal for configs written before it existed (every project
        // scaffolded up to now), so a re-run still realigns them instead of
        // demoting them to "custom" and merely advising.
        $isManagedTemplate = str_contains($content, self::VITE_MANAGED_SENTINEL)
            || (str_contains($content, 'cors: true')
                && str_contains($content, 'strictPort: true')
                && str_contains($content, "ignored: ['**/.infrastructure/volume_data/**']"));

        if (! str_contains($content, 'server: {')) {
            $harden = view('k8s.viteserver', ['viteHost' => $viteHost])->render();
            $content = preg_replace('/(defineConfig\s*\(\s*\{)/', "$1\n{$harden}", $content);
            file_put_contents($viteFile, $content);
        } elseif ($isManagedTemplate) {
            $content = preg_replace("/origin:\s*['\"][^'\"]+['\"]/", "origin: 'https://{$viteHost}'", $content, 1);
            $content = preg_replace("/(hmr:\s*\{\s*host:\s*)['\"][^'\"]+['\"]/", "$1'{$viteHost}'", $content, 1);

            // Realign allowedHosts on a rename/config:tld change; retrofit it
            // onto a managed config written before this key existed (every
            // project scaffolded before this fix) by inserting it right after
            // `strictPort: true,` — a key every managed block has, old or new.
            // Without this, Vite 6+ rejects every request through Traefik with
            // "Blocked request. This host is not allowed." even though
            // origin/hmr.host both look correctly aligned.
            $content = $this->ensureVitePolling($content);

            if (str_contains($content, 'allowedHosts:')) {
                $content = preg_replace("/allowedHosts:\s*\[[^\]]*\]/", "allowedHosts: ['{$viteHost}']", $content, 1);
            } else {
                $content = preg_replace(
                    "/^([ \t]*)strictPort:\s*true,[ \t]*$/m",
                    "$1strictPort: true,\n$1allowedHosts: ['{$viteHost}'],",
                    $content,
                    1,
                );
            }

            file_put_contents($viteFile, $content);
        } elseif (($merged = $this->mergeIntoViteServerBlock($content, $viteHost)) !== null) {
            // Laravel's Vite+ starter kits ship their OWN `server` block (a
            // watch.ignored list for .agents/.claude/.cursor/.junie/vendor), so
            // the "no server key" insert never fires and the config is not ours
            // either. Merge our keys in beside theirs rather than advising —
            // otherwise every new Laravel app silently loses HMR alignment.
            file_put_contents($viteFile, $this->ensureVitePolling($merged));
            $this->laraKubeInfo('Merged LaraKube HMR settings into the existing Vite server block.');
        } else {
            $harden = view('k8s.viteserver', ['viteHost' => $viteHost])->render();
            $this->laraKubeNewLine();
            $this->laraKubeWarn(" ⚠ VITE ADVISORY: Your {$viteFile} looks custom.");
            $this->laraKubeLine("   To ensure HMR works in Kubernetes, please ensure your 'server' block includes:");
            $this->laraKubeNewLine();
            $this->laraKubeLine($harden);
            $this->laraKubeNewLine();

            // The config is custom — stay hands-off (advise only, don't rewrite).
        }
    }

    /**
     * Pure: rewrite ASSET_URL to $target only when it's empty or a local
     * "*.dev.test" or "*.kube" value. Leaves a real asset host (CDN) or an absent
     * ASSET_URL untouched. Kept side-effect-free so the policy is unit-testable.
     */
    public function alignAssetUrlValue(string $content, string $target): string
    {
        if (! preg_match('/^#?\s*ASSET_URL=(.*)$/m', $content, $m)) {
            return $content; // not present — leave as-is
        }

        $current = trim($m[1]);
        $localTlds = array_map(fn ($t) => '.'.$t, GlobalConfigData::ALLOWED_TLDS);
        $isLocalValue = $current !== '' && (str_contains($current, '.dev.test') || collect($localTlds)->contains(fn ($t) => str_contains($current, $t)));
        if ($current !== '' && ! $isLocalValue) {
            return $content; // deliberate non-local value — don't clobber
        }

        return preg_replace('/^#?\s*ASSET_URL=.*$/m', 'ASSET_URL='.$target, $content, 1);
    }

    /** True when a tracked manifest's current content no longer matches its recorded hash. */
    public function manifestHandEdited(ConfigData $config, string $absPath, string $relPath): bool
    {
        $sigs = $this->loadManifestSigs($config);

        return is_file($absPath)
            && isset($sigs[$relPath])
            && hash('sha256', (string) file_get_contents($absPath)) !== $sigs[$relPath];
    }

    /**
     * Load the manifest-signature sidecar (relPath → sha256). Empty when absent.
     *
     * @return array<string, string>
     */
    public function loadManifestSigs(ConfigData $config): array
    {
        $path = $config->getK8sPath().'/.larakube-sigs.json';
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];

        return is_array($data) ? $data : [];
    }

    /**
     * Persist the manifest-signature sidecar (sorted, for a stable file).
     *
     * @param  array<string, string>  $sigs
     */
    public function saveManifestSigs(ConfigData $config, array $sigs): void
    {
        ksort($sigs);
        file_put_contents(
            $config->getK8sPath().'/.larakube-sigs.json',
            json_encode($sigs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
        );
    }

    /**
     * Merge our HMR keys into a `server` block somebody else wrote.
     *
     * Only keys the config does not already define are added, so a deliberate
     * user value always wins, and their watch.ignored entries are preserved —
     * ours is appended to the list rather than replacing it. Returns null when
     * the block cannot be parsed with confidence, which sends the caller back
     * to the hands-off advisory rather than risking a mangled config.
     */
    protected function mergeIntoViteServerBlock(string $content, string $viteHost): ?string
    {
        $start = strpos($content, 'server: {');
        if ($start === false) {
            return null;
        }

        $open = strpos($content, '{', $start);
        $close = $this->matchingBracePosition($content, $open);
        if ($close === null) {
            return null;
        }

        $body = substr($content, $open + 1, $close - $open - 1);
        $existing = $this->topLevelObjectKeys($body);

        // Indent from the `server:` line so the result matches the file's style.
        $lineStart = (int) strrpos(substr($content, 0, $start), "\n");
        $indent = str_repeat(' ', $start - $lineStart - 1);
        $inner = $indent.'    ';

        $additions = [];
        $managed = [
            'cors' => 'true',
            'origin' => "'https://{$viteHost}'",
            'host' => "'0.0.0.0'",
            'port' => '5173',
            'strictPort' => 'true',
            // Vite 6+ refuses any Host header that isn't localhost, so the
            // Traefik-proxied hostname must be declared here or every request
            // is rejected with "Blocked request. This host is not allowed."
            'allowedHosts' => "['{$viteHost}']",
        ];

        foreach ($managed as $key => $value) {
            if (! in_array($key, $existing, true)) {
                $additions[] = "{$inner}{$key}: {$value},";
            }
        }

        if (! in_array('hmr', $existing, true)) {
            $additions[] = "{$inner}hmr: {";
            $additions[] = "{$inner}    host: '{$viteHost}',";
            $additions[] = "{$inner}},";
        }

        $ignore = "'**/.infrastructure/volume_data/**'";

        if (! in_array('watch', $existing, true)) {
            $additions[] = "{$inner}watch: {";
            $additions[] = "{$inner}    ignored: [{$ignore}],";
            $additions[] = "{$inner}},";
        } elseif (! str_contains($body, $ignore)) {
            // Their watch block stays; our path joins their ignore list.
            $patched = preg_replace('/ignored:\s*\[/', "ignored: [\n{$inner}        {$ignore},", $body, 1);
            if ($patched === null || $patched === $body) {
                return null;
            }
            $body = $patched;
        }

        if ($additions === []) {
            return null;
        }

        array_unshift($additions, "{$inner}// ".self::VITE_MANAGED_SENTINEL);
        $newBody = "\n".implode("\n", $additions).$body;

        return substr($content, 0, $open + 1).$newBody.substr($content, $close);
    }

    /**
     * Make Vite poll for file changes inside LaraKube's `server.watch` block. File-change events
     * from the Mac don't reliably cross the VirtioFS mount into the cluster, so without polling Vite
     * keeps serving a stale module until something else nudges it. A block that already says
     * usePolling is left as it is.
     */
    protected function ensureVitePolling(string $content): string
    {
        $server = strpos($content, 'server: {');
        if ($server === false || str_contains(substr($content, $server), 'usePolling')) {
            return $content;
        }

        if (preg_match('/^([ \t]*)watch:\s*\{[ \t]*$/m', $content, $match, PREG_OFFSET_CAPTURE, $server) !== 1) {
            return $content;
        }

        $inner = $match[1][0].'    ';
        $at = $match[0][1] + strlen($match[0][0]);

        return substr($content, 0, $at)."\n{$inner}usePolling: true,\n{$inner}interval: 300,".substr($content, $at);
    }

    /** Index of the brace closing the one at $open, or null if unbalanced. */
    protected function matchingBracePosition(string $content, int $open): ?int
    {
        $depth = 0;
        $quote = null;
        $length = strlen($content);

        for ($i = $open; $i < $length; $i++) {
            $char = $content[$i];

            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
            } elseif ($char === '{') {
                $depth++;
            } elseif ($char === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * Keys declared at the top level of an object body — depth- and
     * string-aware, so `host:` nested inside `hmr: {}` or a colon inside
     * 'https://…' is not mistaken for one.
     *
     * @return list<string>
     */
    protected function topLevelObjectKeys(string $body): array
    {
        $keys = [];
        $depth = 0;
        $quote = null;
        $token = '';
        $length = strlen($body);

        for ($i = 0; $i < $length; $i++) {
            $char = $body[$i];

            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
                $token = '';

                continue;
            }

            if ($char === '{' || $char === '[' || $char === '(') {
                $depth++;
                $token = '';

                continue;
            }

            if ($char === '}' || $char === ']' || $char === ')') {
                $depth--;
                $token = '';

                continue;
            }

            if ($depth !== 0) {
                continue;
            }

            if ($char === ':') {
                if (preg_match('/([A-Za-z_$][\w$]*)\s*$/', $token, $matches) === 1) {
                    $keys[] = $matches[1];
                }
                $token = '';

                continue;
            }

            $token = $char === ',' ? '' : $token.$char;
        }

        return $keys;
    }

    /**
     * Align ASSET_URL in a cloud environment's env file (.env.<environment> —
     * production, staging, …) with that environment's web domain. Laravel's
     *
     * @vite prefixes asset URLs with ASSET_URL, so a leaked local "*.dev.test"
     * or local TLD value sends the deployed assets to the dev host (404 / unstyled).
     * Rewrites ONLY an empty or local value — never a deliberate CDN/asset host —
     * and is a no-op when ASSET_URL is absent (assets then resolve relative to
     * APP_URL, which is fine). Skips local. Narrow on purpose, like the APP_URL sync.
     */
    protected function alignEnvironmentAssetUrl(string $projectPath, string $environment, ?string $webHost): void
    {
        if (empty($webHost) || $environment === 'local') {
            return;
        }

        $envPath = $projectPath.'/.env.'.$environment;
        if (! file_exists($envPath)) {
            return;
        }

        $content = (string) file_get_contents($envPath);
        $aligned = $this->alignAssetUrlValue($content, 'https://'.$webHost);

        if ($aligned !== $content) {
            file_put_contents($envPath, $aligned);
        }
    }

    /**
     * Create `.env.<environment>` when it is missing: every key from `.env` and `.env.example`, valued
     * from `.env.example` (the app's committed defaults) and otherwise BLANK, never from `.env`, so no
     * local or test value reaches another environment; APP_NAME carries over. Then this environment's
     * computed values and a fresh APP_KEY of its own. Keys of services it takes from Plex Commons are
     * left out: `plex:join` writes them when it joins. Never touches an existing file.
     *
     * @return bool whether the file was created
     */
    protected function seedEnvironmentEnvFile(ConfigData $config, string $environment): bool
    {
        $projectPath = (string) $config->getPath();
        $envPath = $projectPath.'/.env.'.$environment;
        if ($environment === 'local' || file_exists($envPath)) {
            return false;
        }

        $plexKeys = array_flip((new EnvKeyClassifier($config, $environment))->plexManagedKeys());
        $local = $this->envFileLines($projectPath.'/.env');
        $defaults = $this->envFileLines($projectPath.'/.env.example');
        $lines = [];
        foreach (array_keys($local + $defaults) as $key) {
            if (isset($plexKeys[$key])) {
                continue;
            }
            // The app's name is the same everywhere and never secret, so it carries over.
            $lines[$key] = match (true) {
                $key === 'APP_NAME' => $local[$key] ?? $defaults[$key],
                isset($defaults[$key]) => $defaults[$key],
                default => $key.'=',
            };
        }
        file_put_contents($envPath, implode("\n", $lines)."\n");

        $values = array_diff_key($config->getAllEnvironmentVariables($environment), $plexKeys);
        foreach (array_keys($config->externalServiceEnvironmentKeys($environment)) as $key) {
            $values[$key] = '';
        }

        $this->syncEnvFile($projectPath, [
            ...$values,
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
        ], false, $environment);

        return true;
    }

    /**
     * Sync values into an environment's env file: `.env` for local, otherwise
     * `.env.<environment>` (seeded from the base .env if it doesn't exist yet).
     * Works for ANY environment — production, staging, preview, … — not just
     * production, so multi-environment projects are first-class.
     */
    protected function syncEnvFile(string $projectPath, array $values, bool $commented = false, string $environment = 'local'): void
    {
        $envFile = $environment === 'local' ? '.env' : '.env.'.$environment;
        $envPath = $projectPath.'/'.$envFile;

        // --- 🛡️ SECURITY: Locked File Protection ---
        // If the user has manually locked this file in .larakube.json, we stay hands-off.
        $config = method_exists($this, 'getProjectConfig') ? $this->getProjectConfig($projectPath) : null;
        if ($config?->isLocked($envFile)) {
            return;
        }

        if (! file_exists($envPath)) {
            // Seed a cloud env file from the base .env so it starts with a baseline.
            if ($environment !== 'local' && file_exists($projectPath.'/.env')) {
                copy($projectPath.'/.env', $envPath);
            } else {
                return;
            }
        }

        $lines = explode("\n", file_get_contents($envPath));
        $newLines = [];
        $processedKeys = [];

        foreach ($lines as $line) {
            $matched = false;
            foreach ($values as $key => $value) {
                if (preg_match("/^#?\s*{$key}=.*/", $line)) {
                    $prefix = $commented ? '# ' : '';
                    $newLines[] = "{$prefix}{$key}={$value}";
                    $processedKeys[] = $key;
                    $matched = true;
                    break;
                }
            }

            if (! $matched) {
                $newLines[] = $line;
            }
        }

        // Add keys that didn't exist in the original file
        foreach ($values as $key => $value) {
            if (! in_array($key, $processedKeys)) {
                $prefix = $commented ? '# ' : '';
                $newLines[] = "{$prefix}{$key}={$value}";
            }
        }

        $content = implode("\n", $newLines);
        file_put_contents($envPath, $content);

        // When updating the base .env, seed every configured cloud environment's
        // own env file from it (if missing) so later per-env syncs have a
        // baseline. Generalised from the old production-only auto-create.
        if ($environment === 'local' && $config) {
            foreach ($config->getCloudEnvironments() as $cloudEnv) {
                $cloudEnvPath = $projectPath.'/.env.'.$cloudEnv;
                if (! file_exists($cloudEnvPath)) {
                    file_put_contents($cloudEnvPath, $content);
                }
            }
        }
    }

    /**
     * Dockerfile.static + its Caddyfile.
     *
     * The build lives in the image rather than on the host for the same reason
     * Laravel's does (Dockerfile.php's `assets` stage): the host has no
     * node_modules and is not meant to — local dev installs into a PVC mounted
     * over /app/node_modules, because Vite ships Rolldown, a native binary that
     * must match the container's platform. Building on the host failed with
     * `sh: vite: command not found` even with npm installed.
     */
    protected function generateStaticDockerfiles(ConfigData $config): void
    {
        $projectPath = $config->getPath();
        $framework = $config->framework;

        if (! $config->isLocked('Dockerfile.static')) {
            file_put_contents("{$projectPath}/Dockerfile.static", view('docker.static', [
                'buildCommand' => $this->resolveBuildCommand($config),
                'outputDir' => $framework?->staticOutputDir() ?? 'dist',
                'bakesEnv' => $framework?->bakesEnvIntoBuild() ?? true,
                'caddyVersion' => self::CADDY_VERSION,
                'environment' => 'production',
            ])->render());
        }

        if (! $config->isLocked('Caddyfile')) {
            file_put_contents("{$projectPath}/Caddyfile", view('docker.caddyfile', [
                'multiPage' => $framework?->isMultiPageSite() ?? false,
                'redirects' => $this->staticSiteRedirects($config),
                'hsts' => $config->getHsts(),
            ])->render());
        }
    }

    /**
     * The project's `_redirects` rules (the Netlify / Cloudflare Pages format)
     * that Caddy can serve as plain redirects. Caddy ignores the file itself,
     * so without this every rule silently stops working after a move off Pages.
     *
     * @return list<array{from: string, to: string, status: int}>
     */
    protected function staticSiteRedirects(ConfigData $config): array
    {
        $publicDir = $config->framework?->staticPublicDir();
        $file = $config->getPath()."/{$publicDir}/_redirects";

        if ($publicDir === null || ! is_file($file)) {
            return [];
        }

        $redirects = [];
        $skipped = [];

        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $parts = preg_split('/\s+/', $line) ?: [];
            $status = (int) ($parts[2] ?? 301);

            // Splats, placeholders, rewrites (200) and proxying have no plain
            // redirect equivalent.
            $supported = count($parts) >= 2 && count($parts) <= 3
                && in_array($status, [301, 302, 303, 307, 308], true)
                && ! preg_match('/[*:!{}]/', $parts[0].$parts[1].($parts[2] ?? ''))
                && str_starts_with($parts[0], '/');

            if (! $supported) {
                $skipped[] = $line;

                continue;
            }

            $redirects[] = ['from' => $parts[0], 'to' => $parts[1], 'status' => $status];
        }

        if ($skipped !== []) {
            $this->laraKubeWarn("{$publicDir}/_redirects has rules the Caddyfile can't serve as plain redirects, so they were left out:");
            foreach ($skipped as $rule) {
                $this->line("  <fg=gray>{$rule}</>");
            }
        }

        return $redirects;
    }

    /**
     * The files generateDockerfiles() writes for this framework, for dry-run previews.
     *
     * @return list<string>
     */
    protected function plannedImageFiles(ConfigData $config): array
    {
        $framework = $config->framework;

        return match (true) {
            $framework?->isStaticSpa() => ['Dockerfile.static', 'Caddyfile', '.dockerignore'],
            $framework?->isServerApp() && ! View::exists($framework->dockerfileView()) => ['.dockerignore'],
            $framework === AppFramework::NEXTJS, $framework?->isServerApp() => [$framework->dockerfile(), '.dockerignore'],
            default => ["Dockerfile.php ({$config->getServerVariation()?->value})"],
        };
    }

    protected function generateDockerfiles(ConfigData $config): void
    {
        $projectPath = $config->getPath();

        // A static site gets its own image: the bundle is built in Node and
        // served by Caddy. Dockerfile.php would fatal here anyway — it dereferences
        // getServerVariation()->value and getPhpVersion()->value, both null.
        if ($config->framework?->isStaticSpa()) {
            $this->generateStaticDockerfiles($config);
            $this->generateDockerIgnore($config);
        } elseif ($config->framework === AppFramework::NEXTJS) {
            // Next.js is a Node SERVER, not PHP and not static: it builds the
            // standalone output and runs `node server.js`. Dockerfile.php would hit
            // the same null getPhpVersion()/getServerVariation() as static does.
            if (! $config->isLocked('Dockerfile.nextjs')) {
                $nextjsDockerfile = view('docker.nextjs', ['config' => $config])->render();
                file_put_contents("$projectPath/Dockerfile.nextjs", $nextjsDockerfile);
            }

            $this->generateDockerIgnore($config);
        } elseif ($config->framework?->isServerApp()) {
            // Dockerfile.php would fatal here: these frameworks have no
            // server variation or PHP version. Each gets its own image template
            // as it joins the server-app engine.
            $dockerfile = $config->framework->dockerfile();
            $view = $config->framework->dockerfileView();

            if (! View::exists($view)) {
                $this->laraKubeWarn("No production image template for {$config->framework->getLabel()} yet — {$dockerfile} was not generated.");
            } elseif (! $config->isLocked($dockerfile)) {
                file_put_contents("$projectPath/$dockerfile", view($view, [
                    'config' => $config,
                    'hasPrisma' => file_exists("$projectPath/prisma/schema.prisma"),
                ])->render());
            }

            $this->generateDockerIgnore($config);
        } else {
            if (! $config->isLocked('Dockerfile.php')) {
                file_put_contents("$projectPath/Dockerfile.php", PhpDockerfile::render($config));
            }

            $this->generateDockerIgnore($config);
        }

        // Always, framework or not: .infrastructure/ holds the local TLS
        // PRIVATE KEY, so skipping this would let it be committed.
        $this->hardenGitIgnore($config);
    }

    protected function hardenGitIgnore(ConfigData $config): void
    {
        $projectPath = $config->getPath();
        $gitIgnorePath = "$projectPath/.gitignore";

        if (! file_exists($gitIgnorePath)) {
            return;
        }

        $content = file_get_contents($gitIgnorePath);
        $rules = [
            '# LaraKube Local Infrastructure (Dynamic paths)',
            '.infrastructure/k8s/overlays/local',
            '.infrastructure/volume_data',
            '# Operator-specific cloud connection (server IP/SSH/key path) — never commit',
            '.larakube.local.json',
            '# LaraKube manifest fingerprints (reproducible — detects hand-edits, not for sharing)',
            '.infrastructure/k8s/.larakube-sigs.json',
            '# Local TLS leaf cert + PRIVATE KEY, reissued per machine — never commit',
            '.infrastructure/traefik/certificates',
            // `larakube env` adds `.env.*`, which ignores .env.production but not the base .env.
            // Every LaraKube project ignores .env too: one rule.
            '# Environment files — keep them local',
            '.env',
        ];

        // Line-exact, not str_contains(): a substring test sees an existing
        // `.env.*` and concludes `.env` is already covered, silently skipping
        // the narrower rule. Same trap for any rule that prefixes another.
        $existing = array_map('trim', explode("\n", $content));

        $toAdd = [];
        foreach ($rules as $rule) {
            if (! in_array(trim($rule), $existing, true)) {
                $toAdd[] = $rule;
            }
        }

        if (! empty($toAdd)) {
            $this->laraKubeInfo('Hardening .gitignore to exclude local infrastructure paths...');
            $newContent = trim($content)."\n\n".implode("\n", $toAdd)."\n";
            file_put_contents($gitIgnorePath, $newContent);
        }
    }

    protected function generateDockerIgnore(ConfigData $config): void
    {
        $projectPath = $config->getPath();
        $ignoreFile = view('docker.ignore', ['config' => $config])->render();
        file_put_contents("$projectPath/.dockerignore", $ignoreFile);
    }

    /**
     * Self-contained overlays for a static site. Deliberately no shared `base/`:
     * local runs the framework's own dev server for HMR while cloud runs Caddy
     * over an S3-published bundle, so the two environments have no workload in
     * common and a shared base would only exist to be patched away.
     */
    protected function generateStaticSiteManifests(ConfigData $config): void
    {
        $k8sPath = $config->getK8sPath();

        $render = function (string $stub, string $view, array $data) use ($config, $k8sPath): void {
            @mkdir(dirname("$k8sPath/$stub"), 0755, true);
            $this->writeManagedManifest(
                $config,
                "$k8sPath/$stub",
                ".infrastructure/k8s/{$stub}",
                view($view, $data)->render(),
            );
        };

        // --- local: the dev server itself. No S3, no Caddy, no build step. ---
        $localData = [
            'config' => $config,
            'namespace' => $config->getNamespace('local'),
            'host' => $config->getWebHost('local'),
            'devPort' => $config->framework->devServerPort() ?? 5173,
            // Resolved against the project's package.json here, not in the
            // blade: a template must not do filesystem I/O, and a missing
            // script has to fail generation loudly, not render a crashlooping
            // command.
            'devCommand' => $this->resolveDevServerCommand($config),
        ];
        $render('overlays/local/kustomization.yaml', 'k8s.static.local-kustomization', $localData);
        $render('overlays/local/dev-server.yaml', 'k8s.static.dev-server', $localData);

        // --- local/preview: the CLOUD workload, on the local cluster. ---
        // Same image, same Caddy, same Caddyfile as production; only the TLS
        // issuer and the hostname differ. `up --preview` applies this overlay
        // ALONGSIDE its parent, so the serving layer — SPA fallback, cache
        // headers, compression, security headers — can be exercised before it
        // ships, instead of only ever running in production.
        //
        // Its own host and its own resource names, deliberately: sharing them
        // with the dev server made `--preview` evict the thing you want to
        // compare against, and cost you the warm node_modules PVC on the way
        // back. Both run at once now.
        $render('overlays/local/preview/kustomization.yaml', 'k8s.static.preview-kustomization', $localData);
        $render('overlays/local/preview/caddy.yaml', 'k8s.static.caddy', [
            'config' => $config,
            'namespace' => $config->getNamespace('local'),
            'environment' => 'local',
            'hosts' => [$config->getServiceHost('preview', 'local')],
            'image' => $config->getName().':preview',
            'resourceName' => 'web-preview',
            'isPreview' => true,
            // A .test host can never pass an ACME challenge; Traefik serves the
            // LaraKube Local CA leaf here.
            'letsencrypt' => false,
        ]);

        // --- cloud: Caddy fronting the published bundle. ---
        foreach ($config->getCloudEnvironments() as $env) {
            $cloudData = [
                'config' => $config,
                'namespace' => $config->getNamespace($env),
                'environment' => $env,
                'hosts' => $config->getWebHosts($env),
                // Off unless the env opts in via ingressAnnotations. On breaks
                // ACME HTTP-01, leaving the host on Traefik's dev cert and
                // every request a Cloudflare 526.
            ];
            $render("overlays/$env/kustomization.yaml", 'k8s.static.cloud-kustomization', $cloudData);
            $render("overlays/$env/namespace.yaml", 'k8s.overlays.production.namespace', $cloudData);
            $render("overlays/$env/caddy.yaml", 'k8s.static.caddy', $cloudData);
        }
    }

    /**
     * Self-contained manifests for a Next.js Node server. Like the static path,
     * it shares no base with the PHP stack: local runs the framework's own dev
     * server (HMR, the same generic node pod the static frameworks use), while
     * `preview` and cloud run the standalone image behind a Service + Ingress.
     * $resourceName distinguishes the workloads (web-preview vs {name}-nextjs)
     * and each overlay's kustomize rewrites {name}:latest to its own tag.
     */
    protected function generateNextjsManifests(ConfigData $config): void
    {
        $k8sPath = $config->getK8sPath();

        $render = function (string $stub, string $view, array $data) use ($config, $k8sPath): void {
            @mkdir(dirname("$k8sPath/$stub"), 0755, true);
            $this->writeManagedManifest(
                $config,
                "$k8sPath/$stub",
                ".infrastructure/k8s/{$stub}",
                view($view, $data)->render(),
            );
        };

        // --- local: the framework's own dev server (HMR). The generic node pod
        // the static frameworks share — source bind-mounted, node_modules on a
        // PVC so a linux install survives a darwin-arm64 host. ---
        $localData = [
            'config' => $config,
            'namespace' => $config->getNamespace('local'),
            'host' => $config->getWebHost('local'),
            'devPort' => $config->framework->devServerPort() ?? 3000,
            'devCommand' => $this->resolveDevServerCommand($config),
        ];
        $render('overlays/local/kustomization.yaml', 'k8s.static.local-kustomization', $localData);
        $render('overlays/local/dev-server.yaml', 'k8s.static.dev-server', $localData);

        // The production workload (preview + cloud) reads DATABASE_URL/REDIS_URL
        // from a Secret built from the .env written at scaffold time. When the
        // project joined Plex Commons its DB + Redis live there, so we render
        // neither pod; --no-plex projects get a self-hosted DB + Redis pod.
        $env = $this->readDotEnv($config->getPath().'/.env');
        $selfHosted = $config->getPlex('local') === [];
        $database = $config->getDatabase() ?? DatabaseDriver::POSTGRESQL;
        $secrets = array_filter([
            'DATABASE_URL' => $env['DATABASE_URL'] ?? null,
            'REDIS_URL' => $env['REDIS_URL'] ?? null,
            'DB_DATABASE' => $selfHosted ? ($env['DB_DATABASE'] ?? null) : null,
            'DB_USERNAME' => $selfHosted ? ($env['DB_USERNAME'] ?? null) : null,
            'DB_PASSWORD' => $selfHosted ? ($env['DB_PASSWORD'] ?? null) : null,
        ], fn ($v): bool => $v !== null && $v !== '');

        $renderProd = function (string $dir, array $data) use ($render, $config, $secrets, $selfHosted, $database): void {
            $render("$dir/deployment.yaml", 'k8s.nextjs.deployment', $data);
            $render("$dir/service.yaml", 'k8s.nextjs.service', $data);
            $render("$dir/ingress.yaml", 'k8s.nextjs.ingress', $data);
            $render("$dir/secret.yaml", 'k8s.nextjs.secret', ['config' => $config, 'secrets' => $secrets]);
            if ($selfHosted) {
                $render("$dir/redis.yaml", 'k8s.redis.deployment', ['config' => $config, 'driver' => CacheDriver::REDIS]);
                $render("$dir/database.yaml", 'k8s.nextjs.database', ['config' => $config, 'driver' => $database]);
            }
        };

        // --- local/preview: the CLOUD workload (standalone image) on the local
        // cluster, so `preview:up` can rehearse production serving. web-preview
        // resource names, {name}:preview image. ---
        $previewData = [
            'config' => $config,
            'namespace' => $config->getNamespace('local'),
            'environment' => 'local',
            'resourceName' => 'web-preview',
            'hosts' => [$config->getServiceHost('preview', 'local')],
            'selfHosted' => $selfHosted,
        ];
        $render('overlays/local/preview/kustomization.yaml', 'k8s.nextjs.preview-kustomization', $previewData);
        $renderProd('overlays/local/preview', $previewData);

        // --- cloud: the standalone image behind a Service + Ingress, one
        // overlay per non-local environment. ---
        foreach ($config->getCloudEnvironments() as $cloudEnv) {
            $cloudData = [
                'config' => $config,
                'namespace' => $config->getNamespace($cloudEnv),
                'environment' => $cloudEnv,
                'resourceName' => $config->getName().'-nextjs',
                'hosts' => $config->getWebHosts($cloudEnv),
                'selfHosted' => $selfHosted,
            ];
            $render("overlays/$cloudEnv/kustomization.yaml", 'k8s.nextjs.cloud-kustomization', $cloudData);
            $render("overlays/$cloudEnv/namespace.yaml", 'k8s.overlays.production.namespace', $cloudData);
            $renderProd("overlays/$cloudEnv", $cloudData);
        }
    }

    /**
     * Manifests for a server-app framework (see AppFramework::isServerApp()).
     *
     * - local: the framework's own dev server with the source bind-mounted
     *   (frameworks with a dev script), or the built local runtime image.
     * - local/preview: the production image on the local cluster, with a
     *   Secret built from the local .env (the local overlay is gitignored).
     * - cloud: Deployment + Service + Ingress per environment. No Secret is
     *   rendered, because these files are committed; runtime env comes from
     *   `larakube dotenv:push`. Databases and caches are expected to come from
     *   Plex Commons or a managed service.
     */
    protected function generateServerAppManifests(ConfigData $config): void
    {
        $k8sPath = $config->getK8sPath();
        $framework = $config->framework;

        $render = function (string $stub, string $view, array $data) use ($config, $k8sPath): void {
            @mkdir(dirname("$k8sPath/$stub"), 0755, true);
            $this->writeManagedManifest(
                $config,
                "$k8sPath/$stub",
                ".infrastructure/k8s/{$stub}",
                view($view, $data)->render(),
            );
        };

        // Only frameworks that name their dev script get the Node dev pod; the
        // rest have no local dev workload until their slice adds one.
        if ($framework->usesNpm() && $framework->devServerScriptCandidates() !== []) {
            $localData = [
                'config' => $config,
                'namespace' => $config->getNamespace('local'),
                'host' => $config->getWebHost('local'),
                'devPort' => $framework->devServerPort() ?? $framework->containerPort(),
                'devCommand' => $this->resolveDevServerCommand($config),
            ];
            $render('overlays/local/kustomization.yaml', 'k8s.static.local-kustomization', $localData);
            $render('overlays/local/dev-server.yaml', 'k8s.static.dev-server', $localData);
        }

        $env = $this->readDotEnv($config->getPath().'/.env');
        $envSecret = $config->getName().'-'.$framework->value.'-secrets';
        $migrate = $framework->migrateCommand(file_exists($config->getPath().'/prisma/schema.prisma'));
        $workerCommand = $framework->runsQueueWorkers($config)
            ? $framework->consoleCommand('queue:work')
            : null;
        $schedulerCommand = $framework->runsScheduler($config)
            ? $framework->consoleCommand('schedule:run')
            : null;
        $database = $config->getDatabase();
        // DB_CONNECTION is left out: in Laravel Go and Rust it must name one of the app's own
        // connections, and the scaffold's default connection comes from DATABASE_URL instead.
        $previewDatabaseEnvironment = $framework->usesDatabaseUrl()
            ? array_diff_key($database?->getEnvironmentVariables($config, 'local') ?? [], ['DB_CONNECTION' => true])
            : [];
        $hasInClusterDatabase = fn (string $environment): bool => $framework->usesDatabaseUrl()
            && $database !== null
            && $database !== DatabaseDriver::SQLITE
            && ! in_array($database->value, $config->getExternallyHosted($environment), true);
        $hasInClusterRedis = fn (string $environment): bool => in_array(CacheDriver::REDIS, $config->getCacheDrivers(), true)
            && ! in_array(CacheDriver::REDIS->value, $config->getExternallyHosted($environment), true);
        $renderDatabase = function (string $directory, string $environment, ?string $secretName) use ($config, $database, $framework, $render): void {
            if ($database === null) {
                return;
            }

            if ($database === DatabaseDriver::SQLITE) {
                $render("$directory/sqlite-pvc.yaml", 'k8s.server.sqlite-pvc', [
                    'config' => $config,
                    'environment' => $environment,
                ]);

                return;
            }

            if (! $framework->usesDatabaseUrl() || in_array($database->value, $config->getExternallyHosted($environment), true)) {
                return;
            }

            $workloadView = $database->getWorkloadViewName();
            $volumesView = $database->getStorageViewName();
            if ($workloadView === null || $volumesView === null) {
                return;
            }

            $render("$directory/database.yaml", $workloadView, [
                'config' => $config,
                'driver' => $database,
                'envSecret' => $secretName,
            ]);
            $render("$directory/database-volumes.yaml", $volumesView, [
                'config' => $config,
                'driver' => $database,
                'environment' => $environment,
            ]);
        };
        $renderRedis = function (string $directory, bool $selfHosted) use ($config, $render): void {
            if ($selfHosted) {
                $render("$directory/redis.yaml", 'k8s.redis.deployment', [
                    'config' => $config,
                    'driver' => CacheDriver::REDIS,
                ]);
            }
        };

        $previewData = [
            'config' => $config,
            'namespace' => $config->getNamespace('local'),
            'environment' => 'local',
            'resourceName' => 'web-preview',
            'hosts' => [$config->getServiceHost('preview', 'local')],
            'envSecret' => $envSecret,
            'migrate' => $migrate,
            'workerCommand' => $workerCommand,
            'schedulerCommand' => $schedulerCommand,
            'workerName' => 'worker-preview',
            'schedulerName' => 'scheduler-preview',
            'webServiceName' => 'web-preview',
            'waitForDatabase' => $hasInClusterDatabase('local'),
            'waitForRedis' => $hasInClusterRedis('local'),
            'selfHostedDatabase' => $hasInClusterDatabase('local'),
            'selfHostedRedis' => $hasInClusterRedis('local'),
        ];
        $render('overlays/local/preview/kustomization.yaml', 'k8s.server.preview-kustomization', $previewData);
        $render('overlays/local/preview/deployment.yaml', 'k8s.server.deployment', $previewData);
        $renderDatabase('overlays/local/preview', 'local', $envSecret);
        $renderRedis('overlays/local/preview', $hasInClusterRedis('local'));
        if ($workerCommand !== null) {
            $render('overlays/local/preview/worker-deployment.yaml', 'k8s.server.worker-deployment', $previewData);
        }
        if ($schedulerCommand !== null) {
            $render('overlays/local/preview/scheduler-cronjob.yaml', 'k8s.server.scheduler-cronjob', $previewData);
        }
        $render('overlays/local/preview/service.yaml', 'k8s.server.service', $previewData);
        $render('overlays/local/preview/ingress.yaml', 'k8s.server.ingress', $previewData);
        $render('overlays/local/preview/secret.yaml', 'k8s.server.secret', [
            'envSecret' => $envSecret,
            'secrets' => array_merge(
                $previewDatabaseEnvironment,
                array_filter($env, fn ($value): bool => $value !== ''),
            ),
        ]);

        // `up` applies overlays/local and imports {name}:local. Frameworks
        // without a local dev-server overlay need this runtime workload there;
        // preview:up continues to use the separate {name}:preview overlay.
        if ($framework->devServerScriptCandidates() === []) {
            $localData = [
                ...$previewData,
                'resourceName' => $framework->workloadName((string) $config->getName()),
                'hosts' => $config->getWebHosts('local'),
                'workerName' => $config->getName().'-'.$framework->value.'-worker',
                'schedulerName' => $config->getName().'-'.$framework->value.'-scheduler',
                'webServiceName' => $framework->workloadName((string) $config->getName()),
                'waitForRedis' => $hasInClusterRedis('local'),
                'selfHostedRedis' => $hasInClusterRedis('local'),
            ];
            $fromSource = $config->runsFromSource();
            if ($fromSource) {
                $this->renderSourceWorkloads($config, $localData, $render);
            } else {
                $render('overlays/local/kustomization.yaml', 'k8s.server.local-kustomization', $localData);
                $render('overlays/local/deployment.yaml', 'k8s.server.deployment', $localData);
                $render('overlays/local/service.yaml', 'k8s.server.service', $localData);
                $render('overlays/local/ingress.yaml', 'k8s.server.ingress', $localData);
            }
            if (! $fromSource || $database !== DatabaseDriver::SQLITE) {
                $renderDatabase('overlays/local', 'local', $envSecret);
            }
            $renderRedis('overlays/local', $hasInClusterRedis('local'));
            if ($workerCommand !== null && ! $fromSource) {
                $render('overlays/local/worker-deployment.yaml', 'k8s.server.worker-deployment', $localData);
            }
            if ($schedulerCommand !== null && ! $fromSource) {
                $render('overlays/local/scheduler-cronjob.yaml', 'k8s.server.scheduler-cronjob', $localData);
            }
            $render('overlays/local/secret.yaml', 'k8s.server.secret', [
                'envSecret' => $envSecret,
                'secrets' => array_merge(
                    $previewDatabaseEnvironment,
                    array_filter($env, fn ($value): bool => $value !== ''),
                ),
            ]);
        }

        foreach ($config->getCloudEnvironments() as $cloudEnv) {
            $cloudData = [
                'config' => $config,
                'namespace' => $config->getNamespace($cloudEnv),
                'environment' => $cloudEnv,
                'resourceName' => $framework->workloadName((string) $config->getName()),
                'hosts' => $config->getWebHosts($cloudEnv),
                'envSecret' => null,
                'migrate' => $migrate,
                'workerCommand' => $workerCommand,
                'schedulerCommand' => $schedulerCommand,
                'workerName' => $config->getName().'-'.$framework->value.'-worker',
                'schedulerName' => $config->getName().'-'.$framework->value.'-scheduler',
                'webServiceName' => $framework->workloadName((string) $config->getName()),
                'waitForDatabase' => $hasInClusterDatabase($cloudEnv),
                'waitForRedis' => $hasInClusterRedis($cloudEnv),
                'selfHostedDatabase' => $hasInClusterDatabase($cloudEnv),
                'selfHostedRedis' => $hasInClusterRedis($cloudEnv),
            ];
            $render("overlays/$cloudEnv/kustomization.yaml", 'k8s.server.cloud-kustomization', $cloudData);
            $render("overlays/$cloudEnv/namespace.yaml", 'k8s.overlays.production.namespace', $cloudData);
            $render("overlays/$cloudEnv/deployment.yaml", 'k8s.server.deployment', $cloudData);
            $renderDatabase("overlays/$cloudEnv", $cloudEnv, null);
            $renderRedis("overlays/$cloudEnv", $hasInClusterRedis($cloudEnv));
            if ($workerCommand !== null) {
                $render("overlays/$cloudEnv/worker-deployment.yaml", 'k8s.server.worker-deployment', $cloudData);
            }
            if ($schedulerCommand !== null) {
                $render("overlays/$cloudEnv/scheduler-cronjob.yaml", 'k8s.server.scheduler-cronjob', $cloudData);
            }
            $render("overlays/$cloudEnv/service.yaml", 'k8s.server.service', $cloudData);
            $render("overlays/$cloudEnv/ingress.yaml", 'k8s.server.ingress', $cloudData);
        }
    }

    /**
     * Minimal KEY=VALUE reader for pulling scaffold-time connection strings out
     * of a project's .env. Returns [] when the file is absent.
     *
     * @return array<string, string>
     */
    protected function readDotEnv(string $file): array
    {
        if (! is_file($file)) {
            return [];
        }

        $vars = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) file_get_contents($file)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
                $value = substr($value, 1, -1);
            }
            if ($key !== '') {
                $vars[$key] = $value;
            }
        }

        return $vars;
    }

    /**
     * Turn on the Laravel Rust crate features the blueprint's drivers need.
     */
    protected function ensureRustCrateFeatures(ConfigData $config): void
    {
        $path = $config->getPath().'/Cargo.toml';
        if (! is_file($path) || $config->isLocked('Cargo.toml')) {
            return;
        }

        $current = (string) file_get_contents($path);
        $features = RustCrateFeatures::required($config);
        $updated = RustCrateFeatures::enable($current, $features);

        if ($updated === null) {
            $this->laraKubeWarn('Could not find the laravel-rust dependency in Cargo.toml. Enable these features on it by hand: '.implode(', ', $features).'.');

            return;
        }

        if ($updated !== $current) {
            file_put_contents($path, $updated);
        }
    }

    /**
     * Trust the ingress proxy in a Laravel Rust app, for the same reason as ensureTrustedProxies():
     * the ingress ends TLS and forwards plain HTTP, so without it every absolute URL the app builds
     * from the request (sign-in redirects, signed links) starts with http://.
     */
    protected function ensureRustTrustedProxies(ConfigData $config): void
    {
        $path = $config->getPath().'/src/app.rs';
        if (! is_file($path) || $config->isLocked('src/app.rs')) {
            return;
        }

        $content = (string) file_get_contents($path);

        if (str_contains($content, 'trust_proxies')) {
            return;
        }

        $pattern = '/^([ \t]*)\.with_middleware\(\|\s*(\w+)\s*,\s*\w+\s*\|\s*\{[ \t]*$/m';

        if (preg_match($pattern, $content, $match) !== 1) {
            $this->laraKubeWarn('Could not trust the ingress proxy automatically: src/app.rs has no recognisable with_middleware() block.');
            $this->laraKubeLine('  <fg=gray>Add</> <fg=cyan>middleware.trust_proxies(["*"]);</> <fg=gray>inside it, or sign-in redirects will use http://.</>');

            return;
        }

        $this->laraKubeInfo('Trusting the ingress proxy in src/app.rs...');

        $indent = $match[1].'    ';
        $injection = $match[0]."\n{$indent}// The ingress ends TLS; the pod itself receives plain HTTP.\n{$indent}{$match[2]}.trust_proxies([\"*\"]);";

        file_put_contents($path, preg_replace_callback($pattern, fn (): string => $injection, $content, 1));
    }

    /**
     * Generate Bedrock's salts once per env file. Only a salt that is absent, empty or
     * still Bedrock's placeholder is written, so a re-run never logs anyone out; a cloud
     * env file's salt copied from .env is replaced, so environments never share cookies.
     */
    protected function seedBedrockSalts(ConfigData $config): void
    {
        $keys = ['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'];
        $path = $config->getPath();
        $local = [];

        foreach (['local', ...$config->getCloudEnvironments()] as $environment) {
            $file = $path.'/'.($environment === 'local' ? '.env' : '.env.'.$environment);

            if (! is_file($file)) {
                continue;
            }

            $current = $this->readDotEnv($file);
            $generated = [];

            foreach ($keys as $key) {
                $value = $current[$key] ?? '';
                $inherited = $environment !== 'local' && $value === ($local[$key] ?? null);

                if ($value === '' || $value === 'generateme' || $inherited) {
                    $generated[$key] = bin2hex(random_bytes(32));
                }
            }

            if ($generated !== []) {
                $this->syncEnvFile($path, $generated, false, $environment);
            }

            if ($environment === 'local') {
                $local = $this->readDotEnv($file);
            }
        }
    }

    protected function generateK8sManifests(ConfigData $config): void
    {
        $config->resolveDependencies();

        $appName = $config->getName();
        $k8sPath = $config->getK8sPath();
        @mkdir($config->getInfrastructurePath(), 0755, true);
        @mkdir("$k8sPath/base", 0755, true);
        @mkdir("$k8sPath/overlays/local", 0755, true);
        @mkdir("$k8sPath/overlays/production", 0755, true);

        // 0. Copy certificates for local development (e.g. for Vite HTTPS)
        $projectCertsPath = $config->getPath().'/.infrastructure/traefik/certificates';
        @mkdir($projectCertsPath, 0755, true);
        $this->ensureAppCertExists($config->getName(), $config->getLocalTld(), $config->getEnvironment('local')?->additionalWebHosts ?? []);
        @copy($this->getAppCertPath($config->getName()), "$projectCertsPath/local-dev.pem");
        @copy($this->getAppKeyPath($config->getName()), "$projectCertsPath/local-dev-key.pem");
        @copy($this->getLocalCaCertPath(), "$projectCertsPath/local-ca.pem");

        $this->laraKubeInfo('Generating Kubernetes manifests...');

        // Static sites share none of the Laravel stack's stubs — no PHP
        // Deployment, no config/secret split, no image to roll. They get their
        // own self-contained overlays instead (no shared base), so `larakube up`
        // and applyScopedDeploy() can `kustomize build overlays/{env}` directly.
        if ($config->framework?->isStaticSpa()) {
            $this->generateStaticSiteManifests($config);
            $this->renderExtraServices($config);

            return;
        }

        // Next.js is a Node SERVER: local runs its own dev server (HMR), cloud
        // runs the standalone image. Like static, it shares nothing with the PHP
        // base stack — and it must be routed out of it, since k8s.base.deployment
        // dereferences the null getServerVariation() Next.js has no value for.
        if ($config->framework === AppFramework::NEXTJS) {
            $this->generateNextjsManifests($config);
            $this->renderExtraServices($config);

            return;
        }

        if ($config->framework?->isServerApp()) {
            $this->generateServerAppManifests($config);
            $this->renderExtraServices($config);

            return;
        }

        // 1. Generate consolidated core stubs (Stacked Architecture).
        // Cloud overlays (production, staging, qa, …) all share the same
        // environment-parameterized templates that live under
        // resources/views/k8s/overlays/production — they're rendered once per
        // cloud environment with that env's namespace + environment context.
        $cloudEnvs = $config->getCloudEnvironments();

        $baseStubs = [
            'base/kustomization.yaml',
            'base/laravel.yaml',
        ];

        $localStubs = [
            'overlays/local/kustomization.yaml',
            'overlays/local/infrastructure.yaml',
            'overlays/local/patches.yaml',
            'overlays/local/config-patch.yaml',
        ];
        if ($config->getFrontend()?->requiresNodePod()) {
            $localStubs[] = 'overlays/local/node-deployment.yaml';
        }

        $cloudStubFiles = [
            'kustomization.yaml',
            'namespace.yaml',
            'deployment-patch.yaml',
            'ingress-patch.yaml',
            'config-patch.yaml',
        ];

        $binaryPath = realpath($_SERVER['argv'][0]) ?: '/usr/local/bin/larakube';
        $workspacePath = dirname($config->getPath());

        $renderStub = function (string $stub, string $environment, string $namespace, string $viewName) use ($config, $k8sPath, $binaryPath, $workspacePath): void {
            $command = $config->getServerVariation()?->getStartCommand($environment === 'local') ?? '[]';
            $content = view($viewName, [
                'config' => $config,
                'namespace' => $namespace,
                'environment' => $environment,
                'command' => $command,
                'binaryPath' => $binaryPath,
                'workspacePath' => $workspacePath,
            ])->render();

            $this->writeManagedManifest($config, "$k8sPath/$stub", ".infrastructure/k8s/{$stub}", $content);
        };

        // Base layer (environment-agnostic; rendered with the local command
        // context and the bare app namespace, matching prior behaviour).
        foreach ($baseStubs as $stub) {
            $renderStub($stub, 'local', $appName, 'k8s.'.str_replace(['/', '.yaml'], ['.', ''], $stub));
        }

        // Local overlay.
        foreach ($localStubs as $stub) {
            $renderStub($stub, 'local', $config->getNamespace('local'), 'k8s.'.str_replace(['/', '.yaml'], ['.', ''], $stub));
        }

        // Cloud overlays — one directory per non-local environment. Namespace
        // is resolved per env (getNamespace), so a managed-cluster env can
        // land in an existing namespace instead of the derived {name}-{env}.
        foreach ($cloudEnvs as $env) {
            @mkdir("$k8sPath/overlays/$env", 0755, true);
            foreach ($cloudStubFiles as $file) {
                $stub = "overlays/$env/$file";
                $viewName = 'k8s.overlays.production.'.str_replace('.yaml', '', $file);
                $renderStub($stub, $env, $config->getNamespace($env), $viewName);
            }
        }

        // Per-env ServiceAccount (e.g. IRSA on EKS) — only when the env opts
        // in. User app pods have no SA by default, so this is purely additive.
        foreach ($cloudEnvs as $env) {
            if ($config->getServiceAccount($env)) {
                $renderStub("overlays/$env/serviceaccount.yaml", $env, $config->getNamespace($env), 'k8s.overlays.production.serviceaccount');
                $this->appendToKustomization($k8sPath, "overlays/$env", 'serviceaccount.yaml');
            }
        }

        // Public websocket route. Echo connects the BROWSER straight to Reverb
        // (VITE_REVERB_HOST), so the ClusterIP alone leaves the configured
        // reverb host resolving to nothing. Local gets its ingress from
        // LaravelFeature's `local` bucket; cloud is per-env because the host is
        // per-env — and is skipped when the env has no reverb host configured,
        // since an Ingress with an empty host would swallow all traffic.
        foreach ($cloudEnvs as $env) {
            if (! $config->hasFeature(LaravelFeature::REVERB, $env)) {
                continue;
            }

            if (! $config->getHost($env, 'reverb')) {
                continue;
            }

            $renderStub("overlays/$env/reverb-ingress.yaml", $env, $config->getNamespace($env), 'k8s.overlays.production.reverb-ingress');
            $this->appendToKustomization($k8sPath, "overlays/$env", 'reverb-ingress.yaml');
        }

        foreach ($cloudEnvs as $env) {
            $this->syncVpnPathManifests($config, $env);
        }

        // App storage PVCs live in each environment's overlay (not base), so
        // their accessMode can follow that env's deployment strategy
        // (ReadWriteOnce for single-node, ReadWriteMany for multi-node-HA).
        foreach (array_merge(['local'], $cloudEnvs) as $env) {
            // Multi-node WITHOUT sharedStorage uses a per-pod emptyDir (no shared
            // PVC), so skip app-volumes there. Single-node, or multi-node+shared
            // (RWX on NFS), still gets the PVC.
            if ($config->getStrategy($env) === DeploymentStrategy::MULTI_NODE_HA && ! $config->usesSharedStorage($env)) {
                continue;
            }
            @mkdir("$k8sPath/overlays/$env", 0755, true);
            $renderStub("overlays/$env/app-volumes.yaml", $env, $config->getNamespace($env), 'k8s.base.volumes');
        }

        // 2. APPLY ACTIONS (write component-owned manifest files to disk)
        foreach ($config->getComponents() as $pod) {
            if ($pod instanceof HasKubernetesFiles) {
                $pod->updateK8s($config);
            }
        }

        // 3. SYNCHRONIZED REGISTRATION (Explicit Deduplication)
        // Base is environment-agnostic — collected from the full component set.
        // Local honours `managed` exactly like the cloud overlays below (skip +
        // emit a delete-patch) — a Plex-joined service must actually stop
        // deploying locally on `up`, not just skip volumes while the base
        // Deployment keeps coming back regardless of managed status.
        $managedLocal = $config->getExternallyHosted('local');
        $base = $local = $localPatches = [];
        foreach ($config->getComponents() as $pod) {
            if (! $pod instanceof HasKubernetesFiles) {
                continue;
            }

            $files = $pod->getManifestFiles($config);
            $base = array_merge($base, $files['base'] ?? []);

            if (in_array($pod->value, $managedLocal, true)) {
                if ($pod instanceof RemovableWhenManaged) {
                    $this->writeManagedDeletePatch($k8sPath, 'local', $pod, $config);
                }

                continue;
            }

            $local = array_merge($local, $files['local'] ?? []);
            $localPatches = array_merge($localPatches, $files['patches'] ?? []);
        }

        foreach (array_unique($base) as $file) {
            $this->appendToKustomization($k8sPath, 'base', $file);
        }
        foreach (array_unique($local) as $file) {
            $this->appendToKustomization($k8sPath, 'overlays/local', $file);
        }
        foreach (array_unique($localPatches) as $file) {
            $this->appendToKustomization($k8sPath, 'overlays/local', $file, 'patches');
        }

        // Cloud overlays — registered per environment, honouring per-env
        // feature filtering (getComponents($env)) and skipping services that
        // are externally managed in that env.
        foreach ($cloudEnvs as $env) {
            $managed = $config->getExternallyHosted($env);
            $cloudFiles = [];

            foreach ($config->getComponents($env) as $pod) {
                if (! $pod instanceof HasKubernetesFiles) {
                    continue;
                }

                // Externally managed in this env: don't register its cloud
                // volumes, and emit a delete-patch so its base Deployment/
                // Service is removed from this overlay too (local gets the
                // same treatment above, keyed off managed('local') instead).
                if (in_array($pod->value, $managed, true)) {
                    if ($pod instanceof RemovableWhenManaged) {
                        $this->writeManagedDeletePatch($k8sPath, $env, $pod, $config);
                    }

                    continue;
                }

                $files = $pod->getManifestFiles($config);
                $cloudFiles = array_merge($cloudFiles, $files['cloud'] ?? []);
            }

            foreach (array_unique($cloudFiles) as $file) {
                $this->appendToKustomization($k8sPath, "overlays/$env", $file);
            }
            $this->appendToKustomization($k8sPath, "overlays/$env", 'ingress-patch.yaml', 'patches');
        }

        // Register the per-env app storage PVCs (single-node, or multi-node+shared;
        // multi-node default has no shared PVC).
        foreach (array_merge(['local'], $cloudEnvs) as $env) {
            if ($config->getStrategy($env) === DeploymentStrategy::MULTI_NODE_HA && ! $config->usesSharedStorage($env)) {
                continue;
            }
            $this->appendToKustomization($k8sPath, "overlays/$env", 'app-volumes.yaml');
        }

        // Multi-node: app pods can't share a ReadWriteOnce volume across nodes, so
        // swap the shared storage PVC for a per-pod emptyDir (state externalizes —
        // see GuardsSharedStorage). Targeted by pod NAME so service pods
        // (postgres/redis/seaweedfs) keep their own data PVCs untouched.
        foreach ($cloudEnvs as $env) {
            // Only the default multi-node path (no sharedStorage) swaps to emptyDir;
            // sharedStorage envs keep the shared RWX PVC instead.
            if ($config->getStrategy($env) !== DeploymentStrategy::MULTI_NODE_HA || $config->usesSharedStorage($env)) {
                continue;
            }

            $features = $config->getFeatures($env);
            $deploymentPods = ['web'];
            foreach ([[LaravelFeature::HORIZON, 'horizon'], [LaravelFeature::QUEUES, 'queues'], [LaravelFeature::REVERB, 'reverb']] as [$feature, $pod]) {
                if (in_array($feature, $features, true)) {
                    $deploymentPods[] = $pod;
                }
            }

            $renderStub("overlays/$env/storage-emptydir.yaml", $env, $config->getNamespace($env), 'k8s.overlays.production.storage-emptydir');
            $this->appendTargetedPatch($k8sPath, "overlays/$env", 'storage-emptydir.yaml', 'Deployment', '^('.implode('|', $deploymentPods).')$');

            if (in_array(LaravelFeature::TASK_SCHEDULING, $features, true)) {
                $renderStub("overlays/$env/storage-emptydir-cronjob.yaml", $env, $config->getNamespace($env), 'k8s.overlays.production.storage-emptydir-cronjob');
                $this->appendTargetedPatch($k8sPath, "overlays/$env", 'storage-emptydir-cronjob.yaml', 'CronJob', '^scheduler$');
            }
        }

        $this->renderExtraServices($config);
    }

    /**
     * Writes each extra service (ADR 0066) into every environment's overlay, and removes the file
     * of a service that is no longer declared. Runs after the framework's own manifests, for every
     * framework, because each overlay's kustomization is written fresh before it.
     */
    protected function renderExtraServices(ConfigData $config): void
    {
        $k8sPath = $config->getK8sPath();
        $services = $config->getServices();

        foreach ($config->getEnvironments() as $env) {
            if (! is_file("$k8sPath/overlays/$env/kustomization.yaml")) {
                continue;
            }

            $kept = [];
            foreach ($services as $service) {
                $file = "service-{$service->name}.yaml";
                $kept[] = $file;
                $content = view('k8s.service.workload', [
                    'config' => $config,
                    'service' => $service,
                    'environment' => $env,
                    'env' => $service->envFor($config, $env),
                    'host' => $service->host($config, $env),
                    // On one server Traefik issues the certificate itself; elsewhere the cluster's own issuer does.
                    'issuesOwnCertificate' => $env !== 'local'
                        && $config->getStrategy($env) === DeploymentStrategy::SINGLE_NODE
                        && ! ($config->environments[$env]->offline ?? false),
                ])->render();

                $this->writeManagedManifest($config, "$k8sPath/overlays/$env/$file", ".infrastructure/k8s/overlays/$env/$file", $content);
                $this->appendToKustomization($k8sPath, "overlays/$env", $file);
            }

            foreach (glob("$k8sPath/overlays/$env/service-*.yaml") ?: [] as $stale) {
                if (! in_array(basename($stale), $kept, true) && ! $config->isLocked(".infrastructure/k8s/overlays/$env/".basename($stale))) {
                    @unlink($stale);
                }
            }
        }
    }

    /**
     * Write (and register) a kustomize delete-patch that removes an externally
     * managed service's base resources from an environment's overlay — cloud
     * or local, whichever $env names.
     */
    protected function writeManagedDeletePatch(string $k8sPath, string $env, RemovableWhenManaged $pod, ConfigData $config): void
    {
        $resources = $pod->getManagedResources($config);
        if (empty($resources)) {
            return;
        }

        $apiVersionFor = fn (string $kind): string => match ($kind) {
            'Service' => 'v1',
            'NetworkPolicy' => 'networking.k8s.io/v1',
            default => 'apps/v1',
        };

        // One SINGLE-document delete file per resource. kustomize/kyaml panics on a
        // multi-document `$patch: delete` file referenced from the modern `patches:`
        // field, so we never bundle multiple docs into one patch (and we avoid the
        // deprecated `patchesStrategicMerge`).
        foreach ($resources as $resource) {
            $doc = implode("\n", [
                'apiVersion: '.$apiVersionFor($resource['kind']),
                'kind: '.$resource['kind'],
                'metadata:',
                '  name: '.$resource['name'],
                '$patch: delete',
            ])."\n";

            $filename = "{$pod->value}-managed-delete-".strtolower($resource['kind']).'.yaml';
            $dest = "overlays/$env/$filename";

            $this->writeManagedManifest($config, "$k8sPath/$dest", ".infrastructure/k8s/{$dest}", $doc);
            $this->appendToKustomization($k8sPath, "overlays/$env", $filename, 'patches');
        }
    }

    /**
     * Remove generated manifest files that the current blueprint no longer
     * produces — stale volumes from a now-managed service, leftovers from a
     * removed feature, and whole overlay directories for environments that
     * have been dropped from the blueprint.
     *
     * Safe by construction: heal re-renders each kustomization.yaml from its
     * template before appending, so its resources/patches lists are the
     * authoritative "keep" set. Anything in a managed dir that isn't
     * referenced there (and isn't locked) is stale. Locked files are always
     * preserved; a stale env dir that still holds locked files is left in
     * place rather than removed.
     *
     * @return array<int, string> relative paths that were pruned
     */
    protected function pruneStaleManifests(ConfigData $config): array
    {
        $k8sPath = $config->getK8sPath();
        $overlaysPath = "$k8sPath/overlays";
        $knownEnvs = $config->getEnvironments();
        $pruned = [];

        // 1. Overlay directories for environments no longer in the blueprint.
        if (is_dir($overlaysPath)) {
            foreach (array_diff(scandir($overlaysPath), ['.', '..']) as $entry) {
                $dir = "$overlaysPath/$entry";
                if (is_dir($dir) && ! in_array($entry, $knownEnvs, true)) {
                    $pruned = array_merge($pruned, $this->pruneManifestDir($config, $dir, [], true));
                }
            }
        }

        // 2. Unreferenced files within base + each known overlay.
        $dirs = ["$k8sPath/base"];
        foreach ($knownEnvs as $env) {
            $dirs[] = "$overlaysPath/$env";
        }
        foreach ($dirs as $dir) {
            if (is_dir($dir)) {
                $pruned = array_merge(
                    $pruned,
                    $this->pruneManifestDir($config, $dir, $this->referencedManifestFiles($dir)),
                );
            }
        }

        return $pruned;
    }

    /**
     * Local manifest filenames referenced by a directory's kustomization.yaml
     * (resources + patch paths). Cross-directory references like ../../base
     * are ignored.
     *
     * @return array<int, string>
     */
    protected function referencedManifestFiles(string $dir): array
    {
        $kustomizationFile = "$dir/kustomization.yaml";
        if (! file_exists($kustomizationFile)) {
            return [];
        }

        $parsed = Yaml::parse(file_get_contents($kustomizationFile)) ?: [];
        $referenced = [];

        foreach (($parsed['resources'] ?? []) as $resource) {
            if (is_string($resource) && ! str_contains($resource, '/')) {
                $referenced[] = $resource;
            }
        }
        foreach (($parsed['patches'] ?? []) as $patch) {
            $path = is_array($patch) ? ($patch['path'] ?? null) : $patch;
            if (is_string($path) && ! str_contains($path, '/')) {
                $referenced[] = $path;
            }
        }

        return $referenced;
    }

    /**
     * Write a generated manifest without ever silently clobbering a hand-edit.
     * LaraKube records a hash of each file it writes in a gitignored sidecar
     * (.larakube-sigs.json); if a file's current content no longer matches that
     * hash, the user changed it by hand — so we keep their version and advise
     * locking it instead of overwriting. Locked files are always left alone, and
     * kustomization.yaml is machine-managed (rewritten by appendToKustomization),
     * so it's written plain and not tracked.
     */
    protected function writeManagedManifest(ConfigData $config, string $absPath, string $relPath, string $content): void
    {
        if ($config->isLocked($relPath)) {
            return;
        }

        if (str_ends_with($relPath, 'kustomization.yaml')) {
            file_put_contents($absPath, $content);

            return;
        }

        if ($this->manifestHandEdited($config, $absPath, $relPath)) {
            $this->laraKubeWarn("⚠ {$relPath} looks hand-edited — keeping your version, not regenerating it.");
            $this->laraKubeLine("   Run `larakube lock {$relPath}` to keep it for good, or revert/delete it to let LaraKube manage it again.");

            return;
        }

        file_put_contents($absPath, $content);

        $sigs = $this->loadManifestSigs($config);
        $sigs[$relPath] = hash('sha256', $content);
        $this->saveManifestSigs($config, $sigs);
    }

    /**
     * Delete *.yaml files in $dir that aren't in $referenced and aren't locked.
     * When $removeAll is true the kustomization itself is eligible and an
     * emptied directory is removed (used for dropped environments).
     *
     * @param  array<int, string>  $referenced
     * @return array<int, string> relative paths pruned
     */
    protected function pruneManifestDir(ConfigData $config, string $dir, array $referenced, bool $removeAll = false): array
    {
        $k8sPath = $config->getK8sPath();
        $pruned = [];

        foreach (glob("$dir/*.yaml") ?: [] as $file) {
            $name = basename($file);
            if ($name === 'kustomization.yaml' && ! $removeAll) {
                continue;
            }
            if (in_array($name, $referenced, true)) {
                continue;
            }

            $stub = str_replace($k8sPath.'/', '', $file);
            if ($config->isLocked(".infrastructure/k8s/{$stub}")) {
                continue;
            }

            @unlink($file);
            $pruned[] = $stub;
        }

        // Drop a now-empty dropped-environment directory.
        if ($removeAll && empty(glob("$dir/*"))) {
            @rmdir($dir);
        }

        return $pruned;
    }

    protected function appendToKustomization(string $k8sPath, string $folder, string $filename, string $type = 'resources'): void
    {
        $kustomizationFile = "$k8sPath/$folder/kustomization.yaml";
        if (! file_exists($kustomizationFile)) {
            return;
        }

        $content = file_get_contents($kustomizationFile);

        if ($type === 'resources') {
            if (! str_contains($content, "  - $filename") && ! str_contains($content, "- $filename")) {
                $oldContent = $content;
                $content = preg_replace('/resources:\s*\n/', "resources:\n  - $filename\n", $content, 1);
                if ($oldContent === $content) {
                    // This means it didn't match.
                    $this->laraKubeError("Failed to append $filename to $kustomizationFile. Regex mismatch.");
                }
            }
        } elseif ($type === 'patches') {
            if (! str_contains($content, "path: $filename")) {
                if (! str_contains($content, 'patches:')) {
                    $content .= "\npatches:\n";
                }
                $content = preg_replace('/patches:\s*\n/', "patches:\n  - path: $filename\n", $content, 1);
            }
        }

        file_put_contents($kustomizationFile, $content);
    }

    /** VPN-only paths (vpn:wire <env> --path=/admin): a second Ingress for just those paths, or none. */
    protected function syncVpnPathManifests(ConfigData $config, string $env): void
    {
        $overlay = $config->getK8sPath()."/overlays/{$env}";
        $file = 'vpn-paths-ingress.yaml';

        if (($config->environments[$env]->vpnOnlyPaths ?? []) === []) {
            File::delete("{$overlay}/{$file}");
            if (File::exists("{$overlay}/kustomization.yaml")) {
                File::put("{$overlay}/kustomization.yaml", (string) preg_replace('/^ *- '.preg_quote($file, '/').'\n/m', '', File::get("{$overlay}/kustomization.yaml")));
            }

            return;
        }

        $content = view('k8s.overlays.production.vpn-paths-ingress', [
            'config' => $config,
            'environment' => $env,
            'namespace' => $config->getNamespace($env),
        ])->render();
        $this->writeManagedManifest($config, "{$overlay}/{$file}", ".infrastructure/k8s/overlays/{$env}/{$file}", $content);
        $this->appendToKustomization($config->getK8sPath(), "overlays/{$env}", $file);
    }

    /**
     * Append a JSON6902 patch targeted by kind + name regex to an overlay's
     * kustomization. Used for the multi-node storage emptyDir swap, which must hit
     * only the named app pods — never the service pods' data volumes.
     */
    protected function appendTargetedPatch(string $k8sPath, string $folder, string $filename, string $kind, string $nameRegex): void
    {
        $kustomizationFile = "$k8sPath/$folder/kustomization.yaml";
        if (! file_exists($kustomizationFile)) {
            return;
        }

        $content = file_get_contents($kustomizationFile);
        if ($content === false || str_contains($content, "path: $filename")) {
            return;
        }

        if (! str_contains($content, 'patches:')) {
            $content .= "\npatches:\n";
        }

        $entry = "  - path: $filename\n    target:\n      kind: $kind\n      name: \"$nameRegex\"\n";
        $content = (string) preg_replace('/patches:\s*\n/', "patches:\n".$entry, $content, 1);

        file_put_contents($kustomizationFile, $content);
    }

    protected function removeResourceFromKustomization(string $k8sPath, string $folder, string $filename): void
    {
        $kustomizationFile = "$k8sPath/$folder/kustomization.yaml";
        if (! file_exists($kustomizationFile)) {
            return;
        }

        $content = file_get_contents($kustomizationFile);

        // Remove from resources list
        $newContent = preg_replace("/^\s*-\s*".preg_quote($filename, '/')."\s*$/m", '', $content);

        if ($newContent !== $content) {
            file_put_contents($kustomizationFile, $newContent);
        }
    }

    protected function setLaravelStoragePermissions(string $projectPath): void
    {
        $this->laraKubeInfo('Fixing storage permissions...');

        // Docker: hand storage to www-data (the serversideup/php web user), the
        // classic Laravel setup. Rootless Podman can't chown a bind mount to an
        // arbitrary host uid like www-data's 33 — from inside a rootless
        // container only the host user (container 0) and its subuid range are
        // reachable, so a `www-data` chown lands on an unwritable host subuid.
        // The local dev pod runs with host-UID/GID parity anyway, so `0:0`
        // (host user) plus the 775 group bit is what lets BOTH the host and the
        // pod write storage/ under Podman.
        $owner = $this->runtimeIsPodman() ? '0:0' : 'www-data:www-data';
        $this->runInContainer("chown -R {$owner} storage bootstrap/cache && chmod -R 775 storage bootstrap/cache", $projectPath);
    }

    /**
     * Trust the ingress proxy, so the app sees the scheme the BROWSER used.
     *
     * ensureHttpsCompatibility() only fixes URL generation (forceScheme). The
     * incoming request stays http:// because Traefik terminates TLS and
     * forwards plain HTTP, and Laravel ignores X-Forwarded-Proto until the
     * proxy is trusted. Plain Laravel apps never notice — they route on path —
     * but Statamic resolves the SITE by absolute URL, so every front-end page
     * 404'd while /cp worked (confirmed live 2026-09-09: same pod, in-process
     * https:// returned 200 and http:// returned 404). `at: '*'` is correct
     * here: the pod is only reachable through the ingress.
     */
    protected function ensureTrustedProxies(ConfigData $config): void
    {
        $bootstrapPath = $config->getPath().'/bootstrap/app.php';

        // Non-Laravel skeletons (Bedrock, the polyglot scaffolders) have none.
        if (! file_exists($bootstrapPath)) {
            return;
        }

        $content = (string) file_get_contents($bootstrapPath);

        if (str_contains($content, 'trustProxies')) {
            return;
        }

        $pattern = '/(->withMiddleware\(function \(Middleware \$middleware\)(?:\s*:\s*void)?\s*\{)/';

        if (preg_match($pattern, $content) !== 1) {
            $this->laraKubeWarn('Could not trust the ingress proxy automatically — bootstrap/app.php has no recognisable withMiddleware() block.');
            $this->laraKubeLine("  <fg=gray>Add</> <fg=cyan>\$middleware->trustProxies(at: '*');</> <fg=gray>or HTTPS-dependent routing will see http://.</>");

            return;
        }

        $this->laraKubeInfo('Trusting the ingress proxy in bootstrap/app.php...');

        $injection = "$1\n        // Traefik terminates TLS; the pod itself receives plain HTTP.\n        \$middleware->trustProxies(at: '*');\n";

        file_put_contents($bootstrapPath, preg_replace($pattern, $injection, $content, 1));
    }

    protected function ensureHttpsCompatibility(ConfigData $config): void
    {
        $projectPath = $config->getPath();
        $providerPath = $projectPath.'/app/Providers/AppServiceProvider.php';

        if (! file_exists($providerPath)) {
            return;
        }

        $content = file_get_contents($providerPath);

        // Check if already applied
        if (str_contains($content, 'URL::forceScheme')) {
            return;
        }

        $this->laraKubeInfo('Surgically applying HTTPS compatibility to AppServiceProvider...');

        $injection = "        if (str_starts_with(config('app.url'), 'https://')) {\n            \Illuminate\Support\Facades\URL::forceScheme('https');\n        }\n\n";

        // Find the boot() method
        $pattern = "/public function boot\(\): void\n    \{/";
        $replacement = "public function boot(): void\n    {\n".$injection;

        if (preg_match($pattern, $content)) {
            $newContent = preg_replace($pattern, $replacement, $content);
            file_put_contents($providerPath, $newContent);
        }
    }

    /**
     * Orchestrate the entire project infrastructure generation and installation.
     *
     * @throws RandomException
     */
    protected function orchestrateProjectScaffolding(ConfigData $config, bool $installFeatures = true, bool $buildImage = false, bool $dryRun = false, bool $syncK8s = true, bool $syncEnv = true): void
    {
        if ($dryRun) {
            $this->laraKubeInfo("Architectural Preview for '{$config->getName()}':");
        }

        // --- 🛡 SECURITY GUARD: SYSTEM PROJECTS ---
        if ($config->isSystem()) {
            $globalConfigPath = $_SERVER['HOME'].'/.larakube/config.json';
            $globalConfig = file_exists($globalConfigPath) ? json_decode(file_get_contents($globalConfigPath), true) : [];
            $trusted = $globalConfig['trusted_system_uuids'] ?? [];

            if (! in_array($config->id, $trusted)) {
                $shouldTrust = false;

                if ($this->hasOption('force') && $this->option('force')) {
                    $shouldTrust = true;
                } else {
                    $this->newLine();
                    $this->warn(' ⚠ SECURITY WARNING: This project is requesting "System" status.');
                    $this->warn('   It will have READ/WRITE access to your global LaraKube project registry and logs.');
                    $this->newLine();

                    if (\Laravel\Prompts\confirm("Do you trust this project ({$config->getName()}) and want to grant system access?", false)) {
                        $shouldTrust = true;
                    }
                }

                if ($shouldTrust) {
                    $trusted[] = $config->id;
                    $globalConfig['trusted_system_uuids'] = array_unique($trusted);
                    @mkdir($_SERVER['HOME'].'/.larakube', 0755, true);
                    file_put_contents($globalConfigPath, json_encode($globalConfig, JSON_PRETTY_PRINT));
                    $this->laraKubeInfo('Project UUID added to global trusted list.');
                } else {
                    $this->laraKubeError('Access Denied. Disabling system status for this run.');
                    $config->setIsSystem(false);
                }
            }
        }

        // 0. Ensure architectural dependencies are resolved
        $config->resolveDependencies();

        // 0. Persist configuration for self-healing
        if ($dryRun) {
            $this->line('  <fg=gray>[FILE]</> Would create .larakube.json with project blueprint.');
            $this->line("  <fg=gray>[DB]</> Would register project '{$config->getName()}' in internal database.");
        } else {
            $this->saveProjectConfig($config->getPath(), $config);
        }

        // 1. Handle Blueprint extensions (Laravel is the implicit base)
        if (! $config->hasBlueprints()) {
            // Optional: You can keep it empty or add LARAVEL as a marker
            // $config->addBlueprint(Blueprint::LARAVEL);
        }

        // 2. Sync .env (Source of Truth)
        if ($syncEnv) {
            $envChanges = $config->getAllEnvironmentVariables();

            if ($dryRun && $envChanges !== []) {
                $this->line('  <fg=gray>[.ENV]</> Would sync the following variables to local .env:');
                foreach ($envChanges as $k => $v) {
                    $this->line("         $k=$v");
                }

                foreach ($config->getCloudEnvironments() as $cloudEnv) {
                    $cloudEnvChanges = $config->getAllEnvironmentVariables($cloudEnv);
                    $this->line('  <fg=gray>[.ENV.'.strtoupper($cloudEnv)."]</> Would sync environment-specific variables to .env.{$cloudEnv}:");
                    foreach ($cloudEnvChanges as $k => $v) {
                        if ($v !== ($envChanges[$k] ?? null)) {
                            $this->line("         $k=$v");
                        }
                    }
                }

                if ($config->framework === AppFramework::WORDPRESS) {
                    $this->line('  <fg=gray>[.ENV]</> Would generate any missing WordPress salts.');
                }
            } elseif (! $dryRun) {
                // Bedrock ships no .env, and syncEnvFile only updates one that exists.
                if ($config->framework === AppFramework::WORDPRESS && ! file_exists($config->getPath().'/.env')) {
                    touch($config->getPath().'/.env');
                }

                $this->syncEnvFile($config->getPath(), $envChanges);

                // Sync every configured cloud environment's own .env.<environment>
                // with that environment's computed values (per-env APP_URL /
                // ASSET_URL / hosts). Generalised from the old production-only sync
                // so staging/preview/etc. are first-class, not just production.
                foreach ($config->getCloudEnvironments() as $cloudEnv) {
                    $this->syncEnvFile(
                        $config->getPath(),
                        $config->getAllEnvironmentVariables($cloudEnv),
                        environment: $cloudEnv,
                    );
                }

                if ($config->framework === AppFramework::WORDPRESS) {
                    $this->seedBedrockSalts($config);
                }
            }
        }

        if (! $dryRun) {
            // ensureHttpsCompatibility patches app/Providers/AppServiceProvider.php
            // and hardenViteConfig rewrites `inertia()` — both Laravel-only. A
            // standalone SPA gets its own dev-server config instead.
            if ($config->framework?->isStaticSpa()) {
                $this->hardenStaticDevConfig($config);
            } else {
                $this->ensureHttpsCompatibility($config);
                $this->ensureTrustedProxies($config);
                $this->hardenViteConfig($config);
            }

            if ($config->framework === AppFramework::LARAVEL_RUST) {
                $this->ensureRustCrateFeatures($config);
                $this->ensureRustTrustedProxies($config);
            }
        }

        // 4. Generate Dockerfiles
        if ($syncK8s) {
            if ($dryRun) {
                $this->line('  <fg=gray>[FILE]</> Would generate '.implode(', ', $this->plannedImageFiles($config)).'.');
            } else {
                $this->generateDockerfiles($config);
            }
        }

        // 4. Build the local image if requested
        if ($buildImage) {
            if ($dryRun) {
                $this->line("  <fg=gray>[DOCKER]</> Would build image '{$config->getName()}:latest'.");
            } else {
                $this->buildImage($config);
            }
        }

        // 5. Generate Manifests
        if ($syncK8s) {
            if ($dryRun) {
                $this->line('  <fg=gray>[K8S]</> Would generate base and overlay manifests in .infrastructure/k8s/');
            } else {
                $this->generateK8sManifests($config);
            }
        }

        // 6. Install features
        if ($installFeatures) {
            if ($dryRun) {
                $featuresList = array_map(fn ($f) => $f->value, $config->getFeatures());
                $this->line('  <fg=gray>[PHP]</> Would install features: '.implode(', ', $featuresList));
            } else {
                $this->installComponents($config);
            }
        }

        if ($dryRun) {
            $this->line('');
            $this->line('  <fg=yellow;options=bold>⚠ No changes have been applied yet.</>');
        }
    }

    /**
     * Local workloads for a project that runs from its own folder: the app and Vite side by side, plus the
     * queue worker and scheduler when chosen, all rebuilding on save.
     *
     * @param  array<string, mixed>  $data
     * @param  callable(string, string, array<string, mixed>): void  $render
     */
    private function renderSourceWorkloads(ConfigData $config, array $data, callable $render): void
    {
        $framework = $config->framework ?? AppFramework::LARAVEL;
        $script = fn (string $name): string => trim($config->getPackageManager()->runScript($name).' '.$framework->rebuildScriptFlags());
        // A framework that says how to compile is built once, by a pod of its own; otherwise each part runs the starter's own watcher.
        $build = SourceBuild::for($framework->definition());

        $data += [
            'devImage' => $framework->developmentImage(),
            'devEnv' => $framework->developmentEnvironment(),
            'devCacheMounts' => $framework->developmentCacheMounts(),
            'devInstallCommand' => implode(' && ', array_filter([$framework->developmentSetupCommand(), $config->getPackageManager()->installCommand()])),
            'devSetupCommand' => $framework->developmentSetupCommand(),
            'devBuilds' => $build !== null,
            'devSchedulerCommand' => $build?->once('schedule:run') ?? $framework->sourceConsoleCommand('schedule:run'),
        ];

        $render('overlays/local/kustomization.yaml', 'k8s.server.dev.kustomization', $data);
        $render('overlays/local/dev-volumes.yaml', 'k8s.server.dev.volume-claims', $data);
        $render('overlays/local/deployment.yaml', 'k8s.server.dev.deployment', $data + [
            'name' => $data['webServiceName'],
            'waitForWeb' => false,
            'containers' => [
                [
                    'name' => $framework->value,
                    // A compile error must not stop the watcher: it recovers on the next save.
                    // Not quiet, because this is the long first compile and its progress belongs in the logs.
                    'command' => $build?->runner(before: 'migrate --force')
                        ?? str_replace(' --quiet', '', (string) $framework->sourceConsoleCommand('migrate --force')).'; exec '.$script('dev:server'),
                    'port' => $framework->containerPort(),
                    'path' => $framework->healthProbePath(),
                ],
                [
                    'name' => 'vite',
                    'command' => 'exec '.$config->getPackageManager()->runScript('dev:vite').' --host 0.0.0.0',
                    'port' => 5173,
                ],
            ],
        ]);
        // The compiler has its own pod: it shows by name, and restarting the app does not stop a compile.
        if ($build !== null) {
            $render('overlays/local/build-deployment.yaml', 'k8s.server.dev.deployment', $data + [
                'name' => $data['webServiceName'].'-build',
                'waitForWeb' => false,
                'setupOnly' => true,
                'containers' => [['name' => 'build', 'command' => $build->builder()]],
            ]);
        }
        $render('overlays/local/service.yaml', 'k8s.server.dev.network', $data + ['kind' => 'service']);
        $render('overlays/local/ingress.yaml', 'k8s.server.dev.network', $data + ['kind' => 'ingress']);

        if ($data['workerCommand'] !== null) {
            $render('overlays/local/worker-deployment.yaml', 'k8s.server.dev.deployment', $data + [
                'name' => $data['workerName'],
                'waitForWeb' => true,
                'containers' => [['name' => 'worker', 'command' => $build?->runner('queue:work') ?? 'exec '.$script('dev:queue')]],
            ]);
        }
        if ($data['schedulerCommand'] !== null) {
            $render('overlays/local/scheduler-cronjob.yaml', 'k8s.server.dev.scheduler-cronjob', $data);
        }
    }

    /**
     * The `KEY=value` lines of an env file, by key; comments and blank lines are skipped.
     *
     * @return array<string, string>
     */
    private function envFileLines(string $path): array
    {
        $lines = [];
        foreach (is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
            if (preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)\s*=/', $line, $m) === 1 && ! isset($lines[$m[1]])) {
                $lines[$m[1]] = trim($line);
            }
        }

        return $lines;
    }
}
