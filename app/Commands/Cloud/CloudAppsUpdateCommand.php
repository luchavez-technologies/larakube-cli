<?php

namespace App\Commands\Cloud;

use App\Apps\AppReleaseStore;
use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use App\Support\Console\MaskedLogOutput;
use App\Support\Labels;
use App\Traits\EmitsJsonOutput;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use Illuminate\Support\Facades\Artisan;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use Throwable;

/**
 * Updates one installed app to a release for LaraKube Cloud using a short-lived kubeconfig, then
 * waits for the new version to start. Saved answers and data are kept (app:update).
 */
class CloudAppsUpdateCommand extends Command
{
    use EmitsJsonOutput, InstallsForLaraKubeCloud, LaraKubeOutput;

    /** How long the new version has to start before the update counts as failed. */
    public const int START_TIMEOUT_SECONDS = 300;

    protected $signature = 'cloud:apps:update
        {app : The installed app to update}
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--domain= : Host of the installed app to update}
        {--release= : Release version to update to}
        {--release-file= : A team release LaraKube Cloud handed over: verified with team keys, for --team only}
        {--team= : The LaraKube Cloud team updating to a team release}
        {--registry-login-file= : The sign-in its private images are pulled with, handed over by LaraKube Cloud}
        {--approve-critical : The person updating approved updating a critical platform package, such as the secrets vault}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Update an installed app to a release for LaraKube Cloud with a short-lived kubeconfig';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $app = (string) $this->argument('app');
        $result = ['success' => false, 'app' => $app, 'host' => null, 'from' => null, 'release' => null, 'applied' => false, 'error' => null];

        try {
            if ($app === 'external-dns' || $app === 'plex' || preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $app) !== 1) {
                throw new InvalidArgumentException("LaraKube Cloud cannot update {$app}.");
            }

            $domain = strtolower(trim((string) $this->option('domain')));
            if (preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain) !== 1) {
                throw new InvalidArgumentException($domain === '' ? 'Pass --domain=<host> of the install to update.' : "{$domain} is not a valid host.");
            }
            $result['host'] = $domain;

            $releaseFile = trim((string) ($this->option('release-file') ?? ''));
            $release = $releaseFile !== ''
                ? app(AppReleaseStore::class)->teamRelease($app, $releaseFile, (string) ($this->option('team') ?? ''))[0]
                : trim((string) ($this->option('release') ?? ''));
            if ($release === '') {
                throw new InvalidArgumentException('Pass --release=<version> or --release-file.');
            }
            $result['release'] = $release;

            $context = $this->useKubeconfig((string) $this->option('kubeconfig'));
            $installed = $this->installed($app, $context, $domain);
            $result['from'] = $installed['version'];

            // In a rented space the new copies start beside the old ones, so the room for that is brought up to date first.
            $space = app(GuestSpace::class);
            $space->refreshAllowance(Kubectl::forContext($context), $installed['namespace']);

            $output = new MaskedLogOutput($this->output);
            $exit = Artisan::call('app:update', [
                'environment' => 'production',
                '--app' => $app,
                '--release' => $release,
                '--domain' => $domain,
                '--context' => $context,
                '--no-interaction' => true,
                ...($this->option('approve-critical') ? ['--approve-critical' => true] : []),
                ...(trim((string) ($this->option('registry-login-file') ?? '')) !== '' ? ['--registry-login-file' => trim((string) $this->option('registry-login-file'))] : []),
            ], $output);

            if ($exit !== 0) {
                $result['error'] = $this->lastLines($output->fetch(), 'The update did not finish.');
            } else {
                $result['applied'] = true;
                $started = $this->started($context, $installed['namespace'], $app, $installed['instance']);
                $result['success'] = $started === null;
                $result['error'] = $started;
                // The new version's parts may be a different size.
                $space->refreshAllowance(Kubectl::forContext($context), $installed['namespace']);
            }
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        $result['success']
            ? $this->laraKubeInfo("✅ Updated {$app} to {$result['release']}.")
            : $this->laraKubeError((string) $result['error']);

        if ($json) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }

    /**
     * The install being updated, found by its host.
     *
     * @return array{namespace: string, instance: string, version: ?string}
     */
    private function installed(string $app, string $context, string $domain): array
    {
        foreach (ToolRegistry::on(Kubectl::forContext($context))->entriesBySlug($app) as $entry) {
            if (($entry['host'] ?? null) === $domain) {
                return [
                    'namespace' => (string) ($entry['namespace'] ?? "larakube-{$app}"),
                    'instance' => (string) ($entry['instance'] ?? ''),
                    'version' => is_string($entry['version'] ?? null) ? $entry['version'] : null,
                ];
            }
        }

        throw new InvalidArgumentException("{$app} isn't installed at {$domain} on this server.");
    }

    /** Null once every Deployment of the install runs the new version, else why not. */
    private function started(string $context, string $namespace, string $app, string $instance): ?string
    {
        $cluster = Kubectl::forContext($context);
        $labels = array_filter([Labels::TOOL => $app, Labels::INSTANCE => $instance], static fn (string $value): bool => $value !== '');

        foreach ($cluster->list('deployment', $namespace, $labels) as $deployment) {
            $name = (string) ($deployment['metadata']['name'] ?? '');
            if ($name === '' || (int) ($deployment['spec']['replicas'] ?? 1) === 0) {
                continue;
            }

            if (! $cluster->rolloutStatus($namespace, $name, self::START_TIMEOUT_SECONDS)->ok) {
                return "The new version was applied, but {$name} didn't start within ".intdiv(self::START_TIMEOUT_SECONDS, 60).' minutes. '
                    .'Kubernetes keeps the old pods running until new ones are ready, unless the app replaces them first.';
            }
        }

        return null;
    }
}
