<?php

namespace App\Services;

use App\Data\GuestQuota;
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

    /** @var list<int> */
    public const array DEFAULT_PLEX_PORTS = [5432, 3306, 6379, 8333];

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

    /** @param list<int> $plexPorts */
    public function ensure(Kubectl $cluster, string $token, GuestQuota $quota, array $plexPorts = self::DEFAULT_PLEX_PORTS): bool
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

        return $cluster->raw($labelArgs)->ok;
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
