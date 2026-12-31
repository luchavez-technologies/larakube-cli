<?php

namespace App\Traits;

use App\Apps\AppSpecStore;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use InvalidArgumentException;
use LaraKube\AppSchema\AppSpec;

/**
 * Finds an installed app and the package stored with it, for the `app:*` commands that work on
 * something already installed.
 */
trait FindsInstalledApp
{
    use EmitsJsonOutput, LaraKubeOutput;

    /**
     * @return array{spec: AppSpec, meta: array<string, mixed>, namespace: string, row: array<string, mixed>}
     */
    protected function installedAppOn(Kubectl $kubectl, string $slug, string $domain): array
    {
        $entries = ToolRegistry::on($kubectl)->entriesBySlug($slug);
        if ($entries === []) {
            throw new InvalidArgumentException("App '{$slug}' is not installed on this cluster.");
        }

        if ($domain !== '') {
            $entries = array_values(array_filter($entries, fn (array $row): bool => ($row['host'] ?? null) === $domain || ($row['instance'] ?? null) === $domain));
            if ($entries === []) {
                throw new InvalidArgumentException("No installed instance of '{$slug}' matches '{$domain}'.");
            }
        } elseif (count($entries) > 1) {
            throw new InvalidArgumentException("'{$slug}' is installed more than once. Pass --domain=<host>.");
        }

        $row = $entries[0];
        $row['instance'] = (string) ($row['instance'] ?? AppSpec::instanceSlugFromHost((string) ($row['host'] ?? '')));
        $configMap = $row['spec_configmap'] ?? null;
        if (! is_string($configMap) || $configMap === '') {
            throw new InvalidArgumentException("'{$slug}' was not installed from a package, so it can't be managed this way.");
        }

        $namespace = (string) ($row['namespace'] ?? '');
        $loaded = app(AppSpecStore::class)->load($kubectl, $namespace, $configMap);
        if ($loaded === null) {
            throw new InvalidArgumentException("Could not read the package stored with '{$slug}'.");
        }

        return ['spec' => $loaded['spec'], 'meta' => $loaded['meta'], 'namespace' => $namespace !== '' ? $namespace : $loaded['spec']->defaultNamespace(), 'row' => $row];
    }

    protected function failWith(string $message): int
    {
        if ((bool) $this->option('json')) {
            $this->jsonOutput(['success' => false, 'error' => $message]);
        } else {
            $this->laraKubeError($message);
        }

        return 1;
    }

    protected function begin(): bool
    {
        $json = (bool) $this->option('json');
        $json ? $this->enableJsonMode() : $this->renderHeader();

        return $json;
    }
}
