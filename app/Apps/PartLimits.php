<?php

namespace App\Apps;

use App\Support\Quantity;
use InvalidArgumentException;

/**
 * The most memory and processor time an owner lets each part of their app use, laid over what its
 * package sets (ADR 0074). A part is one container of one Deployment or StatefulSet, named
 * `<workload>/<container>` without the instance, so the name is the same on every server.
 *
 * @phpstan-type Limits array<string, array{memory?: string, cpu?: string}>
 * @phpstan-type Part array{id: string, kind: string, workload: string, container: string, requests: array<string, string>, limits: array<string, string>}
 */
final class PartLimits
{
    /** The key in an install's saved meta. */
    public const string META = 'limits';

    /** The key for the package's own limits of those parts, which the Go CLI shows next to the owner's. */
    public const string PACKAGE_META = 'package_limits';

    public const int MIN_MEMORY_BYTES = 32 * 1024 ** 2;

    public const int MIN_MILLICORES = 50;

    private const array KINDS = ['Deployment', 'StatefulSet'];

    /** What a part reserves once it has a limit, when its package reserves nothing: without it, Kubernetes would reserve the whole limit. */
    private const array SMALL_REQUEST = ['memory' => '64Mi', 'cpu' => '50m'];

    /**
     * The saved limits of an install, without anything unreadable.
     *
     * @param  array<string, mixed>  $meta
     * @return Limits
     */
    public static function saved(array $meta): array
    {
        $saved = [];
        foreach ((array) ($meta[self::META] ?? []) as $id => $limits) {
            $kept = array_filter(
                array_intersect_key((array) $limits, ['memory' => true, 'cpu' => true]),
                static fn (mixed $value): bool => is_string($value) && $value !== '',
            );
            if (is_string($id) && $kept !== []) {
                $saved[$id] = $kept;
            }
        }

        return $saved;
    }

    /**
     * The parts a render makes, with what each may use.
     *
     * @param  list<array<string, mixed>>  $documents
     * @return list<Part>
     */
    public static function parts(array $documents, string $instance): array
    {
        $parts = [];
        foreach ($documents as $document) {
            if (! in_array($document['kind'] ?? null, self::KINDS, true)) {
                continue;
            }
            $workload = (string) ($document['metadata']['name'] ?? '');
            foreach ((array) ($document['spec']['template']['spec']['containers'] ?? []) as $container) {
                $resources = (array) ($container['resources'] ?? []);
                $parts[] = [
                    'id' => self::id($workload, (string) ($container['name'] ?? ''), $instance),
                    'kind' => (string) $document['kind'],
                    'workload' => $workload,
                    'container' => (string) ($container['name'] ?? ''),
                    'requests' => array_map(strval(...), (array) ($resources['requests'] ?? [])),
                    'limits' => array_map(strval(...), (array) ($resources['limits'] ?? [])),
                ];
            }
        }

        return $parts;
    }

    /**
     * The package's own limits of the parts the owner sized, as an install's record keeps them.
     *
     * @param  list<array<string, mixed>>  $documents  rendered with the package's own limits
     * @param  Limits  $chosen
     * @return Limits
     */
    public static function packageLimits(array $documents, string $instance, array $chosen): array
    {
        $own = [];
        foreach (self::parts($documents, $instance) as $part) {
            $limits = array_intersect_key($part['limits'], ['memory' => true, 'cpu' => true]);
            if (isset($chosen[$part['id']]) && $limits !== []) {
                $own[$part['id']] = $limits;
            }
        }

        return $own;
    }

    /**
     * Lays the owner's limits over the rendered manifests. A limit for a part this version of the
     * app does not have is left out.
     *
     * @param  list<array<string, mixed>>  $documents
     * @param  Limits  $limits
     * @return list<array<string, mixed>>
     */
    public static function apply(array $documents, string $instance, array $limits): array
    {
        if ($limits === []) {
            return $documents;
        }

        foreach ($documents as $d => $document) {
            if (! in_array($document['kind'] ?? null, self::KINDS, true)) {
                continue;
            }
            foreach ((array) ($document['spec']['template']['spec']['containers'] ?? []) as $c => $container) {
                $id = self::id((string) ($document['metadata']['name'] ?? ''), (string) ($container['name'] ?? ''), $instance);
                foreach ($limits[$id] ?? [] as $resource => $limit) {
                    $resources = (array) ($container['resources'] ?? []);
                    $request = (string) ($resources['requests'][$resource] ?? self::SMALL_REQUEST[$resource]);
                    $container['resources'] = [
                        ...$resources,
                        'requests' => [...(array) ($resources['requests'] ?? []), $resource => self::smaller($resource, $request, $limit)],
                        'limits' => [...(array) ($resources['limits'] ?? []), $resource => $limit],
                    ];
                }
                $documents[$d]['spec']['template']['spec']['containers'][$c] = $container;
            }
        }

        return $documents;
    }

    /** A memory limit as it is saved: "1.5Gi" and "1536" (megabytes) are both "1536Mi". */
    public static function memory(string $value): string
    {
        $value = trim($value);
        $bytes = Quantity::bytes(ctype_digit($value) ? "{$value}Mi" : $value);
        if ($bytes < self::MIN_MEMORY_BYTES) {
            throw new InvalidArgumentException("'{$value}' is not a memory limit. Use a size of at least 32 MB, such as 512Mi or 2Gi.");
        }

        return Quantity::mebibytes($bytes);
    }

    /** A processor limit as it is saved: "1.5" (cores) and "1500m" are both "1500m". */
    public static function cpu(string $value): string
    {
        $millicores = Quantity::millicores($value);
        if ($millicores < self::MIN_MILLICORES) {
            throw new InvalidArgumentException("'{$value}' is not a processor limit. Use at least 50m, such as 500m or 2 (cores).");
        }

        return "{$millicores}m";
    }

    public static function amount(string $resource, string $quantity): int
    {
        return $resource === 'memory' ? Quantity::bytes($quantity) : Quantity::millicores($quantity);
    }

    private static function id(string $workload, string $container, string $instance): string
    {
        $suffix = "-{$instance}";

        return ($instance !== '' && str_ends_with($workload, $suffix) ? substr($workload, 0, -strlen($suffix)) : $workload)."/{$container}";
    }

    private static function smaller(string $resource, string $request, string $limit): string
    {
        return self::amount($resource, $request) > self::amount($resource, $limit) ? $limit : $request;
    }
}
