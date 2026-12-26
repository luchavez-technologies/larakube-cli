<?php

namespace App\Commands\Cloud;

use App\Apps\AppLifecycleManager;
use App\Apps\AppReleaseStore;
use App\Apps\AppSpecStore;
use App\Data\GuestQuota;
use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use App\Support\Console\MaskedLogOutput;
use App\Traits\EmitsJsonOutput;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use Illuminate\Support\Facades\Artisan;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Throwable;

/**
 * Installs one declarative data-app release for LaraKube Cloud using a short-lived kubeconfig.
 */
class CloudAppsInstallCommand extends Command
{
    use EmitsJsonOutput, InstallsForLaraKubeCloud, LaraKubeOutput;

    protected $signature = 'cloud:apps:install
        {app : The app to install}
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--domain= : Host or base domain for the app}
        {--vpn-only : Restrict access via NetBird VPN IP whitelisting}
        {--proxied= : Route through Cloudflare Proxy (1 or 0)}
        {--ignore-capacity : Bypass the cluster capacity check when explicitly confirmed by the user}
        {--guest= : Guest team token for isolated shared-server deployment}
        {--guest-memory= : Guest namespace memory request limit (e.g. 1Gi)}
        {--guest-cpu= : Guest namespace CPU request limit (e.g. 1)}
        {--guest-storage= : Guest namespace storage request limit (e.g. 5Gi)}
        {--guest-pods= : Guest namespace pod limit (e.g. 20)}
        {--release= : Data-app release version when installing a declarative release}
        {--release-file= : A team release LaraKube Cloud handed over: verified with team keys, for --team only}
        {--team= : The LaraKube Cloud team installing a team release}
        {--path= : Local app.yaml directory when installing a declarative release}
        {--inputs-file= : Path to JSON or YAML inputs/bindings/oidc file for data-app releases}
        {--registry-login-file= : The sign-in its private images are pulled with, handed over by LaraKube Cloud}
        {--cluster-type= : Cluster kind ("vps" or "managed")}
        {--cloud-provider= : Cloud provider ("do", "gcp", "doks", "eks", "gke", "aks", "hetzner")}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Install a declarative app release for LaraKube Cloud with a short-lived kubeconfig';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $app = (string) $this->argument('app');
        $result = ['success' => false, 'app' => $app, 'host' => null, 'error' => null];

        try {
            $guestRaw = trim((string) ($this->option('guest') ?: ''));
            $guestToken = $guestRaw !== '' ? GuestSpace::validateToken($guestRaw) : null;
            if ($guestToken !== null) {
                if ($app === 'plex' || in_array($app, ['openbao', 'zitadel', 'netbird'], true)) {
                    throw new InvalidArgumentException("{$app} cannot be installed in a guest namespace.");
                }
                $result['namespace'] = GuestSpace::namespace($guestToken);
            }

            if ($app === 'external-dns' || preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $app) !== 1) {
                throw new InvalidArgumentException("LaraKube Cloud cannot install {$app}.");
            }

            $releaseFile = trim((string) ($this->option('release-file') ?? ''));
            if ($releaseFile !== '') {
                // Verified and cached here, then installed like any cached release of that version.
                [$version] = app(AppReleaseStore::class)->teamRelease($app, $releaseFile, (string) ($this->option('team') ?? ''));
                $this->input->setOption('release', $version);
            }

            if (! $this->hasDataAppSource($app)) {
                throw new InvalidArgumentException("{$app} has no release to install: pass --release, --path or --inputs-file, or install it from LaraKube Cloud first.");
            }

            $context = $this->useKubeconfig((string) $this->option('kubeconfig'));
            if ($guestToken !== null) {
                $this->ensureGuestSpace($context, $guestToken);
            }
            $arguments = $this->dataInstallArguments($app, $context, $guestToken);
            $result['host'] = $arguments['--domain'] ?? null;
            // Which release installed, so Cloud's activity can show where an install came from.
            $result['release'] = $arguments['--release'] ?? null;

            // Streams to the Job log (stderr) as it runs, credentials masked.
            $output = new MaskedLogOutput($this->output);
            $exit = Artisan::call('app:install', $arguments, $output);
            $result['success'] = $exit === 0;
            // The room for replacing an app goes back, now sized to cover what just went in.
            if ($guestToken !== null) {
                app(GuestSpace::class)->refreshAllowance(Kubectl::forContext($context), GuestSpace::namespace($guestToken));
            }
            $result['error'] = $exit === 0 ? null : $this->lastLines($output->fetch());

            if ($result['success']) {
                $credentials = $this->captureDataAppCredentials(
                    $app,
                    $context,
                    is_string($result['host']) ? $result['host'] : null,
                );

                if ($credentials !== null) {
                    $result['credentials'] = $credentials;
                }
            }
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        $result['success']
            ? $this->laraKubeInfo("✅ Installed {$app}.")
            : $this->laraKubeError((string) $result['error']);

        if ($json) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }

    /** Whether the request names a release, a path or an inputs file, or the app is already cached locally. */
    private function hasDataAppSource(string $app): bool
    {
        return trim((string) ($this->option('release') ?? '')) !== ''
            || trim((string) ($this->option('path') ?? '')) !== ''
            || trim((string) ($this->option('inputs-file') ?? '')) !== ''
            || is_dir(home_path(".larakube/apps/{$app}"));
    }

    /**
     * The renter's own namespace with its limits, made or brought up to date before the app goes in.
     * app:install only places the app there; it takes no limits.
     */
    private function ensureGuestSpace(string $context, string $guestToken): void
    {
        $quota = GuestQuota::fromOptions(
            memory: $this->option('guest-memory') ?: null,
            cpu: $this->option('guest-cpu') ?: null,
            storage: $this->option('guest-storage') ?: null,
            pods: $this->option('guest-pods') ?: null,
        );

        if (! app(GuestSpace::class)->ensure(Kubectl::forContext($context), $guestToken, $quota, roomToReplace: false)) {
            throw new RuntimeException('The server refused the space\'s namespace or its limits.');
        }
    }

    /** @return array<string, mixed> */
    private function dataInstallArguments(string $app, string $context, ?string $guestToken): array
    {
        $arguments = [
            'environment' => 'production',
            '--app' => $app,
            '--context' => $context,
            '--no-interaction' => true,
        ];

        foreach (['release', 'path', 'inputs-file', 'registry-login-file', 'cluster-type', 'cloud-provider'] as $option) {
            $value = trim((string) ($this->option($option) ?? ''));
            if ($value !== '') {
                $arguments["--{$option}"] = $value;
            }
        }
        $arguments['--skip-firewall'] = true;

        $domain = strtolower(trim((string) $this->option('domain')));
        if ($domain !== '') {
            if (preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain) !== 1) {
                throw new InvalidArgumentException("{$domain} is not a valid host.");
            }
            $arguments['--domain'] = $domain;
        }

        if ($guestToken !== null) {
            $arguments['--guest'] = $guestToken;
        }
        if ((bool) $this->option('vpn-only')) {
            $arguments['--vpn-only'] = true;
        }
        $proxiedRaw = $this->option('proxied');
        if ($proxiedRaw !== null && $proxiedRaw !== '' && in_array((string) $proxiedRaw, ['1', 'true'], true)) {
            $arguments['--proxied'] = true;
        }

        return $arguments;
    }

    /**
     * Reads `app.yaml` `access:` credentials from the installed instance's Secrets cleanly
     * without printing sensitive values into operation logs.
     *
     * @return array<string, string>|null
     */
    private function captureDataAppCredentials(string $slug, string $context, ?string $host): ?array
    {
        try {
            $cluster = Kubectl::forContext($context);
            $entries = ToolRegistry::on($cluster->prefix())->entriesBySlug($slug);
            if ($entries === []) {
                return null;
            }

            $row = null;
            foreach ($entries as $candidate) {
                if ($host !== null && $host !== '' && ($candidate['host'] ?? null) === $host) {
                    $row = $candidate;
                    break;
                }
            }
            $row ??= $entries[0];

            $namespace = (string) ($row['namespace'] ?? "larakube-{$slug}");
            $specCm = (string) ($row['spec_configmap'] ?? '');
            $instance = (string) ($row['instance'] ?? '');
            if ($specCm === '' || $instance === '') {
                return null;
            }

            $loaded = app(AppSpecStore::class)->load($cluster, $namespace, $specCm);
            if ($loaded === null) {
                return null;
            }

            $inputs = is_array($loaded['meta']['inputs'] ?? null) ? $loaded['meta']['inputs'] : [];

            return app(AppLifecycleManager::class)->resolveAccessCredentials(
                $cluster,
                $namespace,
                $loaded['spec'],
                $instance,
                $inputs,
            );
        } catch (Throwable) {
            return null;
        }
    }
}
