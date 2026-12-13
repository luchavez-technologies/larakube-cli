<?php

namespace App\Traits;

use App\Apps\InstalledApp;
use App\Apps\InstalledDataApps;
use App\Data\ConfigData;
use App\Services\Kubectl;

trait InteractsWithMonitoring
{
    use ReadsClusterSecrets;

    /** The installed data app providing `monitoring`, or null when none is installed. */
    protected function installedMonitoring(string $kubectl): ?InstalledApp
    {
        return app(InstalledDataApps::class)->providing($kubectl, 'monitoring')[0] ?? null;
    }

    /**
     * Resolve the monitoring stack's access details for display (`about`).
     * Returns null when no monitoring data app is installed. Read-only.
     *
     * @return array{host: ?string, password: ?string, prometheus: string, loki: string}|null
     */
    protected function monitoringAccess(string $env, ?ConfigData $config, ?string $context = null): ?array
    {
        $kubectl = Kubectl::forContext($context)->prefix();
        $app = $this->installedMonitoring($kubectl);

        if ($app === null) {
            return null;
        }

        $ns = $app->namespace();
        $instance = $app->instance();
        $secretName = $app->appSpec()?->tokenName('credentials', $instance)
            ?? "{$app->slug()}-credentials-{$instance}";
        $prom = $app->appSpec()?->resourceStem($instance, 'prometheus') ?? "prometheus-{$instance}";
        $loki = $app->appSpec()?->resourceStem($instance, 'loki') ?? "loki-{$instance}";

        return [
            'host' => $app->host(),
            'password' => $this->readClusterSecretKey($kubectl, $ns, $secretName, 'admin-password'),
            'prometheus' => "{$prom}.{$ns}.svc.cluster.local:9090",
            'loki' => "{$loki}.{$ns}.svc.cluster.local:3100",
        ];
    }
}
