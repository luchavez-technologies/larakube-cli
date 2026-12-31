<?php

namespace App\Commands\App;

use App\Services\Kubectl;
use App\Traits\DeploysClusterTool;
use App\Traits\FindsInstalledApp;
use App\Traits\RequiresFlagsWhenNonInteractive;
use LaraKube\AppSchema\AppSpec;

use function Laravel\Prompts\text;

use LaravelZero\Framework\Commands\Command;

/**
 * Shared by `app:resources` and `app:resources:set`.
 */
abstract class AbstractAppResourcesCommand extends Command
{
    use DeploysClusterTool, FindsInstalledApp, RequiresFlagsWhenNonInteractive;

    /**
     * @return array{kubectl: Kubectl, environment: string, spec: AppSpec, meta: array<string, mixed>, namespace: string, row: array<string, mixed>}
     */
    protected function target(): array
    {
        $slug = $this->flagOrPrompt('app', fn () => text('Which app?', required: true), 'the installed app', '--app=forgejo');
        $environment = (string) $this->argument('environment');
        $kubectl = Kubectl::forContext($this->resolveToolContext($environment, (string) ($this->option('context') ?: '') ?: null));

        return ['kubectl' => $kubectl, 'environment' => $environment, ...$this->installedAppOn($kubectl, $slug, trim((string) ($this->option('domain') ?? '')))];
    }

    protected static function megabytes(?int $megabytes): string
    {
        return $megabytes === null ? '-' : "{$megabytes} MB";
    }

    protected static function cores(?int $millicores): string
    {
        return $millicores === null ? '-' : rtrim(rtrim(number_format($millicores / 1000, 3, '.', ''), '0'), '.');
    }
}
