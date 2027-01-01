<?php

namespace App\Traits;

use App\Apps\AppSpecStore;
use App\Apps\InstalledApp;
use App\Data\ClusterToolComponentData;
use App\Data\ToolInstance;
use App\Enums\ClusterTool;
use App\Enums\ClusterToolComponentRole;
use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use Illuminate\Support\Sleep;

use function Laravel\Prompts\select;

/**
 * Finds an installed app's Deployments from the tool registry, and restarts them. Shared by
 * tool:pause/resume/restart and LaraKube Cloud's commands, so it reads no command arguments itself.
 *
 * Needs LaraKubeOutput, RunsKubectlSteps.
 */
trait FindsAppDeployments
{
    /**
     * Restart every part of an app: each of its Deployments (the web app, its queue workers, its
     * scheduler) gets new pods, one rollout each, which then must become ready. A paused part is
     * left paused. Data (volumes, Secrets) is untouched.
     *
     * @return array{success: bool, host: ?string, namespace: ?string, restarted: list<string>, paused: list<string>, failed: list<string>, error: ?string}
     */
    protected function restartToolParts(Kubectl $cluster, string $domain, string $guest = ''): array
    {
        $result = ['success' => false, 'host' => null, 'namespace' => null, 'restarted' => [], 'paused' => [], 'failed' => [], 'error' => null];

        $row = $this->pickPausableToolRow(ToolRegistry::on($cluster), $domain);
        if ($row === null) {
            $result['error'] = $domain !== '' ? "No app is registered at {$domain}." : 'No app was chosen.';

            return $result;
        }

        ['namespace' => $namespace, 'deployments' => $deployments] = $this->resolveToolTarget($cluster, $row, $guest, stopping: false);
        $host = (string) $row['host'];
        $result['host'] = $host;
        $result['namespace'] = $namespace;

        // A rented space gets room for the new copy that starts beside the old one, sized to what runs in it now.
        if (! app(GuestSpace::class)->refreshAllowance($cluster, $namespace)) {
            $this->laraKubeInfo('The space\'s room for restarting could not be brought up to date; restarting anyway.');
        }

        // One part at a time, each ready before the next begins, so only one extra copy runs at any moment.
        foreach ($deployments as $deployment) {
            $replicas = $this->liveReplicas($cluster, $namespace, $deployment);
            if ($replicas === null) {
                $this->laraKubeError("Could not find Deployment {$deployment} in {$namespace}.");
                $result['failed'][] = $deployment;

                continue;
            }

            if ($replicas === 0) {
                $this->laraKubeInfo("{$deployment} is paused, so it stays paused.");
                $result['paused'][] = $deployment;

                continue;
            }

            if (! $this->kubectlStep("Restarting {$deployment}...", fn () => $cluster->rolloutRestart($namespace, $deployment))) {
                $result['failed'][] = $deployment;

                continue;
            }

            $ready = $this->kubectlStep("Waiting for {$deployment}'s new pods to be ready...", fn () => $cluster->rolloutStatus($namespace, $deployment, 300))
                || $this->settledAfterAll($cluster, $namespace, $deployment);

            $ready
                ? $result['restarted'][] = $deployment
                : $result['failed'][] = $deployment;
        }

        if ($result['failed'] !== []) {
            $result['error'] = 'These parts did not restart cleanly: '.implode(', ', $result['failed']).'.';
        } elseif ($result['restarted'] === []) {
            $result['error'] = "{$host} is paused. Resume it instead.";
        }

        $result['success'] = $result['error'] === null;
        $result['success']
            ? $this->laraKubeInfo("✅ Restarted {$host}: ".implode(', ', $result['restarted']).'.')
            : $this->laraKubeError((string) $result['error']);

        return $result;
    }

    /**
     * The namespace, Deployments and CronJobs of the app a registry row names. Deployments come
     * in start-up order, or reversed when stopping.
     *
     * @param  array<string, mixed>  $row
     * @return array{namespace: string, deployments: list<string>, cronJobs: list<array{name: string, namespace: string}>}
     */
    private function resolveToolTarget(Kubectl $cluster, array $row, string $explicitGuest, bool $stopping): array
    {
        $cronJobs = [];
        $slug = (string) ($row['tool'] ?? '');
        $tool = ClusterTool::tryFrom($slug);
        $host = (string) $row['host'];
        $rowGuest = is_string($row['guest'] ?? null) ? trim((string) $row['guest']) : '';
        $guestToken = $explicitGuest !== '' ? $explicitGuest : ($rowGuest !== '' ? $rowGuest : null);

        if ($tool === null || (($row['source'] ?? null) === 'data' && is_string($row['spec_configmap'] ?? null) && $row['spec_configmap'] !== '')) {
            $instance = (string) ($row['instance'] ?? '');
            $namespace = is_string($row['namespace'] ?? null) && $row['namespace'] !== ''
                ? (string) $row['namespace']
                : ($guestToken !== null ? GuestSpace::namespace($guestToken) : "larakube-{$slug}");
            $specCm = is_string($row['spec_configmap'] ?? null) ? (string) $row['spec_configmap'] : '';
            $loaded = $specCm !== '' ? app(AppSpecStore::class)->load($cluster, $namespace, $specCm) : null;
            if ($loaded !== null) {
                $app = InstalledApp::fromDataApp($loaded['spec'], $row, $loaded['meta']);
                $deployments = $app->deploymentNames();
                $cronJobs = $this->appliedCronJobs($loaded['meta'], $namespace);
            } else {
                $deployments = [$instance !== '' ? "{$slug}-{$instance}" : $slug];
            }
            if ($stopping) {
                $deployments = array_reverse($deployments);
            }
        } else {
            $instance = (string) ($row['instance'] ?? ToolInstance::forHost($tool, $host)->instance);
            $names = ToolInstance::forInstance($tool, $instance);
            $namespace = is_string($row['namespace'] ?? null) && $row['namespace'] !== ''
                ? (string) $row['namespace']
                : ($guestToken !== null ? GuestSpace::namespace($guestToken) : $names->namespace());
            $deployments = array_map(
                static fn (ClusterToolComponentData $c): string => $c->deployment,
                $this->orderedComponents($names->components(), $stopping),
            );
        }

        return ['namespace' => $namespace, 'deployments' => array_values($deployments), 'cronJobs' => $cronJobs];
    }

