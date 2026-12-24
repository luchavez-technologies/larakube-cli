<?php

namespace App\Traits;

use App\Apps\AppSpecStore;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use InvalidArgumentException;
use RuntimeException;

/**
 * Finds one install by its address and records who updates it: its own CI (`ci`) or LaraKube
 * Cloud (`cloud`). The record lives in the install's own spec ConfigMap, which a deploy-only
 * credential can read, and on its registry row.
 */
trait HandsInstallsToCi
{
    /**
     * @return array{namespace: string, instance: string, spec_configmap: string}
     */
    protected function installAt(Kubectl $cluster, string $app, string $domain): array
    {
        foreach (ToolRegistry::on($cluster)->entriesBySlug($app) as $entry) {
            if (($entry['host'] ?? null) === $domain) {
                $configMap = (string) ($entry['spec_configmap'] ?? '');
                if ($configMap === '') {
                    throw new RuntimeException("{$app} at {$domain} has no saved record. Update it once from LaraKube Cloud first.");
                }

                return [
                    'namespace' => (string) ($entry['namespace'] ?? "larakube-{$app}"),
                    'instance' => (string) ($entry['instance'] ?? ''),
                    'spec_configmap' => $configMap,
                ];
            }
        }

        throw new InvalidArgumentException("{$app} isn't installed at {$domain} on this server.");
    }

    /** @param  array{namespace: string, instance: string, spec_configmap: string}  $install */
    protected function recordDeploysFrom(Kubectl $cluster, string $app, array $install, string $who): void
    {
        $saved = app(AppSpecStore::class)->load($cluster, $install['namespace'], $install['spec_configmap']);
        if ($saved === null) {
            throw new RuntimeException("The saved record of {$app} could not be read.");
        }

        $meta = json_encode([...$saved['meta'], AppSpecStore::DEPLOYS_FROM => $who], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (! $cluster->patchConfigMap($install['namespace'], $install['spec_configmap'], ['meta.json' => $meta])->ok) {
            throw new RuntimeException("The saved record of {$app} could not be updated.");
        }

        if (! ToolRegistry::on($cluster)->registerSlug($app, [AppSpecStore::DEPLOYS_FROM => $who], $install['instance'] !== '' ? $install['instance'] : null)) {
            throw new RuntimeException("The server's list of apps could not be updated.");
        }
    }
}
