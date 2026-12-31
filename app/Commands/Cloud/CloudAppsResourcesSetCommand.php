<?php

namespace App\Commands\Cloud;

use App\Apps\AppResources;
use InvalidArgumentException;
use Throwable;

/**
 * Changes how much memory and processor time the parts of an installed app may use, for LaraKube
 * Cloud, and reports what they then use and may use.
 */
class CloudAppsResourcesSetCommand extends AbstractCloudAppEnvCommand
{
    protected $signature = 'cloud:apps:resources:set
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--domain= : The app\'s host}
        {--guest= : Guest team token when the app is in an isolated guest namespace}
        {--limits= : JSON by part, such as {"web/app":{"memory_mb":512,"cpu_m":null}}; null goes back to the app\'s own limit}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Change what the parts of an installed app may use, for LaraKube Cloud';

    public function handle(AppResources $resources): int
    {
        if ((bool) $this->option('json')) {
            $this->enableJsonMode();
        }
        $result = ['success' => false, 'host' => null, 'limits' => null, 'restarted' => [], 'resources' => null, 'error' => null];

        try {
            $changes = $this->changes();
            $target = $this->target();
            $result['host'] = $target['domain'];
            $result = [...$result, ...$resources->change(
                $target['cluster'], $target['spec'], $target['meta'], $target['row'], 'production', $changes,
                fn (string $step) => $this->laraKubeInfo($step),
            )];
            // What the parts have now, so Cloud needs no second job to show it.
            $target = $this->target();
            $result['resources'] = $resources->read($target['cluster'], $target['spec'], $target['meta'], $target['row'], 'production');
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        return $this->finish($result);
    }

    /** @return array<string, array{memory?: ?string, cpu?: ?string}> */
    private function changes(): array
    {
        $given = json_decode((string) ($this->option('limits') ?? ''), true);
        $changes = [];
        foreach (is_array($given) ? $given : [] as $part => $limits) {
            foreach (['memory_mb' => ['memory', 'Mi'], 'cpu_m' => ['cpu', 'm']] as $key => [$resource, $unit]) {
                if (! is_array($limits) || ! array_key_exists($key, $limits)) {
                    continue;
                }
                if ($limits[$key] !== null && ! is_int($limits[$key])) {
                    throw new InvalidArgumentException("The limits of '{$part}' are not whole numbers.");
                }
                $changes[(string) $part][$resource] = $limits[$key] === null ? null : $limits[$key].$unit;
            }
        }
        if ($changes === []) {
            throw new InvalidArgumentException('Pass --limits=<JSON with the limits to change>.');
        }

        return $changes;
    }
}
