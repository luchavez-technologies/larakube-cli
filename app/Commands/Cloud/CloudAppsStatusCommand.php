<?php

namespace App\Commands\Cloud;

use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use App\Traits\EmitsJsonOutput;
use App\Traits\FindsAppDeployments;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\InteractsWithVolumeSizing;
use App\Traits\LaraKubeOutput;
use App\Traits\PicksAppPart;
use App\Traits\RunsKubectlSteps;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Throwable;

/**
 * Tells LaraKube Cloud how the parts of an installed app are doing: for each part (web, worker,
 * scheduler) how many copies are wanted and ready, and for each copy whether it runs, how often it
 * restarted, how its last run ended, and its memory. It only reads; nothing on the server changes.
 */
class CloudAppsStatusCommand extends Command
{
    use EmitsJsonOutput, FindsAppDeployments, InstallsForLaraKubeCloud, InteractsWithVolumeSizing, LaraKubeOutput, PicksAppPart, RunsKubectlSteps;

    /** Waiting reasons that mean the copy keeps failing, as opposed to still coming up. */
    private const array FAILING = ['CrashLoopBackOff', 'Error', 'RunContainerError', 'CreateContainerConfigError', 'CreateContainerError'];

    private const array NO_IMAGE = ['ImagePullBackOff', 'ErrImagePull', 'InvalidImageName'];

    protected $signature = 'cloud:apps:status
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--domain= : The app\'s host}
        {--guest= : Guest team token when the app is in an isolated guest namespace}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Report how the parts of an installed app are doing, for LaraKube Cloud';

