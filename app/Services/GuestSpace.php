<?php

namespace App\Services;

use App\Data\GuestQuota;
use App\Data\RestartAllowance;
use App\Support\Labels;
use App\Support\Quantity;
use Closure;
use InvalidArgumentException;

/**
 * Isolated per-team namespace (`larakube-guest-<token>`) on a shared cluster: Namespace with PSA
 * labels, ResourceQuota, LimitRange, NetworkPolicy, and scoped active-guest context so ClusterTool
 * resolves guest workloads cleanly without changing non-guest installs.
 */
final class GuestSpace
{
    public const string PREFIX = 'larakube-guest-';

    /** On the space's quota: the plan's own memory and processor time, without the room to replace an app. */
    public const string PLAN_MEMORY = 'larakube.app/plan-memory';

    public const string PLAN_CPU = 'larakube.app/plan-cpu';

    /** @var list<int> */
    public const array DEFAULT_PLEX_PORTS = [5432, 3306, 6379, 8333];

    /** What a container without its own figures is given, as the space's LimitRange sets it. */
    private const array CONTAINER_DEFAULTS = ['requests' => ['memory' => '64Mi', 'cpu' => '50m'], 'limits' => ['memory' => '256Mi']];

    private static ?string $activeGuestToken = null;

    public static function activeToken(): ?string
    {
        return self::$activeGuestToken;
    }

    /**
     * Runs `$callback` with all ClusterTool namespace resolutions scoped to `$token` when given.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function runAs(?string $token, Closure $callback): mixed
    {
        $previous = self::$activeGuestToken;
        self::$activeGuestToken = ($token !== null && trim($token) !== '')
            ? self::validateToken($token)
            : null;

        try {
            return $callback();
        } finally {
            self::$activeGuestToken = $previous;
        }
    }

    public static function validateToken(string $raw): string
    {
        $token = strtolower(trim($raw));
        if (preg_match('/^[a-z0-9]{4,32}$/', $token) !== 1) {
            throw new InvalidArgumentException("Invalid guest token '{$raw}'. Expected 4–32 lowercase alphanumeric characters.");
        }

        return $token;
    }

    public static function namespace(string $token): string
    {
        return self::PREFIX.self::validateToken($token);
    }

    /**
     * Labels applied out-of-band (`kubectl label --overwrite`) so tool initializers that run
     * `kubectl create namespace --dry-run=client -o yaml | kubectl apply -f -` never strip PSA
     * or guest-tracking labels via 3-way last-applied-configuration pruning.
     *
     * @return array<string, string>
     */
    public static function namespaceLabels(string $token): array
    {
        return [
            'app.kubernetes.io/managed-by' => 'larakube',
            'larakube.app/guest' => self::validateToken($token),
            'pod-security.kubernetes.io/enforce' => 'baseline',
            'pod-security.kubernetes.io/warn' => 'restricted',
        ];
    }

    /** @param list<int> $plexPorts */
    public static function renderManifests(string $token, GuestQuota $quota, array $plexPorts = self::DEFAULT_PLEX_PORTS): string
    {
        return self::renderDocuments($token, $quota, $plexPorts, labeledNamespace: true);
    }

    /**
     * Makes the space or brings its limits up to date. Before an install, pass `roomToReplace: false`:
     * the ceilings are then the plan alone, so a new app can never go into the room kept for
     * replacing one; `refreshAllowance()` puts the room back once the install is over.
     *
     * @param  list<int>  $plexPorts
     */
    public function ensure(Kubectl $cluster, string $token, GuestQuota $quota, array $plexPorts = self::DEFAULT_PLEX_PORTS, bool $roomToReplace = true): bool
    {
        $token = self::validateToken($token);
        $namespace = self::namespace($token);

        if (! $cluster->apply(self::renderDocuments($token, $quota, $plexPorts, labeledNamespace: false))->ok) {
            return false;
        }

        $labelArgs = ['label', 'namespace', $namespace, '--overwrite'];
        foreach (self::namespaceLabels($token) as $key => $value) {
            $labelArgs[] = "{$key}={$value}";
        }

        if (! $cluster->raw($labelArgs)->ok) {
            return false;
        }

        return ! $roomToReplace || $this->refreshAllowance($cluster, $namespace);
    }

