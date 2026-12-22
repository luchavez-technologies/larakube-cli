<?php

namespace App\Commands\Cluster;

use App\Data\ResourceRef;
use App\Services\K8s\ClusterTidyInspector;
use App\Services\Kubectl;
use App\Traits\EmitsJsonOutput;
use App\Traits\InteractsWithClusterContext;
use App\Traits\LaraKubeOutput;
use App\Traits\RequiresFlagsWhenNonInteractive;

use function Laravel\Prompts\confirm;

use LaravelZero\Framework\Commands\Command;
use Throwable;

/**
 * Removes what `cluster:tidy` lists as removable: empty namespaces and finished pods nothing will
 * clean up. Each namespace is checked again over every kind first, and one that holds anything
 * more than access grants is kept. Namespaces with settings or data are never removed here.
 */
class ClusterTidyApplyCommand extends Command
{
    use EmitsJsonOutput, InteractsWithClusterContext, LaraKubeOutput, RequiresFlagsWhenNonInteractive;

    protected $signature = 'cluster:tidy:apply
        {--context= : Kubeconfig context}
        {--force : Remove without asking}
        {--json : Output JSON}';

    protected $description = 'Remove empty namespaces and finished pods that cluster:tidy lists';

    public function handle(ClusterTidyInspector $inspector): int
    {
        $json = (bool) $this->option('json');

        $context = trim((string) ($this->option('context') ?? ''));
        if ($context === '') {
            $context = $this->kubectlCurrentContext();
        }
        if ($context === '') {
            return $this->failOut('No cluster context found.', $json);
        }

        $kubectl = Kubectl::forContext($context);

        try {
            $report = $inspector->inspect($kubectl);
        } catch (Throwable $e) {
            return $this->failOut($e->getMessage(), $json);
        }

        $removed = [];
        $kept = [];

        foreach ($report['namespaces'] as $namespace) {
            $name = $namespace['name'];

            if (! $namespace['removable']) {
                $kept[] = ['namespace' => $name, 'reason' => $namespace['state'] === 'data' ? 'holds data' : 'has settings left'];

                continue;
            }

            $blockers = $inspector->blockersBeforeRemoval($kubectl, $name);
            if ($blockers !== []) {
                $kept[] = ['namespace' => $name, 'reason' => 'holds '.implode(', ', $blockers)];

                continue;
            }

            $grants = $namespace['contents'] === [] ? '' : ' (with '.implode(', ', $namespace['contents']).')';
            if (! $this->flagOrConfirm('force', fn (): bool => confirm(label: "Remove the empty namespace {$name}{$grants}?", default: false))) {
                $kept[] = ['namespace' => $name, 'reason' => 'not confirmed'];

                continue;
            }

            $result = $kubectl->raw(['delete', 'namespace', $name, '--wait=false', '--ignore-not-found']);
            if (! $result->ok) {
                $kept[] = ['namespace' => $name, 'reason' => 'delete failed: '.trim($result->output)];

                continue;
            }

            $removed[] = $name;
        }

        $removedPods = [];
        $pods = $report['pods'];
        if ($pods !== [] && $this->flagOrConfirm('force', fn (): bool => confirm(label: 'Remove '.count($pods).' finished pods?', default: true))) {
            $result = $kubectl->delete(...array_map(fn (array $pod): ResourceRef => new ResourceRef('pod', $pod['name'], $pod['namespace']), $pods));
            if (! $result->ok) {
                return $this->failOut('Could not remove the finished pods: '.trim($result->output), $json);
            }

            $removedPods = array_map(fn (array $pod): string => "{$pod['namespace']}/{$pod['name']}", $pods);
        }

        if ($json) {
            $this->jsonOutput(['success' => true, 'context' => $context, 'removed_namespaces' => $removed, 'kept_namespaces' => $kept, 'removed_pods' => $removedPods]);

            return self::SUCCESS;
        }

        if ($removed === [] && $removedPods === []) {
            $this->laraKubeInfo($report['namespaces'] === [] && $pods === []
                ? 'Nothing to remove.'
                : 'Nothing removed. Run it in a terminal to confirm each, or pass --force.');
        }

        foreach ($removed as $name) {
            $this->laraKubeInfo("Removed namespace {$name}.");
        }
        if ($removedPods !== []) {
            $this->laraKubeInfo('Removed '.count($removedPods).' finished pods.');
        }
        foreach ($kept as $entry) {
            $this->laraKubeWarn("Kept {$entry['namespace']}: {$entry['reason']}.");
        }

        return self::SUCCESS;
    }

    private function failOut(string $message, bool $json): int
    {
        if ($json) {
            $this->jsonOutput(['success' => false, 'error' => $message]);
        } else {
            $this->laraKubeError($message);
        }

        return self::FAILURE;
    }
}