    public function handle(): int
    {
        if ((bool) $this->option('json')) {
            $this->enableJsonMode();
        }
        $result = ['success' => false, 'host' => null, 'parts' => [], 'error' => null];

        try {
            $domain = $this->validatedCloudDomain((string) $this->option('domain'));
            $guestRaw = trim((string) ($this->option('guest') ?: ''));
            $guest = $guestRaw !== '' ? GuestSpace::validateToken($guestRaw) : '';

            $cluster = Kubectl::forContext($this->useKubeconfig((string) $this->option('kubeconfig')));
            $row = $this->pickPausableToolRow(ToolRegistry::on($cluster), $domain);
            if ($row === null) {
                throw new RuntimeException("No app is registered at {$domain}.");
            }

            ['namespace' => $namespace, 'deployments' => $deployments] = $this->resolveToolTarget($cluster, $row, $guest, stopping: false);
            // A renter's request may only ever learn about the renter's own space.
            if ($guest !== '' && $namespace !== GuestSpace::namespace($guest)) {
                throw new RuntimeException("The app at {$domain} is not in this rented space.");
            }

            $result['host'] = $domain;
            foreach (self::PARTS as $part) {
                $deployment = self::deploymentFor($deployments, $part);
                if ($deployment !== null) {
                    $result['parts'][] = ['name' => $part, ...$this->partStatus($cluster, $namespace, $deployment)];
                }
            }
            if ($result['parts'] === []) {
                throw new RuntimeException('The app\'s parts could not be found.');
            }
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        if ($result['error'] !== null) {
            $this->laraKubeError($result['error']);
        }
        if ((bool) $this->option('json')) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }

    /**
     * @return array{wanted: int, ready: int, memory_limit_mb: ?int, copies: list<array<string, mixed>>}
     */
    private function partStatus(Kubectl $cluster, string $namespace, string $deployment): array
    {
        $spec = $cluster->raw(['get', "deployment/{$deployment}", '-n', $namespace, '-o', 'json'])->json() ?? [];
        $main = (array) ($spec['spec']['template']['spec']['containers'][0] ?? []);
        $container = (string) ($main['name'] ?? '');
        $limit = $this->quantityToBytes((string) ($main['resources']['limits']['memory'] ?? ''));

        $labels = [];
        foreach ((array) ($spec['spec']['selector']['matchLabels'] ?? []) as $key => $value) {
            $labels[] = "{$key}={$value}";
        }
        $selector = implode(',', $labels);

        $pods = $selector !== '' ? (array) (($cluster->raw(['get', 'pods', '-n', $namespace, '-l', $selector, '-o', 'json'])->json() ?? [])['items'] ?? []) : [];
        $used = $selector !== '' ? $this->memoryInUse($cluster, $namespace, $selector) : [];

        // A copy the space refused never becomes a pod, so the part itself has to say so.
        $refused = collect((array) ($spec['status']['conditions'] ?? []))->first(fn (mixed $condition): bool => is_array($condition) && ($condition['type'] ?? '') === 'ReplicaFailure' && ($condition['status'] ?? '') === 'True');

        $copies = [];
        if (is_array($refused)) {
            $copies[] = ['state' => 'no_room', 'reason' => (string) ($refused['reason'] ?? 'FailedCreate'), 'step' => null, 'restarts' => 0, 'started_at' => null, 'last_end' => null, 'memory_used_mb' => null];
        }
        foreach ($pods as $pod) {
            if (is_array($pod) && ($pod['metadata']['deletionTimestamp'] ?? null) === null) {
                $copies[] = [...$this->copyStatus($pod, $container), 'memory_used_mb' => $used[(string) ($pod['metadata']['name'] ?? '')] ?? null];
            }
        }

        return [
            'wanted' => (int) ($spec['spec']['replicas'] ?? 0),
            'ready' => (int) ($spec['status']['readyReplicas'] ?? 0),
            'memory_limit_mb' => $limit > 0 ? intdiv($limit, 1024 ** 2) : null,
            'copies' => $copies,
        ];
    }

    /**
     * One copy of a part. `state` is running, starting, failing, no_image or no_room; `step` names
     * the set-up step (such as database migrations) when that is what failed.
     *
     * @param  array<string, mixed>  $pod
     * @return array{state: string, reason: ?string, step: ?string, restarts: int, started_at: ?string, last_end: ?array{reason: string, exit_code: ?int, at: ?string}}
     */
    private function copyStatus(array $pod, string $container): array
    {
        $statuses = array_values(array_filter((array) ($pod['status']['containerStatuses'] ?? []), is_array(...)));
        $main = collect($statuses)->firstWhere('name', $container) ?? ($statuses[0] ?? []);
        $state = 'starting';
        $reason = null;
        $step = null;

        foreach ((array) ($pod['status']['initContainerStatuses'] ?? []) as $init) {
            $waiting = is_array($init) ? ($init['state']['waiting']['reason'] ?? null) : null;
            $ended = is_array($init) ? ($init['state']['terminated'] ?? null) : null;
            if (in_array($waiting, self::FAILING, true) || (is_array($ended) && (int) ($ended['exitCode'] ?? 0) !== 0)) {
                [$state, $reason, $step, $main] = ['failing', (string) ($waiting ?? $ended['reason'] ?? 'Error'), (string) ($init['name'] ?? ''), $init];
                break;
            }
            if (in_array($waiting, self::NO_IMAGE, true)) {
                [$state, $reason] = ['no_image', (string) $waiting];
                break;
            }
        }

        if ($step === null && $state === 'starting') {
            $waiting = $main['state']['waiting']['reason'] ?? null;
            $unschedulable = collect((array) ($pod['status']['conditions'] ?? []))->first(fn (mixed $condition): bool => is_array($condition) && ($condition['type'] ?? '') === 'PodScheduled' && ($condition['status'] ?? '') === 'False');
            [$state, $reason] = match (true) {
                is_array($unschedulable) => ['no_room', (string) ($unschedulable['reason'] ?? 'Unschedulable')],
                in_array($waiting, self::FAILING, true) => ['failing', (string) $waiting],
                in_array($waiting, self::NO_IMAGE, true) => ['no_image', (string) $waiting],
                isset($main['state']['running']) && ($main['ready'] ?? false) === true => ['running', null],
                isset($main['state']['terminated']) => ['failing', (string) ($main['state']['terminated']['reason'] ?? 'Error')],
                default => ['starting', is_string($waiting) ? $waiting : null],
            };
        }

        $last = $main['lastState']['terminated'] ?? ($main['state']['terminated'] ?? null);

        return [
            'state' => $state,
            'reason' => $reason,
            'step' => $step,
            'restarts' => (int) ($main['restartCount'] ?? 0),
            'started_at' => is_string($main['state']['running']['startedAt'] ?? null) ? $main['state']['running']['startedAt'] : null,
            'last_end' => is_array($last) ? [
                'reason' => (string) ($last['reason'] ?? 'Error'),
                'exit_code' => isset($last['exitCode']) ? (int) $last['exitCode'] : null,
                'at' => is_string($last['finishedAt'] ?? null) ? $last['finishedAt'] : null,
            ] : null,
        ];
    }

    /**
     * Memory each copy uses now, in MB by pod name. Empty when the server has no metrics to read or
     * this access may not read them: the figure is then left out, never guessed.
     *
     * @return array<string, int>
     */
    private function memoryInUse(Kubectl $cluster, string $namespace, string $selector): array
    {
        $top = $cluster->raw(['top', 'pods', '-n', $namespace, '-l', $selector, '--no-headers'], timeoutSeconds: 20);
        if (! $top->ok) {
            return [];
        }

        $used = [];
        foreach (preg_split('/\R/', trim($top->output)) ?: [] as $line) {
            $columns = preg_split('/\s+/', trim($line)) ?: [];
            $bytes = $this->quantityToBytes((string) ($columns[2] ?? ''));
            if (count($columns) >= 3 && $bytes > 0) {
                $used[$columns[0]] = (int) round($bytes / 1024 ** 2);
            }
        }

        return $used;
    }
}
