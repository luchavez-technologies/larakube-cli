<?php

namespace App\Traits;

use App\Services\Kubectl;
use App\Support\K8sAnnotations;

/**
 * Pause/resume every Deployment in a project environment's own namespace —
 * unlike Cluster Tools, a project environment owns its namespace outright,
 * so no --component/ToolInstance scoping is needed, just "every Deployment
 * in this namespace" — while remembering each one's real prior replica
 * count durably via the same k8s annotation Cluster Tools' pause uses, so
 * resuming restores what was actually running instead of guessing 1.
 *
 * CronJobs (the Laravel scheduler) have no replica count, so Stop suspends
 * them instead — otherwise the scheduler keeps creating a Job every minute
 * while everything else is paused. Each one Stop suspends gets a marker, so
 * Start resumes only those and leaves a CronJob suspended on purpose alone.
 */
trait RemembersAppReplicaCounts
{
    protected function stopNamespaceDeployments(Kubectl $cluster, string $namespace): void
    {
        foreach ($this->enumerateDeployments($cluster, $namespace) as $name => $replicas) {
            if ($replicas < 1) {
                continue; // already stopped — idempotent no-op
            }

            $cluster->raw(['annotate', 'deployment', $name, '-n', $namespace, K8sAnnotations::PAUSED_REPLICAS_ANNOTATION."={$replicas}", '--overwrite']);
            $cluster->scale($namespace, $name, 0);
        }
    }

    /**
     * Suspend every running CronJob in the namespace and remove the Jobs it
     * still has running, so nothing it started keeps going (or keeps waiting
     * on a web pod that is now scaled to zero).
     */
    protected function suspendNamespaceCronJobs(Kubectl $cluster, string $namespace): void
    {
        foreach ($this->enumerateCronJobs($cluster, $namespace) as $name => $cronJob) {
            if ($cronJob['suspended']) {
                continue; // already suspended (by Stop or on purpose) — leave it as it is
            }

            $cluster->raw(['annotate', 'cronjob', $name, '-n', $namespace, K8sAnnotations::PAUSED_CRONJOB_ANNOTATION.'=true', '--overwrite']);
            $cluster->suspendCronJob($namespace, $name, true);

            foreach ($cronJob['activeJobs'] as $job) {
                $cluster->raw(['delete', 'job', $job, '-n', $namespace, '--ignore-not-found']);
            }
        }
    }

    /** Resume only the CronJobs Stop suspended (they carry its marker). */
    protected function resumeNamespaceCronJobs(Kubectl $cluster, string $namespace): void
    {
        foreach ($this->enumerateCronJobs($cluster, $namespace) as $name => $cronJob) {
            if (! $cronJob['pausedByStop']) {
                continue;
            }

            if ($cronJob['suspended']) {
                $cluster->suspendCronJob($namespace, $name, false);
            }

            $cluster->raw(['annotate', 'cronjob', $name, '-n', $namespace, K8sAnnotations::PAUSED_CRONJOB_ANNOTATION.'-']);
        }
    }

    protected function startNamespaceDeployments(Kubectl $cluster, string $namespace): void
    {
        foreach ($this->enumerateDeployments($cluster, $namespace) as $name => $replicas) {
            if ($replicas > 0) {
                continue; // already running — idempotent no-op
            }

            $restore = $this->pausedReplicas($cluster, $namespace, $name) ?? 1;
            $cluster->scale($namespace, $name, $restore);
            $cluster->raw(['annotate', 'deployment', $name, '-n', $namespace, K8sAnnotations::PAUSED_REPLICAS_ANNOTATION.'-']);
        }
    }

    /** @return array<string, int> deployment name => live replica count, every Deployment in the namespace. */
    private function enumerateDeployments(Kubectl $cluster, string $namespace): array
    {
        $result = $cluster->raw(['get', 'deployments', '-n', $namespace, '-o', 'json']);
        $decoded = json_decode($result->output, true);

        $out = [];
        foreach ($decoded['items'] ?? [] as $item) {
            $name = $item['metadata']['name'] ?? null;
            if ($name === null) {
                continue;
            }
            $out[$name] = (int) ($item['spec']['replicas'] ?? 0);
        }

        return $out;
    }

    /** @return array<string, array{suspended: bool, pausedByStop: bool, activeJobs: list<string>}> every CronJob in the namespace. */
    private function enumerateCronJobs(Kubectl $cluster, string $namespace): array
    {
        $result = $cluster->raw(['get', 'cronjobs', '-n', $namespace, '-o', 'json']);
        $decoded = json_decode($result->output, true);

        $out = [];
        foreach ($decoded['items'] ?? [] as $item) {
            $name = $item['metadata']['name'] ?? null;
            if ($name === null) {
                continue;
            }

            $out[$name] = [
                'suspended' => (bool) ($item['spec']['suspend'] ?? false),
                'pausedByStop' => isset($item['metadata']['annotations'][K8sAnnotations::PAUSED_CRONJOB_ANNOTATION]),
                'activeJobs' => array_values(array_filter(
                    array_map(static fn (array $ref): ?string => $ref['name'] ?? null, $item['status']['active'] ?? []),
                    static fn (?string $job): bool => $job !== null && $job !== '',
                )),
            ];
        }

        return $out;
    }

    private function pausedReplicas(Kubectl $cluster, string $namespace, string $deployment): ?int
    {
        $result = $cluster->raw(['get', "deployment/{$deployment}", '-n', $namespace, '-o', 'jsonpath={.metadata.annotations.'.str_replace('.', '\\.', K8sAnnotations::PAUSED_REPLICAS_ANNOTATION).'}', '--ignore-not-found']);
        $output = trim($result->output);

        return $output === '' ? null : (int) $output;
    }
}
