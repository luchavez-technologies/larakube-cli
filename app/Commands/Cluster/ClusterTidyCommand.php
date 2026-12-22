<?php

namespace App\Commands\Cluster;

use App\Services\K8s\ClusterTidyInspector;
use App\Services\Kubectl;
use App\Traits\InteractsWithClusterContext;
use App\Traits\LaraKubeOutput;

use function Laravel\Prompts\table;

use LaravelZero\Framework\Commands\Command;
use Throwable;

/**
 * Read-only: what a cluster no longer uses. Namespaces nothing runs in, and finished pods nothing
 * will clean up. `cluster:tidy:apply` removes what this lists as removable.
 */
class ClusterTidyCommand extends Command
{
    use InteractsWithClusterContext, LaraKubeOutput;

    protected $signature = 'cluster:tidy
        {--context= : Kubeconfig context}
        {--json : Output JSON}';

    protected $description = 'List namespaces nothing runs in and finished pods left behind (read-only)';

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

        try {
            $report = $inspector->inspect(Kubectl::forContext($context));
        } catch (Throwable $e) {
            return $this->failOut($e->getMessage(), $json);
        }

        if ($json) {
            $this->line((string) json_encode(['success' => true, 'context' => $context, ...$report], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->renderHuman($report);

        return self::SUCCESS;
    }

    /**
     * @param  array{namespaces: list<array{name: string, state: string, removable: bool, contents: list<string>}>, pods: list<array{namespace: string, name: string, phase: string, reason: ?string, age_hours: int}>}  $report
     */
    private function renderHuman(array $report): void
    {
        if ($report['namespaces'] === [] && $report['pods'] === []) {
            $this->laraKubeInfo('Nothing left behind: every namespace is in use and no finished pods are waiting.');

            return;
        }

        if ($report['namespaces'] !== []) {
            $states = [
                'empty' => 'Empty: can be removed',
                'idle' => 'Idle: settings left, kept',
                'data' => 'Holds data: never removed',
            ];

            table(
                headers: ['Namespace', 'State', 'Still inside'],
                rows: array_map(fn (array $n): array => [
                    $n['name'],
                    $states[$n['state']] ?? $n['state'],
                    $n['contents'] === [] ? '-' : implode(', ', $n['contents']),
                ], $report['namespaces']),
            );
        }

        if ($report['pods'] !== []) {
            table(
                headers: ['Namespace', 'Finished pod', 'Phase', 'Age'],
                rows: array_map(fn (array $p): array => [
                    $p['namespace'],
                    $p['name'],
                    $p['reason'] !== null ? "{$p['phase']} ({$p['reason']})" : $p['phase'],
                    $p['age_hours'] >= 48 ? intdiv($p['age_hours'], 24).'d' : "{$p['age_hours']}h",
                ], $report['pods']),
            );
        }

        $this->line('  Remove what can be removed with `larakube cluster:tidy:apply`.');
    }

    private function failOut(string $message, bool $json): int
    {
        if ($json) {
            $this->line((string) json_encode(['success' => false, 'error' => $message]));
        } else {
            $this->laraKubeError($message);
        }

        return self::FAILURE;
    }
}