    /**
     * The room the space needs to replace its hungriest app: for each app, one extra copy of every
     * part that starts its new copy before stopping the old one; then the largest of those. Parts
     * that stop first, and paused ones, need none.
     */
    public function allowance(Kubectl $cluster, string $namespace): RestartAllowance
    {
        $deployments = (array) (($cluster->raw(['get', 'deployments', '-n', $namespace, '-o', 'json', '--ignore-not-found'])->json() ?? [])['items'] ?? []);

        $apps = [];
        foreach ($deployments as $deployment) {
            $spec = is_array($deployment) ? (array) ($deployment['spec'] ?? []) : [];
            $replicas = (int) ($spec['replicas'] ?? 1);
            $extra = ($spec['strategy']['type'] ?? 'RollingUpdate') === 'RollingUpdate' ? self::extraCopies($spec['strategy']['rollingUpdate']['maxSurge'] ?? '25%', $replicas) : 0;
            if ($replicas < 1 || $extra < 1) {
                continue;
            }

            $labels = (array) ($deployment['metadata']['labels'] ?? []);
            $app = isset($labels[Labels::TOOL]) ? $labels[Labels::TOOL].'/'.($labels[Labels::INSTANCE] ?? '') : 'deployment/'.($deployment['metadata']['name'] ?? '');
            $copy = self::copySize((array) ($spec['template']['spec'] ?? []));
            for ($i = 0; $i < $extra; $i++) {
                $apps[$app] = ($apps[$app] ?? new RestartAllowance)->plus($copy);
            }
        }

        return array_reduce($apps, fn (RestartAllowance $most, RestartAllowance $app): RestartAllowance => $most->atLeast($app), new RestartAllowance);
    }

    /**
     * Sets the space's room for replacing an app from what runs in it now, keeping its plan. Run
     * before an app is restarted and after one is installed, updated or removed. A namespace that
     * isn't a rented space, or has no limits yet, is left alone.
     */
    public function refreshAllowance(Kubectl $cluster, string $namespace): bool
    {
        if (! str_starts_with($namespace, self::PREFIX)) {
            return true;
        }

        $quota = $cluster->raw(['get', 'resourcequota', 'guest-quota', '-n', $namespace, '-o', 'json', '--ignore-not-found'])->json();
        if (! is_array($quota)) {
            return true;
        }
        $storage = $cluster->raw(['get', 'resourcequota', 'guest-storage', '-n', $namespace, '-o', 'json', '--ignore-not-found'])->json() ?? [];
        $hard = (array) ($quota['spec']['hard'] ?? []);
        $annotations = (array) ($quota['metadata']['annotations'] ?? []);

        try {
            $token = self::validateToken(substr($namespace, strlen(self::PREFIX)));
            // A space set up before plans were written down has ceilings that are the plan itself.
            $plan = GuestQuota::fromOptions(
                memory: (string) ($annotations[self::PLAN_MEMORY] ?? $hard['requests.memory'] ?? ''),
                cpu: (string) ($annotations[self::PLAN_CPU] ?? $hard['requests.cpu'] ?? ''),
                storage: (string) ($storage['spec']['hard']['requests.storage'] ?? ''),
                pods: $hard['pods'] ?? null,
                pvcs: $storage['spec']['hard']['persistentvolumeclaims'] ?? null,
            );
            // A space already over its plan gets that much less room, so the room is never a way to grow.
            $used = (array) ($quota['status']['used'] ?? []);
            $needed = $this->allowance($cluster, $namespace);
            $plan = $plan->withAllowance(new RestartAllowance(
                max(0, $needed->memoryBytes - max(0, Quantity::bytes((string) ($used['requests.memory'] ?? '0')) - Quantity::bytes($plan->memory))),
                $needed->memoryLimitBytes,
                max(0, $needed->cpuMillicores - max(0, Quantity::millicores((string) ($used['requests.cpu'] ?? '0')) - Quantity::millicores($plan->cpu))),
            ));
        } catch (InvalidArgumentException) {
            return false;
        }

        return $cluster->apply(trim(view('k8s.guest.quota', ['token' => $token, 'namespace' => $namespace, 'quota' => $plan])->render())."\n")->ok;
    }

