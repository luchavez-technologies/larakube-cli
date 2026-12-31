<?php

namespace App\Traits;

use App\Apps\AppFileSets;
use App\Services\Kubectl;
use LaraKube\AppSchema\AppSpec;

/**
 * Finds an installed app and one of its folder sets from the package stored with it, for the
 * `app:files:*` commands and the ones LaraKube Cloud runs. The command reads `--set` and, where it
 * has one, `--max-size-mb`.
 */
trait FindsAppFileSets
{
    use FindsInstalledApp;

    /**
     * @return array{kubectl: Kubectl, spec: AppSpec, namespace: string, instance: string, host: string, set: array{name: string, component: string, container: string, path: string, restart: ?string, max_size_mb: int, protected: list<string>, url: ?string}}
     */
    protected function targetOn(Kubectl $kubectl, string $slug, string $domain): array
    {
        ['spec' => $spec, 'namespace' => $namespace, 'row' => $row] = $this->installedAppOn($kubectl, $slug, $domain);
        $host = (string) ($row['host'] ?? '');
        $instance = (string) $row['instance'];

        $set = AppFileSets::set($spec, ((string) ($this->option('set') ?? '')) ?: null);
        $override = $this->hasOption('max-size-mb') ? (int) ($this->option('max-size-mb') ?? 0) : 0;
        if ($override > 0) {
            $set['max_size_mb'] = $override;
        }

        return ['kubectl' => $kubectl, 'spec' => $spec, 'namespace' => $namespace, 'instance' => $instance, 'host' => $host, 'set' => $set];
    }
}
