<?php

namespace App\Apps;

use App\Data\ResourceRef;
use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Support\Quantity;
use Closure;
use InvalidArgumentException;
use LaraKube\AppSchema\AppSpec;
use RuntimeException;

/**
 * Reads and changes how much memory and processor time each part of an installed app may use.
 *
 * @phpstan-import-type Limits from PartLimits
 * @phpstan-import-type Part from PartLimits
 */
class AppResources
{
    /** Its services are shared by every app, and `plex:resources` sizes each one. */
    private const string PLEX = 'plex';

    private const int WAIT_SECONDS = 300;

    private const int LOOK_EVERY_SECONDS = 10;

    private const int GIVE_UP_AFTER_RESTARTS = 3;

    public function __construct(
        private readonly ManifestRenderer $renderer = new ManifestRenderer,
        private readonly AppSpecStore $specStore = new AppSpecStore,
    ) {}

    /**
     * Each part with its package's limits, the owner's own, and what it uses now.
     *
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $row
     * @return array{parts: list<array{id: string, kind: string, workload: string, container: string, default: array{memory_mb: ?int, cpu_m: ?int}, chosen: array{memory_mb: ?int, cpu_m: ?int}, used: array{memory_mb: ?int, cpu_m: ?int}}>, most: array{memory_mb: ?int, cpu_m: ?int}}
     */
    public function read(Kubectl $kubectl, AppSpec $spec, array $meta, array $row, string $environment): array
    {
        $this->assertSizable($spec);
        $namespace = $this->namespace($spec, $row);
        $saved = PartLimits::saved($meta);
        $used = [];
        $parts = [];
        foreach (PartLimits::parts($this->documents($spec, $meta, $row, $environment), (string) ($row['instance'] ?? '')) as $part) {
            $workload = "{$part['kind']}/{$part['workload']}";
            $used[$workload] ??= $this->inUse($kubectl, $namespace, $part['kind'], $part['workload']);
            $parts[] = [
                'id' => $part['id'],
                'kind' => $part['kind'],
                'workload' => $part['workload'],
                'container' => $part['container'],
                'default' => self::figures($part['limits']),
                'chosen' => self::figures($saved[$part['id']] ?? []),
                'used' => $used[$workload][$part['container']] ?? ['memory_mb' => null, 'cpu_m' => null],
            ];
        }

        return ['parts' => $parts, 'most' => self::figures($this->most($kubectl, $namespace))];
    }

