<?php

namespace App\Services\K8s;

use App\Services\Kubectl;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Finds what a cluster no longer uses: namespaces nothing runs in, and finished pods that nothing
 * will clean up. Read-only. It reads names, kinds and types only, never a Secret's values.
 *
 * A namespace is
 *   - empty: only what Kubernetes puts in every namespace, plus access grants (Roles, RoleBindings,
 *     ServiceAccounts). Safe to remove.
 *   - idle: no workloads, but ConfigMaps, Secrets, Services or Ingresses that may still matter.
 *   - data: no workloads, but a PersistentVolumeClaim. Never removed by LaraKube.
 * Namespaces with a workload or a running pod are in use and not listed.
 */
final class ClusterTidyInspector
{
    /** Namespaces never offered for removal, whatever they hold. */
    public const array PROTECTED_NAMESPACES = ['default', 'kube-system', 'kube-public', 'kube-node-lease', 'traefik', 'larakube-access'];

    /** A finished pod is stale once it is this old. */
    public const int STALE_POD_HOURS = 24;

    private const string KINDS = 'pods,deployments,statefulsets,daemonsets,jobs,cronjobs,persistentvolumeclaims,services,ingresses,configmaps,secrets,serviceaccounts,roles,rolebindings';

    private const string COLUMNS = 'KIND:.kind,NAMESPACE:.metadata.namespace,NAME:.metadata.name,TYPE:.type,PHASE:.status.phase,REASON:.status.reason,OWNER:.metadata.ownerReferences[0].kind,CREATED:.metadata.creationTimestamp';

    private const array WORKLOAD_KINDS = ['Deployment', 'StatefulSet', 'DaemonSet', 'Job', 'CronJob'];

    private const array GRANT_KINDS = ['Role', 'RoleBinding', 'ServiceAccount'];

    /** Kinds Kubernetes keeps by itself, which say nothing about whether a namespace is used. */
    private const array NOISE_KINDS = ['events', 'events.events.k8s.io', 'endpoints', 'endpointslices.discovery.k8s.io', 'leases.coordination.k8s.io', 'controllerrevisions.apps', 'podtemplates', 'limitranges', 'resourcequotas'];

    private const array SETTING_KINDS = ['ConfigMap', 'Secret', 'Service', 'Ingress'];

    /**
     * @return array{
     *     namespaces: list<array{name: string, state: 'empty'|'idle'|'data', removable: bool, contents: list<string>}>,
     *     pods: list<array{namespace: string, name: string, phase: string, reason: ?string, age_hours: int}>
     * }
     */
    public function inspect(Kubectl $kubectl, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        $namespaces = $this->rows($kubectl, ['get', 'namespaces', '-o', 'custom-columns=NAME:.metadata.name,PHASE:.status.phase', '--no-headers']);
        $objects = $this->rows($kubectl, ['get', self::KINDS, '--all-namespaces', '-o', 'custom-columns='.self::COLUMNS, '--no-headers']);

        $byNamespace = [];
        $pods = [];
        foreach ($objects as $row) {
            [$kind, $namespace, $name, $type, $phase, $reason, $owner, $created] = array_pad($row, 8, null);
            if ($kind === null || $namespace === null || $name === null) {
                continue;
            }

            $byNamespace[$namespace][] = ['kind' => $kind, 'name' => $name, 'type' => $type, 'phase' => $phase];

            if ($kind === 'Pod' && in_array($phase, ['Succeeded', 'Failed'], true) && $owner !== 'Job') {
                // A Job's pods are its history: the Job (or its CronJob) keeps and prunes them on purpose.
                $age = $created !== null ? (int) CarbonImmutable::parse($created)->diffInHours($now) : 0;
                if ($age >= self::STALE_POD_HOURS) {
                    $pods[] = ['namespace' => $namespace, 'name' => $name, 'phase' => $phase, 'reason' => $reason, 'age_hours' => $age];
                }
            }
        }

        $report = [];
        foreach ($namespaces as [$name, $phase]) {
            if ($name === null || $phase !== 'Active' || in_array($name, self::PROTECTED_NAMESPACES, true)) {
                continue;
            }

            $entry = $this->classify($name, $byNamespace[$name] ?? []);
            if ($entry !== null) {
                $report[] = $entry;
            }
        }

        return ['namespaces' => $report, 'pods' => $pods];
    }