    /**
     * A multi-component tool (e.g. Matrix: synapse+mas each with their own
     * bundled DB) has real dependencies between its roles. Pausing stops
     * dependents before what they depend on (INGRESS/WORKER, then PRIMARY,
     * then AUTH, then DATABASE last); resuming brings DATABASE/AUTH up
     * first so PRIMARY/INGRESS/WORKER don't crash-loop against a cold DB.
     * A single-component tool is unaffected — there's nothing to order.
     *
     * @param  list<ClusterToolComponentData>  $components
     * @return list<ClusterToolComponentData>
     */
    private function orderedComponents(array $components, bool $pausing): array
    {
        $resumeWeight = [
            ClusterToolComponentRole::DATABASE->value => 0,
            ClusterToolComponentRole::AUTH->value => 1,
            ClusterToolComponentRole::PRIMARY->value => 2,
            ClusterToolComponentRole::WORKER->value => 3,
            ClusterToolComponentRole::INGRESS->value => 3,
        ];

        $ordered = $components;
        usort($ordered, fn (ClusterToolComponentData $a, ClusterToolComponentData $b) => $resumeWeight[$a->role->value] <=> $resumeWeight[$b->role->value]);

        return $pausing ? array_reverse($ordered) : $ordered;
    }

    /**
     * The app's own CronJobs, from the resources its install applied. Only
     * these are touched, since a guest namespace can hold other apps' CronJobs.
     *
     * @param  array<string, mixed>  $meta
     * @return list<array{name: string, namespace: string}>
     */
    private function appliedCronJobs(array $meta, string $namespace): array
    {
        $out = [];
        foreach ((array) ($meta['appliedResources'] ?? []) as $ref) {
            if (! is_array($ref) || ($ref['kind'] ?? null) !== 'CronJob' || ! is_string($ref['name'] ?? null) || $ref['name'] === '') {
                continue;
            }

            $out[] = [
                'name' => $ref['name'],
                'namespace' => is_string($ref['namespace'] ?? null) && $ref['namespace'] !== '' ? $ref['namespace'] : $namespace,
            ];
        }

        return $out;
    }

    private function liveReplicas(Kubectl $cluster, string $namespace, string $deployment): ?int
    {
        $result = $cluster->raw(['get', "deployment/{$deployment}", '-n', $namespace, '-o', 'jsonpath={.spec.replicas}', '--ignore-not-found']);
        $output = trim($result->output);

        return $output === '' ? null : (int) $output;
    }

    /**
     * Whether a part did come up although the wait for it reported a failure. The wait reads the
     * Deployment's own account of its progress, which can still describe an earlier stuck rollout for
     * a moment after a new one starts; what is running is the evidence that counts.
     */
    private function settledAfterAll(Kubectl $cluster, string $namespace, string $deployment): bool
    {
        foreach ([0, 5, 5] as $pause) {
            Sleep::sleep($pause);

            $result = $cluster->raw(['get', "deployment/{$deployment}", '-n', $namespace, '-o', 'jsonpath={.metadata.generation} {.status.observedGeneration} {.spec.replicas} {.status.replicas} {.status.updatedReplicas} {.status.availableReplicas}', '--ignore-not-found']);
            $read = preg_split('/\s+/', trim($result->output)) ?: [];
            if (count($read) !== 6) {
                continue;
            }

            [$generation, $observed, $wanted, $running, $updated, $available] = array_map(intval(...), $read);
            if ($observed >= $generation && $wanted > 0 && $running === $wanted && $updated === $wanted && $available === $wanted) {
                $this->laraKubeInfo("{$deployment} is running its new copy.");

                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed>|null the registry row for --domain, or a picked one */
    private function pickPausableToolRow(ToolRegistry $registry, string $domain): ?array
    {
        $rows = array_values(array_filter($registry->rows(), fn (array $row) => ($row['host'] ?? '') !== ''));
        if ($rows === []) {
            $this->laraKubeError('No tools with a host are registered on this cluster.');

            return null;
        }

        if ($domain !== '') {
            $host = ToolInstance::normalizeHost($domain);
            foreach ($rows as $row) {
                if ($row['host'] === $host || in_array($host, $row['aliases'] ?? [], true)) {
                    return $row;
                }
            }

            $this->laraKubeError("No tool is registered at {$host}.");
            $this->line('  <fg=gray>Registered hosts:</> '.implode(', ', array_map(fn (array $row) => $row['host'], $rows)));

            return null;
        }

        if ($this->option('no-interaction')) {
            $this->laraKubeError('Pass --domain=<host> to say which tool.');

            return null;
        }

        $host = select(
            label: 'Which tool?',
            options: array_combine(
                array_map(fn (array $row) => $row['host'], $rows),
                array_map(fn (array $row) => "{$row['host']} ({$row['tool']})", $rows),
            ),
        );

        return array_values(array_filter($rows, fn (array $row) => $row['host'] === $host))[0];
    }
}