    /**
     * Changes the limits of some parts and waits for each to come back. A part that does not come
     * back gets its earlier limits again, and nothing is saved.
     *
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $row
     * @param  array<string, array{memory?: ?string, cpu?: ?string}>  $changes  by part; null goes back to the package's own limit
     * @param  (Closure(string): void)|null  $progress
     * @return array{limits: Limits, restarted: list<string>}
     */
    public function change(Kubectl $kubectl, AppSpec $spec, array $meta, array $row, string $environment, array $changes, ?Closure $progress = null): array
    {
        $this->assertSizable($spec);
        $progress ??= static function (string $step): void {};
        $namespace = $this->namespace($spec, $row);
        $instance = (string) ($row['instance'] ?? '');
        $before = PartLimits::saved($meta);
        $documents = $this->documents($spec, $meta, $row, $environment);
        $known = array_column(PartLimits::parts($documents, $instance), 'id');

        $after = $before;
        $most = $this->most($kubectl, $namespace);
        foreach ($changes as $id => $change) {
            if (! in_array($id, $known, true)) {
                throw new InvalidArgumentException("{$spec->name} has no part '{$id}'. Its parts: ".implode(', ', $known).'.');
            }
            foreach (array_intersect_key($change, ['memory' => true, 'cpu' => true]) as $resource => $value) {
                if ($value === null) {
                    unset($after[$id][$resource]);

                    continue;
                }
                $limit = $resource === 'memory' ? PartLimits::memory($value) : PartLimits::cpu($value);
                if (isset($most[$resource]) && PartLimits::amount($resource, $limit) > PartLimits::amount($resource, $most[$resource])) {
                    throw new InvalidArgumentException("{$limit} is more than there is: '{$id}' can have up to {$most[$resource]}. Nothing was changed.");
                }
                $after[$id][$resource] = $limit;
            }
        }
        $after = array_filter($after, static fn (array $limits): bool => $limits !== []);

        $old = self::byWorkload(PartLimits::parts(PartLimits::apply($documents, $instance, $before), $instance));
        $new = self::byWorkload(PartLimits::parts(PartLimits::apply($documents, $instance, $after), $instance));
        $changed = array_keys(array_filter($new, static fn (array $parts, string $workload): bool => $parts !== $old[$workload], ARRAY_FILTER_USE_BOTH));

        $done = [];
        $restarted = [];
        foreach ($changed as $workload) {
            $done[] = $workload;
            [$kind, $name] = explode('/', $workload, 2);
            $earlier = array_keys($this->copies($kubectl, $namespace, $kind, $name));
            $progress("Changing what {$name} may use...");
            $problem = $this->resize($kubectl, $namespace, $new[$workload]);
            if ($problem === null && $this->isRunning($kubectl, $namespace, $kind, $name)) {
                // A rented space's room for replacing a part is sized to what the part now is.
                app(GuestSpace::class)->refreshAllowance($kubectl, $namespace);
                $progress("Waiting for {$name} to come back...");
                $problem = $this->whyNotBack($kubectl, $namespace, $kind, $name, $earlier);
                $restarted[] = $name;
            }
            if ($problem !== null) {
                $progress('It did not come back, so its earlier limits are put back...');
                foreach ($done as $undo) {
                    $this->resize($kubectl, $namespace, $old[$undo]);
                }
                app(GuestSpace::class)->refreshAllowance($kubectl, $namespace);

                throw new RuntimeException("{$name} did not start with these limits, so its earlier ones were put back. It may need more memory. ({$problem})");
            }
        }

        $record = json_encode(array_diff_key($meta, [PartLimits::META => true, PartLimits::PACKAGE_META => true]) + array_filter([
            PartLimits::META => $after,
            PartLimits::PACKAGE_META => PartLimits::packageLimits($documents, $instance, $after),
        ]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (! $kubectl->patchConfigMap($namespace, $this->specStore->configMapName($spec, $instance), ['meta.json' => $record])->ok) {
            throw new RuntimeException('The parts have their new limits, but they could not be saved, so an update would undo them. Set them again.');
        }

        return ['limits' => $after, 'restarted' => $restarted];
    }

    /**
     * The app's manifests with the package's own limits.
     *
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $row
     * @return list<array<string, mixed>>
     */
    private function documents(AppSpec $spec, array $meta, array $row, string $environment): array
    {
        return array_values($this->renderer->render($spec, RenderContext::forInstall($spec, $row, $meta, $environment)->withPartLimits([]))->documents);
    }

    /**
     * Writes only the sizes of a workload's containers, so everything else on it stays as it is.
     *
     * @param  list<Part>  $parts
     */
    private function resize(Kubectl $kubectl, string $namespace, array $parts): ?string
    {
        $containers = array_map(static fn (array $part): array => [
            'name' => $part['container'],
            'resources' => [
                'requests' => [...['memory' => null, 'cpu' => null], ...$part['requests']],
                'limits' => [...['memory' => null, 'cpu' => null], ...$part['limits']],
            ],
        ], $parts);
        $patched = $kubectl->patchWorkload($namespace, $parts[0]['kind'], $parts[0]['workload'], ['spec' => ['template' => ['spec' => ['containers' => $containers]]]]);

        return $patched->ok ? null : $patched->error;
    }

    /**
     * Waits for a workload's new copy. One that keeps stopping is given up on at once: an app that
     * runs one copy at a time is down until its earlier limits are back.
     *
     * @param  list<string>  $earlier  the copies from before the change
     */
    private function whyNotBack(Kubectl $kubectl, string $namespace, string $kind, string $name, array $earlier): ?string
    {
        for ($waited = 0; $waited < self::WAIT_SECONDS; $waited += self::LOOK_EVERY_SECONDS) {
            $ready = $kubectl->rolloutStatus($namespace, $name, self::LOOK_EVERY_SECONDS, strtolower($kind));
            if ($ready->ok) {
                return null;
            }
            foreach (array_diff_key($this->copies($kubectl, $namespace, $kind, $name), array_flip($earlier)) as $copy) {
                foreach ((array) ($copy['status']['containerStatuses'] ?? []) as $container) {
                    $ended = $container['lastState']['terminated']['reason'] ?? $container['state']['terminated']['reason'] ?? null;
                    if ($ended === 'OOMKilled') {
                        return 'it ran out of memory';
                    }
                    if ((int) ($container['restartCount'] ?? 0) >= self::GIVE_UP_AFTER_RESTARTS) {
                        return 'it keeps stopping';
                    }
                }
            }
        }

        return $ready->error;
    }

    /** @return array<string, array<string, mixed>> a workload's running copies, by name */
    private function copies(Kubectl $kubectl, string $namespace, string $kind, string $name): array
    {
        $selector = $this->selector($kubectl, $namespace, $kind, $name);
        $pods = $selector === '' ? [] : (array) (($kubectl->raw(['get', 'pods', '-n', $namespace, '-l', $selector, '-o', 'json'])->json() ?? [])['items'] ?? []);

        return array_combine(array_map(static fn (array $pod): string => (string) ($pod['metadata']['name'] ?? ''), $pods), $pods);
    }

    /** What picks out a workload's copies, or '' when it can't be read. */
    private function selector(Kubectl $kubectl, string $namespace, string $kind, string $name): string
    {
        $labels = (array) ($kubectl->get(new ResourceRef($kind, $name, $namespace))['spec']['selector']['matchLabels'] ?? []);

        return implode(',', array_map(static fn (string $key, mixed $value): string => "{$key}={$value}", array_keys($labels), $labels));
    }

    private function isRunning(Kubectl $kubectl, string $namespace, string $kind, string $name): bool
    {
        return (int) ($kubectl->get(new ResourceRef($kind, $name, $namespace))['spec']['replicas'] ?? 1) > 0;
    }

    /**
     * The most one part can have: the rented space's plan, or else the largest server of the
     * cluster. Empty when neither can be read.
     *
     * @return array{memory?: string, cpu?: string}
     */
    private function most(Kubectl $kubectl, string $namespace): array
    {
        if (str_starts_with($namespace, GuestSpace::PREFIX)) {
            $quota = $kubectl->get(new ResourceRef('ResourceQuota', 'guest-quota', $namespace));
            $annotations = (array) ($quota['metadata']['annotations'] ?? []);

            return array_filter([
                'memory' => (string) ($annotations[GuestSpace::PLAN_MEMORY] ?? ''),
                'cpu' => (string) ($annotations[GuestSpace::PLAN_CPU] ?? ''),
            ]);
        }

        $memory = $cpu = 0;
        foreach ((array) (($kubectl->raw(['get', 'nodes', '-o', 'json'])->json() ?? [])['items'] ?? []) as $node) {
            $memory = max($memory, Quantity::bytes((string) ($node['status']['capacity']['memory'] ?? '')));
            $cpu = max($cpu, Quantity::millicores((string) ($node['status']['capacity']['cpu'] ?? '')));
        }

        return array_filter(['memory' => $memory > 0 ? Quantity::mebibytes($memory) : '', 'cpu' => $cpu > 0 ? "{$cpu}m" : '']);
    }

    /**
     * What each container of a workload uses now, the largest of its copies. Empty when the server
     * has no figures to read: they are then left out, never guessed.
     *
     * @return array<string, array{memory_mb: int, cpu_m: int}>
     */
    private function inUse(Kubectl $kubectl, string $namespace, string $kind, string $workload): array
    {
        $selector = $this->selector($kubectl, $namespace, $kind, $workload);
        if ($selector === '') {
            return [];
        }
        $top = $kubectl->raw(['top', 'pods', '-n', $namespace, '-l', $selector, '--containers', '--no-headers'], timeoutSeconds: 20);

        $used = [];
        foreach ($top->ok ? (preg_split('/\R/', trim($top->output)) ?: []) : [] as $line) {
            $columns = preg_split('/\s+/', trim($line)) ?: [];
            if (count($columns) >= 4) {
                $used[$columns[1]] = [
                    'memory_mb' => max($used[$columns[1]]['memory_mb'] ?? 0, (int) round(Quantity::bytes($columns[3]) / 1024 ** 2)),
                    'cpu_m' => max($used[$columns[1]]['cpu_m'] ?? 0, Quantity::millicores($columns[2])),
                ];
            }
        }

        return $used;
    }

    /**
     * @param  array<string, string>  $limits
     * @return array{memory_mb: ?int, cpu_m: ?int}
     */
    private static function figures(array $limits): array
    {
        return [
            'memory_mb' => isset($limits['memory']) ? intdiv(Quantity::bytes($limits['memory']), 1024 ** 2) : null,
            'cpu_m' => isset($limits['cpu']) ? Quantity::millicores($limits['cpu']) : null,
        ];
    }

    /**
     * @param  list<Part>  $parts
     * @return array<string, list<Part>>
     */
    private static function byWorkload(array $parts): array
    {
        $workloads = [];
        foreach ($parts as $part) {
            $workloads["{$part['kind']}/{$part['workload']}"][] = $part;
        }

        return $workloads;
    }

    private function assertSizable(AppSpec $spec): void
    {
        if ($spec->slug === self::PLEX) {
            throw new InvalidArgumentException('Plex Commons has its own sizes, one for each service. Change them with `larakube plex:resources`.');
        }
    }

    /** @param  array<string, mixed>  $row */
    private function namespace(AppSpec $spec, array $row): string
    {
        return is_string($row['namespace'] ?? null) && $row['namespace'] !== ''
            ? $row['namespace']
            : AppNamespace::for($spec, is_string($row['guest'] ?? null) && $row['guest'] !== '' ? $row['guest'] : null);
    }
}
