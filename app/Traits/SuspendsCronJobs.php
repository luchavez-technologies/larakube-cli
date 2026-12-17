<?php

namespace App\Traits;

use App\Services\Kubectl;
use App\Support\K8sAnnotations;

/**
 * Pausing for CronJobs. A CronJob has no replica count to scale to zero, so a
 * pause suspends it instead, or it keeps starting a Job on its schedule while
 * everything else is paused. Each CronJob a pause suspends gets a marker, so
 * resuming turns back on only those and leaves one suspended on purpose alone.
 *
 * Shared by a project's `stop`/`start` and an app's `tool:pause`/`tool:resume`.
 */
trait SuspendsCronJobs
{
    /**
     * Suspend one CronJob and remove the Jobs it still has running, so nothing
     * it started keeps going (or keeps waiting on pods that are now at zero).
     * Pausing again removes a Job that an earlier pause missed.
     *
     * @param  array<string, mixed>  $cronJob  its `kubectl get -o json` object
     * @return bool|null true if it changed anything, false if it was already suspended, null if a step failed
     */
    protected function suspendCronJobForPause(Kubectl $cluster, string $namespace, array $cronJob): ?bool
    {
        $name = (string) ($cronJob['metadata']['name'] ?? '');
        if ($name === '') {
            return false;
        }

        if ((bool) ($cronJob['spec']['suspend'] ?? false)) {
            if (! isset($cronJob['metadata']['annotations'][K8sAnnotations::PAUSED_CRONJOB_ANNOTATION])) {
                return false; // suspended on purpose: leave it and its Jobs as they are
            }

            $removed = $this->removeRunningJobs($cluster, $namespace, $cronJob);

            return $removed === null ? null : $removed > 0;
        }

        $cluster->raw(['annotate', 'cronjob', $name, '-n', $namespace, K8sAnnotations::PAUSED_CRONJOB_ANNOTATION.'=true', '--overwrite']);
        if (! $cluster->suspendCronJob($namespace, $name, true)->ok) {
            return null;
        }

        return $this->removeRunningJobs($cluster, $namespace, $cronJob) === null ? null : true;
    }

    /**
     * Turn back on a CronJob that a pause suspended (it carries the marker).
     *
     * @param  array<string, mixed>  $cronJob  its `kubectl get -o json` object
     * @return bool|null true if it changed anything, false if no pause suspended it, null if the resume failed
     */
    protected function resumeCronJobFromPause(Kubectl $cluster, string $namespace, array $cronJob): ?bool
    {
        $name = (string) ($cronJob['metadata']['name'] ?? '');
        if ($name === '' || ! isset($cronJob['metadata']['annotations'][K8sAnnotations::PAUSED_CRONJOB_ANNOTATION])) {
            return false;
        }

        if ((bool) ($cronJob['spec']['suspend'] ?? false) && ! $cluster->suspendCronJob($namespace, $name, false)->ok) {
            return null;
        }

        $cluster->raw(['annotate', 'cronjob', $name, '-n', $namespace, K8sAnnotations::PAUSED_CRONJOB_ANNOTATION.'-']);

        return true;
    }

    /** @return array<string, mixed>|null one CronJob's object, or null when it isn't on the cluster */
    protected function fetchCronJob(Kubectl $cluster, string $namespace, string $name): ?array
    {
        $result = $cluster->raw(['get', "cronjob/{$name}", '-n', $namespace, '-o', 'json', '--ignore-not-found']);
        $decoded = json_decode(trim($result->output), true);

        return is_array($decoded) && isset($decoded['metadata']['name']) ? $decoded : null;
    }

    /** @return list<array<string, mixed>> every CronJob object in the namespace */
    protected function namespaceCronJobs(Kubectl $cluster, string $namespace): array
    {
        $result = $cluster->raw(['get', 'cronjobs', '-n', $namespace, '-o', 'json']);
        $decoded = json_decode($result->output, true);

        return array_values(array_filter(
            (array) ($decoded['items'] ?? []),
            static fn (mixed $item): bool => is_array($item) && isset($item['metadata']['name']),
        ));
    }

    /**
     * Delete the CronJob's unfinished Jobs. Call it after suspending: the Jobs are looked up by owner
     * then, because `status.active` can miss one that started moments before. Deleting only a Job's
     * pod doesn't help, since the Job makes another.
     *
     * @param  array<string, mixed>  $cronJob  its `kubectl get -o json` object
     * @return int|null how many were deleted, or null if a step failed
     */
    private function removeRunningJobs(Kubectl $cluster, string $namespace, array $cronJob): ?int
    {
        $result = $cluster->raw(['get', 'jobs', '-n', $namespace, '-o', 'json']);
        if (! $result->ok) {
            return null;
        }

        $names = array_column((array) ($cronJob['status']['active'] ?? []), 'name');
        foreach ((array) (json_decode($result->output, true)['items'] ?? []) as $job) {
            $owned = array_filter(
                (array) ($job['metadata']['ownerReferences'] ?? []),
                static fn (array $owner): bool => ($owner['kind'] ?? '') === 'CronJob' && ($owner['name'] ?? '') === $cronJob['metadata']['name'],
            );
            $finished = array_filter(
                (array) ($job['status']['conditions'] ?? []),
                static fn (array $condition): bool => in_array($condition['type'] ?? '', ['Complete', 'Failed'], true) && ($condition['status'] ?? '') === 'True',
            );
            if ($owned !== [] && $finished === []) {
                $names[] = $job['metadata']['name'] ?? '';
            }
        }

        $names = array_values(array_unique(array_filter($names)));
        foreach ($names as $name) {
            if (! $cluster->raw(['delete', 'job', $name, '-n', $namespace, '--ignore-not-found'])->ok) {
                return null;
            }
        }

        return count($names);
    }
}
