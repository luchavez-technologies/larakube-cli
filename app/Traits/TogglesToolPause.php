<?php

namespace App\Traits;

use App\Services\Kubectl;
use App\Services\ToolRegistry;
use App\Support\K8sAnnotations;

/**
 * tool:pause / tool:resume: scale an installed Cluster Tool's own Deployments
 * to zero to free cluster RAM, and back up to their exact prior replica count
 * later. PVCs, Secrets, the namespace and the tool registry are never
 * touched — only replica counts change.
 *
 * The prior replica count is remembered as a `larakube.app/paused-replicas`
 * annotation on each Deployment, not in any Desktop-side store, so `tool:pause`
 * and `tool:resume` both work from the CLI alone and survive a Desktop reinstall.
 *
 * A catalog app's CronJobs have no replica count, so a pause suspends them
 * (see SuspendsCronJobs) before scaling, and a resume turns them back on after,
 * or a scheduled job keeps running while the app is paused.
 *
 * Needs LaraKubeOutput, RunsKubectlSteps.
 */
trait TogglesToolPause
{
    use FindsAppDeployments, SuspendsCronJobs;

    protected function pauseTool(): int
    {
        return $this->toggleToolPause(pausing: true);
    }

    protected function resumeTool(): int
    {
        return $this->toggleToolPause(pausing: false);
    }

    protected function restartTool(): int
    {
        $this->renderHeader();

        $env = (string) $this->argument('environment');
        $cluster = Kubectl::forContext($this->resolveToolContext($env, (string) ($this->option('context') ?: '') ?: null));
        $guest = $this->hasOption('guest') ? trim((string) ($this->option('guest') ?: '')) : '';

        return $this->restartToolParts($cluster, (string) ($this->option('domain') ?: ''), $guest)['success'] ? 0 : 1;
    }

    private function toggleToolPause(bool $pausing): int
    {
        $this->renderHeader();

        $env = (string) $this->argument('environment');
        $cluster = Kubectl::forContext($this->resolveToolContext($env, (string) ($this->option('context') ?: '') ?: null));
        $registry = ToolRegistry::on($cluster);

        $row = $this->pickPausableToolRow($registry, (string) ($this->option('domain') ?: ''));
        if ($row === null) {
            return 1;
        }

        $explicitGuest = $this->hasOption('guest') ? trim((string) ($this->option('guest') ?: '')) : '';
        ['namespace' => $namespace, 'deployments' => $deployments, 'cronJobs' => $cronJobs] = $this->resolveToolTarget($cluster, $row, $explicitGuest, stopping: $pausing);
        $host = (string) $row['host'];

        $anyChanged = false;
        if ($pausing) {
            $changed = $this->toggleAppCronJobs($cluster, $cronJobs, pausing: true);
            if ($changed === null) {
                return 1;
            }
            $anyChanged = $changed;
        }

        foreach ($deployments as $deployment) {
            $changed = $pausing
                ? $this->pauseDeployment($cluster, $namespace, $deployment)
                : $this->resumeDeployment($cluster, $namespace, $deployment);

            if ($changed === null) {
                return 1;
            }

            $anyChanged = $anyChanged || $changed;
        }

        if (! $pausing) {
            $changed = $this->toggleAppCronJobs($cluster, $cronJobs, pausing: false);
            if ($changed === null) {
                return 1;
            }
            $anyChanged = $anyChanged || $changed;
        }

        if (! $anyChanged) {
            $this->laraKubeInfo($pausing
                ? "{$host} is already paused."
                : "{$host} is already running.");

            return 0;
        }

        $this->laraKubeInfo($pausing
            ? "✅ {$host} is paused. Its data (PVCs, Secrets) is untouched — run `larakube tool:resume {$env} --domain={$host}` to bring it back."
            : "✅ {$host} is running again.");

        return 0;
    }

    /** Scales one Deployment to 0, first recording its live replica count. True if it changed anything, false if already paused, null on error. */
    private function pauseDeployment(Kubectl $cluster, string $namespace, string $deployment): ?bool
    {
        $replicas = $this->liveReplicas($cluster, $namespace, $deployment);
        if ($replicas === null) {
            $this->laraKubeError("Could not find Deployment {$deployment} in {$namespace}.");

            return null;
        }

        if ($replicas === 0) {
            return false;
        }

        if (! $this->kubectlStep(
            "Pausing {$deployment}...",
            fn () => $cluster->raw(['annotate', 'deployment', $deployment, '-n', $namespace, K8sAnnotations::PAUSED_REPLICAS_ANNOTATION."={$replicas}", '--overwrite']),
        )) {
            return null;
        }

        if (! $this->kubectlStep("Scaling {$deployment} to 0...", fn () => $cluster->scale($namespace, $deployment, 0))) {
            return null;
        }

        return true;
    }

    /** Scales one Deployment back to its remembered replica count. True if it changed anything, false if already running, null on error. */
    private function resumeDeployment(Kubectl $cluster, string $namespace, string $deployment): ?bool
    {
        $replicas = $this->liveReplicas($cluster, $namespace, $deployment);
        if ($replicas === null) {
            $this->laraKubeError("Could not find Deployment {$deployment} in {$namespace}.");

            return null;
        }

        if ($replicas > 0) {
            return false;
        }

        $restore = $this->pausedReplicas($cluster, $namespace, $deployment) ?? 1;

        if (! $this->kubectlStep("Resuming {$deployment}...", fn () => $cluster->scale($namespace, $deployment, $restore))) {
            return null;
        }

        $this->kubectlStep(
            "Clearing pause marker on {$deployment}...",
            fn () => $cluster->raw(['annotate', 'deployment', $deployment, '-n', $namespace, K8sAnnotations::PAUSED_REPLICAS_ANNOTATION.'-']),
        );

        return true;
    }

    /**
     * Suspend (pausing) or turn back on (resuming) the given CronJobs. True if
     * any changed, false if none needed to, null on error. One that is no
     * longer on the cluster is skipped.
     *
     * @param  list<array{name: string, namespace: string}>  $cronJobs
     */
    private function toggleAppCronJobs(Kubectl $cluster, array $cronJobs, bool $pausing): ?bool
    {
        $anyChanged = false;
        foreach ($cronJobs as $ref) {
            $cronJob = $this->fetchCronJob($cluster, $ref['namespace'], $ref['name']);
            if ($cronJob === null) {
                continue;
            }

            $changed = $pausing
                ? $this->suspendCronJobForPause($cluster, $ref['namespace'], $cronJob)
                : $this->resumeCronJobFromPause($cluster, $ref['namespace'], $cronJob);

            if ($changed === null) {
                $this->laraKubeError($pausing
                    ? "Could not suspend CronJob {$ref['name']} in {$ref['namespace']}."
                    : "Could not resume CronJob {$ref['name']} in {$ref['namespace']}.");

                return null;
            }

            if ($changed) {
                $this->line($pausing
                    ? "  <fg=gray>Suspended CronJob {$ref['name']}</>"
                    : "  <fg=gray>Resumed CronJob {$ref['name']}</>");
            }

            $anyChanged = $anyChanged || $changed;
        }

        return $anyChanged;
    }

    private function pausedReplicas(Kubectl $cluster, string $namespace, string $deployment): ?int
    {
        $result = $cluster->raw(['get', "deployment/{$deployment}", '-n', $namespace, '-o', 'jsonpath={.metadata.annotations.'.str_replace('.', '\\.', K8sAnnotations::PAUSED_REPLICAS_ANNOTATION).'}', '--ignore-not-found']);
        $output = trim($result->output);

        return $output === '' ? null : (int) $output;
    }
}
