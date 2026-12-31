<?php

namespace App\Commands\App;

use App\Apps\AppResources;
use InvalidArgumentException;

use function Laravel\Prompts\table;

use RuntimeException;

class AppResourcesCommand extends AbstractAppResourcesCommand
{
    protected $signature = 'app:resources
        {environment=local : Environment the app is installed in}
        {--app= : Installed app slug}
        {--domain= : Host of the instance; needed when the app is installed more than once}
        {--context= : Target a specific kube-context}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'Show how much memory and processor time each part of an installed app uses and may use';

    public function handle(AppResources $resources): int
    {
        $json = $this->begin();

        try {
            $target = $this->target();
            $read = $resources->read($target['kubectl'], $target['spec'], $target['meta'], $target['row'], $target['environment']);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->failWith($e->getMessage());
        }

        if ($json) {
            $this->jsonOutput(['success' => true, 'app' => $target['spec']->slug, 'host' => $target['row']['host'] ?? null, ...$read]);

            return 0;
        }

        $limit = fn (?int $chosen, ?int $default, callable $say): string => $chosen !== null ? $say($chosen).' (yours)' : ($default !== null ? $say($default) : 'no limit');
        table(
            headers: ['Part', 'Memory used', 'Memory limit', 'Cores used', 'Core limit'],
            rows: array_map(fn (array $part): array => [
                $part['id'],
                self::megabytes($part['used']['memory_mb']),
                $limit($part['chosen']['memory_mb'], $part['default']['memory_mb'], self::megabytes(...)),
                self::cores($part['used']['cpu_m']),
                $limit($part['chosen']['cpu_m'], $part['default']['cpu_m'], self::cores(...)),
            ], $read['parts']),
        );
        $this->line("  <fg=gray>Change one with:</> larakube app:resources:set {$target['environment']} --app={$target['spec']->slug} --part=<part> --memory=1Gi --cpu=1");

        return 0;
    }
}
