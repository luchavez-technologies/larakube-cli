<?php

use App\Data\ToolInstance;
use App\Enums\ClusterTool;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\FakeToolRegistry;

/** A fake cluster whose Deployments run $replicas pods; $calls collects the rollout commands. */
function toolRestartCluster(?array &$calls, int $replicas, bool $rolloutOk = true, string $settled = ''): void
{
    $calls = [];
    Sleep::fake();
    Process::fake(function ($process) use (&$calls, $replicas, $rolloutOk, $settled) {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return match (true) {
            str_contains($cmd, 'jsonpath={.current-context}') => Process::result(output: 'larakube-cloud-installer'),
            str_contains($cmd, '--flatten') => Process::result(output: "apiVersion: v1\nkind: Config\n"),
            str_contains($cmd, '{.status.observedGeneration}') => Process::result(output: $settled),
            str_contains($cmd, '{.spec.replicas}') => Process::result(output: " {$replicas} "),
            str_contains($cmd, 'rollout restart') => (function () use (&$calls, $cmd) {
                $calls[] = $cmd;

                return Process::result(output: 'restarted');
            })(),
            str_contains($cmd, 'rollout status') => (function () use (&$calls, $cmd, $rolloutOk) {
                $calls[] = $cmd;

                return $rolloutOk
                    ? Process::result(output: 'successfully rolled out')
                    : Process::result(errorOutput: 'timed out waiting for the condition', exitCode: 1);
            })(),
            default => Process::result(output: ''),
        };
    });

    FakeToolRegistry::install([[
        'tool' => 'stalwart', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com', 'namespace' => 'larakube-shared',
    ]]);
}

/** @return array<string, mixed> */
function cloudRestartResult(string $output): array
{
    $lines = preg_split('/\R/', trim($output)) ?: [];

    return (array) json_decode((string) end($lines), true);
}

test('tool:restart rolls each part and waits for its new pods', function (): void {
    toolRestartCluster($calls, replicas: 1);

    $this->artisan('tool:restart production --domain=jobs.example.com --context=ctx')->assertExitCode(0);

    expect($calls)->toHaveCount(2)
        ->and($calls[0])->toContain('rollout restart deployment/stalwart-jobs-example-com -n larakube-shared')
        ->and($calls[1])->toContain('rollout status deployment/stalwart-jobs-example-com -n larakube-shared');
});

test('tool:restart leaves a paused app paused and fails', function (): void {
    toolRestartCluster($calls, replicas: 0);

    $this->artisan('tool:restart production --domain=jobs.example.com --context=ctx')->assertExitCode(1);

    expect($calls)->toBe([]);
});

test('cloud:apps:restart reports which parts restarted, and which failed', function (bool $rolloutOk): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $kubeconfig = $directory->path('installer.kubeconfig');
    file_put_contents($kubeconfig, "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");
    toolRestartCluster($calls, replicas: 2, rolloutOk: $rolloutOk);

    $output = new BufferedOutput;
    $exit = Artisan::call('cloud:apps:restart', ['--domain' => 'jobs.example.com', '--kubeconfig' => $kubeconfig, '--json' => true], $output);
    $result = cloudRestartResult($output->fetch());

    expect($exit)->toBe($rolloutOk ? 0 : 1)
        ->and($result['success'])->toBe($rolloutOk)
        ->and($result['host'])->toBe('jobs.example.com')
        ->and($result['restarted'])->toBe($rolloutOk ? ['stalwart-jobs-example-com'] : [])
        ->and($result['failed'])->toBe($rolloutOk ? [] : ['stalwart-jobs-example-com'])
        ->and($result['paused'])->toBe([]);
})->with(['rolls out' => true, 'times out' => false]);

test('cloud:apps:restart refuses a bad domain without running kubectl', function (): void {
    Process::fake();

    expect(Artisan::call('cloud:apps:restart', ['--domain' => 'not a host', '--json' => true]))->toBe(1)
        ->and(cloudRestartResult(Artisan::output())['success'])->toBeFalse();
    Process::assertNothingRan();
});

test('cloud:apps:restart restarts one part at a time, each ready before the next begins', function (): void {
    $tool = collect(ClusterTool::cases())->first(fn (ClusterTool $tool): bool => count(ToolInstance::forInstance($tool, 'jobs-example-com')->components()) > 1);
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $kubeconfig = $directory->path('installer.kubeconfig');
    file_put_contents($kubeconfig, "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");
    toolRestartCluster($calls, replicas: 1);
    FakeToolRegistry::install([['tool' => $tool->value, 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com', 'namespace' => 'larakube-shared']]);

    $output = new BufferedOutput;
    $exit = Artisan::call('cloud:apps:restart', ['--domain' => 'jobs.example.com', '--kubeconfig' => $kubeconfig, '--json' => true], $output);
    $result = cloudRestartResult($output->fetch());

    expect($exit)->toBe(0)
        ->and(count($result['restarted']))->toBeGreaterThan(1)
        ->and($calls)->toHaveCount(2 * count($result['restarted']));
    foreach ($result['restarted'] as $index => $deployment) {
        expect($calls[2 * $index])->toContain("rollout restart deployment/{$deployment} ")
            ->and($calls[2 * $index + 1])->toContain("rollout status deployment/{$deployment} ");
    }
});

test('a part that came up counts as restarted even when the wait for it reported a failure', function (string $state, bool $restarted): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $kubeconfig = $directory->path('installer.kubeconfig');
    file_put_contents($kubeconfig, "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");
    toolRestartCluster($calls, replicas: 1, rolloutOk: false, settled: $state);

    $output = new BufferedOutput;
    $exit = Artisan::call('cloud:apps:restart', ['--domain' => 'jobs.example.com', '--kubeconfig' => $kubeconfig, '--json' => true], $output);
    $result = cloudRestartResult($output->fetch());

    expect($exit)->toBe($restarted ? 0 : 1)
        ->and($result['restarted'])->toBe($restarted ? ['stalwart-jobs-example-com'] : [])
        ->and($result['failed'])->toBe($restarted ? [] : ['stalwart-jobs-example-com']);
})->with([
    'its new copy is the only one and is ready' => ['4 4 1 1 1 1', true],
    'the old copy is still beside it' => ['4 4 1 2 1 1', false],
    'the new copy is not ready' => ['4 4 1 1 1 0', false],
    'the change was not picked up yet' => ['4 3 1 1 1 1', false],
]);