    /**
     * What still stands in the way of removing a namespace the report called empty, checked over every
     * kind the cluster lists, custom resources included. Empty when it is safe to remove.
     *
     * @return list<string>
     */
    public function blockersBeforeRemoval(Kubectl $kubectl, string $namespace): array
    {
        if (in_array($namespace, self::PROTECTED_NAMESPACES, true)) {
            return ["{$namespace} is never removed"];
        }

        $kinds = array_values(array_filter(
            $this->lines($kubectl, ['api-resources', '--namespaced', '--verbs=list', '-o', 'name']),
            fn (string $kind): bool => ! in_array($kind, self::NOISE_KINDS, true) && ! str_ends_with($kind, '.metrics.k8s.io'),
        ));

        if ($kinds === []) {
            return ['could not list what the namespace holds'];
        }

        $blockers = [];
        foreach ($this->rows($kubectl, ['get', implode(',', $kinds), '-n', $namespace, '-o', 'custom-columns=KIND:.kind,NAME:.metadata.name,TYPE:.type,PHASE:.status.phase', '--no-headers', '--ignore-not-found']) as $row) {
            [$kind, $name, $type, $phase] = array_pad($row, 4, null);
            if ($kind === null || $name === null) {
                continue;
            }

            $object = ['kind' => $kind, 'name' => $name, 'type' => $type, 'phase' => $phase];
            $finishedPod = $kind === 'Pod' && in_array($phase, ['Succeeded', 'Failed'], true);
            if ($finishedPod || $this->isBoilerplate($object) || in_array($kind, self::GRANT_KINDS, true)) {
                continue;
            }

            $blockers[] = "{$kind}/{$name}";
        }

        return $blockers;
    }

    /**
     * @param  list<array{kind: string, name: string, type: ?string, phase: ?string}>  $objects
     * @return array{name: string, state: 'empty'|'idle'|'data', removable: bool, contents: list<string>}|null
     */
    private function classify(string $namespace, array $objects): ?array
    {
        $contents = [];
        $hasSettings = false;
        $hasData = false;

        foreach ($objects as $object) {
            $kind = $object['kind'];

            if (in_array($kind, self::WORKLOAD_KINDS, true)
                || ($kind === 'Pod' && ! in_array($object['phase'], ['Succeeded', 'Failed'], true))) {
                return null;
            }

            if ($kind === 'Pod' || $this->isBoilerplate($object)) {
                continue;
            }

            if ($kind === 'PersistentVolumeClaim') {
                $hasData = true;
            } elseif (in_array($kind, self::SETTING_KINDS, true)) {
                $hasSettings = true;
            } elseif (! in_array($kind, self::GRANT_KINDS, true)) {
                $hasSettings = true;
            }

            $contents[] = "{$kind}/{$object['name']}";
        }

        $state = $hasData ? 'data' : ($hasSettings ? 'idle' : 'empty');

        return ['name' => $namespace, 'state' => $state, 'removable' => $state === 'empty', 'contents' => $contents];
    }

    /** What Kubernetes creates in every namespace by itself. */
    private function isBoilerplate(array $object): bool
    {
        return ($object['kind'] === 'ConfigMap' && $object['name'] === 'kube-root-ca.crt')
            || ($object['kind'] === 'ServiceAccount' && $object['name'] === 'default')
            || ($object['kind'] === 'Secret' && $object['type'] === 'kubernetes.io/service-account-token');
    }

    /**
     * @param  list<string>  $args
     * @return list<string>
     */
    private function lines(Kubectl $kubectl, array $args): array
    {
        return array_values(array_filter(array_map(
            fn (array $row): string => (string) ($row[0] ?? ''),
            $this->rows($kubectl, $args),
        )));
    }

    /**
     * @param  list<string>  $args
     * @return list<list<?string>>
     */
    private function rows(Kubectl $kubectl, array $args): array
    {
        $result = $kubectl->raw($args, timeoutSeconds: 60);
        if (! $result->ok) {
            throw new RuntimeException('Could not read the cluster: '.trim($result->output));
        }

        $rows = [];
        foreach (preg_split('/\R/', trim($result->output)) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }

            $rows[] = array_map(fn (string $value): ?string => $value === '<none>' ? null : $value, preg_split('/\s+/', trim($line)) ?: []);
        }

        return $rows;
    }
}
