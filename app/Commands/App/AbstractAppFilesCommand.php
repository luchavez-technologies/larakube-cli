<?php

namespace App\Commands\App;

use App\Services\Kubectl;
use App\Traits\DeploysClusterTool;
use App\Traits\FindsAppFileSets;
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
    use DeploysClusterTool, FindsAppFileSets;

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

        return $this->targetOn($kubectl, $slug, trim((string) ($this->option('domain') ?? '')));
    }
}
