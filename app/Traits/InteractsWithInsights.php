<?php

namespace App\Traits;

use App\Data\ConfigData;
use App\Data\GlobalConfigData;
use App\Enums\SharedClusterService;
use App\Services\Kubectl;
use Illuminate\Support\Facades\Process;

trait InteractsWithInsights
{
    use ReadsClusterSecrets, ResolvesEnvironmentContext;

    /** The namespace the insights stack lives in. */
    protected function insightsNamespace(): string
    {
        return \App\Enums\ClusterTool::METABASE->namespace();
    }

    /** Insights (metabase) Deployment present? */
    protected function isInsightsInstalled(string $kubectl, string $ns): bool
    {
        return Kubectl::fromPrefix($kubectl)->hasDeploymentLabelled($ns, \App\Support\Labels::toolSelector(\App\Enums\ClusterTool::METABASE));
    }

    /** Read database password. */
    protected function readInsightsDbPassword(string $kubectl, string $ns, string $secret): ?string
    {
        $out = trim(Process::run(
            "{$kubectl} get secret {$secret} -n {$ns} -o jsonpath=".escapeshellarg('{.data.db-password}'),
        )->output());

        return $out !== '' ? (string) base64_decode($out) : null;
    }

    /** Read-only Insights host. */
    protected function resolveInsightsHostReadOnly(string $env, ?ConfigData $config): ?string
    {
        $service = SharedClusterService::INSIGHTS;

        if ($env === 'local') {
            return $service->hostFor(GlobalConfigData::load()->getLocalTld());
        }

        return $config?->getEnvironment($env)?->hosts[$service->value] ?? null;
    }

    /** Resolve Insights access details. */
    protected function insightsAccess(string $env, ?ConfigData $config, ?string $context = null): ?array
    {
        $kubectl = Kubectl::forContext($context)->prefix();
        $ns = $this->insightsNamespace();

        if (! $this->isInsightsInstalled($kubectl, $ns)) {
            return null;
        }

        return [
            'host' => $this->resolveInsightsHostReadOnly($env, $config),
            'label' => 'Metabase',
        ];
    }
}
