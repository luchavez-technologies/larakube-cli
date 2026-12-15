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
     *
     * @param  array<string, mixed>  $cronJob  its `kubectl get -o json` object
     * @return bool|null true if it changed anything, false if it was already suspended, null if the suspend failed
     */
    protected function suspendCronJobForPause(Kubectl $cluster, string $namespace, array $cronJob): ?bool
    {
        $name = (string) ($cronJob['metadata']['name'] ?? '');
        if ($name === '' || (bool) ($cronJob['spec']['suspend'] ?? false)) {
            return false; // already suspended (by a pause or on purpose): leave it as it is
        }

        $cluster->raw(['annotate', 'cronjob', $name, '-n', $namespace, K8sAnnotations::PAUSED_CRONJOB_ANNOTATION.'=true', '--overwrite']);
        if (! $cluster->suspendCronJob($namespace, $name, true)->ok) {
            return null;
        }

        foreach ($cronJob['status']['active'] ?? [] as $job) {
            $jobName = (string) ($job['name'] ?? '');
            if ($jobName !== '') {
                $cluster->raw(['delete', 'job', $jobName, '-n', $namespace, '--ignore-not-found']);
            }
        }

        return true;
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
}