    /**
     * Why a release cannot go into a rented space: what it would reserve, added to what the space's
     * other apps reserve, is more than the space's plan. Null when it fits, and for a namespace that
     * is not a rented space or has no limits yet. The room for replacing an app is not counted: it
     * is for the moment two copies overlap, never for an app to grow into.
     *
     * @param  list<array<string, mixed>>  $documents  the release's manifests
     */
    public function whyTooBig(Kubectl $cluster, string $namespace, array $documents, string $app, string $instance): ?string
    {
        if (! str_starts_with($namespace, self::PREFIX)) {
            return null;
        }

        $quota = $cluster->raw(['get', 'resourcequota', 'guest-quota', '-n', $namespace, '-o', 'json', '--ignore-not-found'])->json();
        if (! is_array($quota)) {
            return null;
        }

        $hard = (array) ($quota['spec']['hard'] ?? []);
        $annotations = (array) ($quota['metadata']['annotations'] ?? []);
        $planMemory = Quantity::bytes((string) ($annotations[self::PLAN_MEMORY] ?? $hard['requests.memory'] ?? ''));
        $planCpu = Quantity::millicores((string) ($annotations[self::PLAN_CPU] ?? $hard['requests.cpu'] ?? ''));
        if ($planMemory === null || $planCpu === null) {
            return null;
        }

        $running = [];
        foreach (['deployments', 'statefulsets'] as $kind) {
            array_push($running, ...(array) (($cluster->raw(['get', $kind, '-n', $namespace, '-o', 'json', '--ignore-not-found'])->json() ?? [])['items'] ?? []));
        }
        $others = array_filter($running, function (mixed $workload) use ($app, $instance): bool {
            $labels = is_array($workload) ? (array) ($workload['metadata']['labels'] ?? []) : [];

            return ($labels[Labels::TOOL] ?? null) !== $app || ($labels[Labels::INSTANCE] ?? '') !== $instance;
        });

        $theirs = self::reserved($others);
        $wanted = self::reserved(array_filter($documents, fn (mixed $document): bool => is_array($document) && in_array($document['kind'] ?? null, ['Deployment', 'StatefulSet'], true)));

        $short = [];
        if ($theirs->memoryBytes + $wanted->memoryBytes > $planMemory) {
            $short[] = 'needs '.self::megabytes($wanted->memoryBytes).' of memory, and the space has '.self::megabytes(max(0, $planMemory - $theirs->memoryBytes)).' for it out of '.self::megabytes($planMemory);
        }
        if ($theirs->cpuMillicores + $wanted->cpuMillicores > $planCpu) {
            $short[] = 'needs '.self::cores($wanted->cpuMillicores).' of processor, and the space has '.self::cores(max(0, $planCpu - $theirs->cpuMillicores)).' for it out of '.self::cores($planCpu);
        }

        return $short === []
            ? null
            : 'This version does not fit in the space: it '.implode('; it also ', $short).'. Nothing was changed. Ask the server\'s owner for a bigger space, or make the app\'s parts smaller.';
    }

    public function remove(Kubectl $cluster, string $token, ?Closure $dropTenants = null): bool
    {
        $token = self::validateToken($token);
        $namespace = self::namespace($token);
        $registry = ToolRegistry::on($cluster);
        $entries = $registry->entriesForGuest($token);

        $ok = true;
        if ($dropTenants !== null && $entries !== []) {
            $ok = (bool) $dropTenants($entries);
        }

        $deleted = $cluster->raw(['delete', 'namespace', $namespace, '--ignore-not-found'])->ok;
        $unregistered = $registry->unregisterGuest($token);

        return $ok && $deleted && $unregistered;
    }

