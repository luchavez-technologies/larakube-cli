<?php

namespace App\Commands\Service;

use App\Data\ExtraService;
use App\Traits\EmitsJsonOutput;
use App\Traits\InteractsWithProjectConfig;
use App\Traits\LaraKubeOutput;

use function Laravel\Prompts\table;

use LaravelZero\Framework\Commands\Command;

/** Lists the project's extra services (ADR 0066) and the address each has in every environment. */
class ServiceListCommand extends Command
{
    use EmitsJsonOutput, InteractsWithProjectConfig, LaraKubeOutput;

    protected $signature = 'service:list {--json : Emit machine-readable JSON output}';

    protected $description = 'List the extra services the project runs beside its app';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        $json ? $this->enableJsonMode() : $this->renderHeader();

        if (! $this->isLaraKubeProject(! $json)) {
            if ($json) {
                $this->jsonOutput(['success' => false, 'error' => 'This folder is not a LaraKube project.']);
            }

            return 1;
        }

        $config = $this->getProjectConfigObject((string) getcwd());
        $services = $config->getServices();
        $hosts = fn (ExtraService $service): array => array_filter(array_combine(
            $config->getEnvironments(),
            array_map(fn (string $environment): ?string => $service->host($config, $environment), $config->getEnvironments()),
        ));

        if ($json) {
            $this->jsonOutput(['success' => true, 'services' => array_map(fn (ExtraService $service): array => $service->toArray() + ['hosts' => $hosts($service)], $services)]);

            return 0;
        }

        if ($services === []) {
            $this->laraKubeInfo('This project runs no extra services. Add one with `larakube service:add <name> --image=… --port=…`.');

            return 0;
        }

        table(
            headers: ['Name', 'Image', 'Port', 'Address', 'Settings', 'Secrets'],
            rows: array_map(fn (ExtraService $service): array => [
                $service->name,
                $service->image,
                (string) $service->port,
                implode("\n", array_map(fn (string $environment, string $host): string => "{$environment}: {$host}", array_keys($hosts($service)), $hosts($service))) ?: 'none',
                implode(', ', array_keys($service->env)) ?: 'none',
                implode(', ', array_keys($service->secrets)) ?: 'none',
            ], $services),
        );

        return 0;
    }
}
