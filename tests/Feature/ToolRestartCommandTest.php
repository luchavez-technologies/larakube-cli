<?php

use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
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

test('tool:restart fails when a part does not come back', function (): void {
    toolRestartCluster($calls, replicas: 2, rolloutOk: false);

    $this->artisan('tool:restart production --domain=jobs.example.com --context=ctx')->assertExitCode(1);

    expect($calls)->toHaveCount(2);
});

test('a part that came up counts as restarted even when the wait for it reported a failure', function (string $state, bool $restarted): void {
    toolRestartCluster($calls, replicas: 1, rolloutOk: false, settled: $state);

    $this->artisan('tool:restart production --domain=jobs.example.com --context=ctx')->assertExitCode($restarted ? 0 : 1);
})->with([
    'its new copy is the only one and is ready' => ['4 4 1 1 1 1', true],
    'the old copy is still beside it' => ['4 4 1 2 1 1', false],
    'the new copy is not ready' => ['4 4 1 1 1 0', false],
    'the change was not picked up yet' => ['4 3 1 1 1 1', false],
]);
