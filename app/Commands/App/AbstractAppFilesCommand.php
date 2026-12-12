<?php

namespace App\Commands\App;

use App\Apps\AppFileSets;
use App\Apps\AppSpecStore;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use App\Traits\DeploysClusterTool;
use App\Traits\EmitsJsonOutput;
use App\Traits\LaraKubeOutput;
use InvalidArgumentException;
use LaraKube\AppSchema\AppSpec;
use LaravelZero\Framework\Commands\Command;

/**
 * Shared by `app:files:list`, `app:files:push` and `app:files:remove`: finds the installed
 * instance and the folder set from the package stored with it, so the commands work for any app
 * that declares `files:` and need no release download.
 */
abstract class AbstractAppFilesCommand extends Command
{
    use DeploysClusterTool, EmitsJsonOutput, LaraKubeOutput;

    /**
     * @return array{kubectl: Kubectl, spec: AppSpec, namespace: string, instance: string, host: string, set: array{name: string, component: string, container: string, path: string, restart: ?string, max_size_mb: int, protected: list<string>, url: ?string}}
     */
    protected function target(): array
    {
        $slug = trim((string) ($this->option('app') ?? ''));
        if ($slug === '') {
            throw new InvalidArgumentException('Pass --app=<slug>.');
        }

        $env = (string) $this->argument('environment');
        $kubectl = Kubectl::forContext($this->resolveToolContext($env, (string) ($this->option('context') ?: '') ?: null));

        $entries = ToolRegistry::on($kubectl)->entriesBySlug($slug);
        if ($entries === []) {
            throw new InvalidArgumentException("App '{$slug}' is not installed on this cluster.");
        }

        $domain = trim((string) ($this->option('domain') ?? ''));
        if ($domain !== '') {
            $entries = array_values(array_filter($entries, fn (array $row): bool => ($row['host'] ?? null) === $domain || ($row['instance'] ?? null) === $domain));
            if ($entries === []) {
                throw new InvalidArgumentException("No installed instance of '{$slug}' matches '{$domain}'.");
            }
        } elseif (count($entries) > 1) {
            throw new InvalidArgumentException("'{$slug}' is installed more than once. Pass --domain=<host>.");
        }

        $row = $entries[0];
        $host = (string) ($row['host'] ?? '');
        $instance = (string) ($row['instance'] ?? AppSpec::instanceSlugFromHost($host));
        $configMap = $row['spec_configmap'] ?? null;
        if (! is_string($configMap) || $configMap === '') {
            throw new InvalidArgumentException("'{$slug}' was not installed from a package, so it has no folders to manage.");
        }

        $namespace = (string) ($row['namespace'] ?? '');
        $loaded = app(AppSpecStore::class)->load($kubectl, $namespace, $configMap);
        if ($loaded === null) {
            throw new InvalidArgumentException("Could not read the package stored with '{$slug}'.");
        }
        $spec = $loaded['spec'];
        $namespace = $namespace !== '' ? $namespace : $spec->defaultNamespace();

        $set = AppFileSets::set($spec, ((string) ($this->option('set') ?? '')) ?: null);
        $override = $this->hasOption('max-size-mb') ? (int) ($this->option('max-size-mb') ?? 0) : 0;
        if ($override > 0) {
            $set['max_size_mb'] = $override;
        }

        return ['kubectl' => $kubectl, 'spec' => $spec, 'namespace' => $namespace, 'instance' => $instance, 'host' => $host, 'set' => $set];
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
