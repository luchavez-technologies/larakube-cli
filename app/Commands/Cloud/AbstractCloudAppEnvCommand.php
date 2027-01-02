<?php

namespace App\Commands\Cloud;

use App\Apps\AppSpecStore;
use App\Apps\InstalledApp;
use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use App\Support\Labels;
use App\Traits\EmitsJsonOutput;
use App\Traits\FindsAppDeployments;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use App\Traits\ManagesToolCustomEnv;
use App\Traits\RunsKubectlSteps;
use LaraKube\AppSchema\AppSpec;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

/**
 * Shared by the `cloud:apps:env:set` and `cloud:apps:address` commands and `cloud:apps:move`: finds an
 * app installed from a package, its record, and where its own settings live (the custom env
 * `tool:env` manages), on the cluster a short-lived kubeconfig names.
 */
abstract class AbstractCloudAppEnvCommand extends Command
{
    use EmitsJsonOutput, FindsAppDeployments, InstallsForLaraKubeCloud, LaraKubeOutput, ManagesToolCustomEnv, RunsKubectlSteps;

    /**
     * @return array{cluster: Kubectl, domain: string, guest: string, namespace: string, app: InstalledApp, row: array<string, mixed>, spec: AppSpec, meta: array<string, mixed>, labels: array<string, string>}
     */
    protected function target(): array
    {
        $domain = $this->validatedCloudDomain((string) $this->option('domain'));
        $guestRaw = trim((string) ($this->option('guest') ?: ''));
        $guest = $guestRaw !== '' ? GuestSpace::validateToken($guestRaw) : '';

        $cluster = Kubectl::forContext($this->useKubeconfig((string) $this->option('kubeconfig')));
        $row = $this->pickPausableToolRow(ToolRegistry::on($cluster), $domain);
        if ($row === null) {
            throw new RuntimeException("No app is registered at {$domain}.");
        }

        ['namespace' => $namespace] = $this->resolveToolTarget($cluster, $row, $guest, stopping: false);
        // A renter's request may only ever reach the renter's own space.
        if ($guest !== '' && $namespace !== GuestSpace::namespace($guest)) {
            throw new RuntimeException("The app at {$domain} is not in this rented space.");
        }

        $specConfigMap = is_string($row['spec_configmap'] ?? null) ? (string) $row['spec_configmap'] : '';
        $loaded = $specConfigMap !== '' ? app(AppSpecStore::class)->load($cluster, $namespace, $specConfigMap) : null;
        if ($loaded === null) {
            throw new RuntimeException('This app was not installed from a package, so it can\'t be changed here.');
        }

        $app = InstalledApp::fromDataApp($loaded['spec'], $row, $loaded['meta']);

        return [
            'cluster' => $cluster,
            'domain' => $domain,
            'guest' => $guest,
            'namespace' => $namespace,
            'app' => $app,
            'row' => $row,
            'spec' => $loaded['spec'],
            'meta' => $loaded['meta'],
            'labels' => array_filter([
                Labels::MANAGED_BY => 'larakube',
                Labels::TOOL => $app->slug(),
                Labels::COMPONENT => $loaded['spec']->primaryComponentName(),
                Labels::INSTANCE => $app->instance(),
            ], static fn (string $value): bool => $value !== ''),
        ];
    }

    /**
     * @param  array<string, mixed>  $result
     */
    protected function finish(array $result): int
    {
        if ($result['error'] !== null) {
            $this->laraKubeError((string) $result['error']);
        }
        if ((bool) $this->option('json')) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }
}