    /**
     * Live ResourceQuota consumption for a guest namespace.
     *
     * @return array{exists: bool, token: string, namespace: string, used: array<string, string>, hard: array<string, string>}
     */
    public function usage(Kubectl $cluster, string $token): array
    {
        $token = self::validateToken($token);
        $namespace = self::namespace($token);
        $quota = $cluster->raw(['get', 'resourcequota', 'guest-quota', '-n', $namespace, '-o', 'json', '--ignore-not-found'])->json();
        // Disk is counted by its own quota (a quota scoped by priority class can't count it).
        $storage = $cluster->raw(['get', 'resourcequota', 'guest-storage', '-n', $namespace, '-o', 'json', '--ignore-not-found'])->json();

        if (! is_array($quota)) {
            return [
                'exists' => false,
                'token' => $token,
                'namespace' => $namespace,
                'used' => [],
                'hard' => [],
            ];
        }

        $used = [];
        $hard = [];
        foreach ([$quota, is_array($storage) ? $storage : []] as $source) {
            foreach ((array) ($source['status']['used'] ?? []) as $key => $value) {
                $used[(string) $key] = (string) $value;
            }
            foreach ((array) ($source['status']['hard'] ?? []) as $key => $value) {
                $hard[(string) $key] = (string) $value;
            }
        }

        return [
            'exists' => true,
            'token' => $token,
            'namespace' => $namespace,
            'used' => $used,
            'hard' => $hard,
        ];
    }

    /**
     * What a set of workloads reserves while running: every copy of every part.
     *
     * @param  array<array-key, mixed>  $workloads
     */
    private static function reserved(array $workloads): RestartAllowance
    {
        $sum = new RestartAllowance;
        foreach ($workloads as $workload) {
            $spec = is_array($workload) ? (array) ($workload['spec'] ?? []) : [];
            $copy = self::copySize((array) ($spec['template']['spec'] ?? []));
            for ($i = 0; $i < (int) ($spec['replicas'] ?? 1); $i++) {
                $sum = $sum->plus($copy);
            }
        }

        return $sum;
    }

    private static function megabytes(int $bytes): string
    {
        return (int) ceil($bytes / 1024 ** 2).' MB';
    }

    private static function cores(int $millicores): string
    {
        return rtrim(rtrim(number_format($millicores / 1000, 2, '.', ''), '0'), '.').' of a core';
    }

    /** How many extra copies a part starts while it is replaced. */
    private static function extraCopies(mixed $maxSurge, int $replicas): int
    {
        return is_string($maxSurge) && str_ends_with($maxSurge, '%')
            ? (int) ceil($replicas * ((float) rtrim($maxSurge, '%')) / 100)
            : (int) $maxSurge;
    }

    /**
     * What one copy of a part counts for: its containers together, or its largest set-up step if
     * that is more.
     *
     * @param  array<string, mixed>  $pod
     */
    private static function copySize(array $pod): RestartAllowance
    {
        $size = function (mixed $container): RestartAllowance {
            $resources = is_array($container) ? (array) ($container['resources'] ?? []) : [];
            $figure = fn (string $kind, string $what): string => (string) ($resources[$kind][$what] ?? ($kind === 'requests' ? $resources['limits'][$what] ?? null : null) ?? self::CONTAINER_DEFAULTS[$kind][$what]);

            return new RestartAllowance(
                Quantity::bytes($figure('requests', 'memory')),
                Quantity::bytes($figure('limits', 'memory')),
                Quantity::millicores($figure('requests', 'cpu')),
            );
        };

        $running = array_reduce((array) ($pod['containers'] ?? []), fn (RestartAllowance $sum, mixed $container): RestartAllowance => $sum->plus($size($container)), new RestartAllowance);

        return array_reduce((array) ($pod['initContainers'] ?? []), fn (RestartAllowance $most, mixed $container): RestartAllowance => $most->atLeast($size($container)), $running);
    }

    /** @param list<int> $plexPorts */
    private static function renderDocuments(string $token, GuestQuota $quota, array $plexPorts, bool $labeledNamespace): string
    {
        $token = self::validateToken($token);
        $namespace = self::namespace($token);
        $ports = array_values(array_unique(array_map('intval', array_filter($plexPorts, fn (mixed $port): bool => is_numeric($port) && (int) $port > 0))));
        sort($ports);

        $data = [
            'token' => $token,
            'namespace' => $namespace,
            'quota' => $quota,
            'plexPorts' => $ports,
        ];

        $namespaceManifest = $labeledNamespace
            ? trim(view('k8s.guest.namespace', $data)->render())
            : "apiVersion: v1\nkind: Namespace\nmetadata:\n  name: {$namespace}";

        return implode("\n---\n", [
            $namespaceManifest,
            trim(GuestBackup::priorityClassYaml()),
            trim(view('k8s.guest.quota', $data)->render()),
            trim(view('k8s.guest.network-policy', $data)->render()),
        ])."\n";
    }
}
