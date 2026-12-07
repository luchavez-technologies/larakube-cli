<?php

namespace App\Commands\Guest;

use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Traits\DeploysClusterTool;
use App\Traits\EmitsJsonOutput;
use App\Traits\LaraKubeOutput;

use function Laravel\Prompts\table;

use LaravelZero\Framework\Commands\Command;

/**
 * Reports ResourceQuota consumption for an isolated guest namespace (`larakube-guest-<token>`).
 */
class GuestShowCommand extends Command
{
    use DeploysClusterTool, EmitsJsonOutput, LaraKubeOutput;

    protected $signature = 'guest:show
        {token : Guest team token}
        {--environment=local : Cloud environment whose cluster hosts the guest}
        {--context= : Target a specific kube-context}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Show live resource quota usage for an isolated guest namespace';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        } else {
            $this->renderHeader();
        }

        $env = (string) ($this->option('environment') ?: 'local');
        $token = GuestSpace::validateToken((string) $this->argument('token'));
        $context = $this->resolveToolContext($env, (string) ($this->option('context') ?: '') ?: null);
        $usage = app(GuestSpace::class)->usage(Kubectl::forContext($context), $token);

        if ($json) {
            $this->jsonOutput($usage);

            return 0;
        }

        if (! $usage['exists']) {
            $this->laraKubeInfo("Guest namespace {$usage['namespace']} has no ResourceQuota yet.");

            return 0;
        }

        $rows = [];
        foreach (['requests.memory', 'limits.memory', 'requests.cpu', 'limits.cpu', 'requests.storage', 'persistentvolumeclaims', 'pods'] as $resource) {
            $rows[] = [
                $resource,
                $usage['used'][$resource] ?? '0',
                $usage['hard'][$resource] ?? '—',
            ];
        }

        table(headers: ['Resource', 'Used', 'Limit'], rows: $rows);

        return 0;
    }
}
