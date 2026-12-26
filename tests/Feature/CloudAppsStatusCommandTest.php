<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeToolRegistry;

/**
 * A kubeconfig and a cluster with one app whose web part has the pods given.
 *
 * @param  list<array<string, mixed>>  $pods
 * @return array<string, mixed>
 */
function cloudAppsStatus(array $pods, ?string $top = null, int $replicas = 1, array $options = [], array $conditions = []): array
{
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    file_put_contents($kubeconfig = $directory->path('installer.kubeconfig'), "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");
    FakeToolRegistry::install([['tool' => 'james-blog', 'instance' => 'blog-example-com', 'host' => 'blog.example.com', 'namespace' => 'larakube-guest-abc']]);

    $deployment = [
        'spec' => [
            'replicas' => $replicas,
            'selector' => ['matchLabels' => ['app' => 'james-blog-blog-example-com']],
            'template' => ['spec' => ['containers' => [['name' => 'web', 'resources' => ['limits' => ['memory' => '352Mi']]]]]],
        ],
        'status' => ['conditions' => $conditions, 'readyReplicas' => collect($pods)->filter(fn (array $pod): bool => ($pod['status']['containerStatuses'][0]['ready'] ?? false) === true)->count()],
    ];

    Process::preventStrayProcesses();
    Process::fake(function ($process) use ($deployment, $pods, $top) {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return match (true) {
            str_contains($cmd, 'jsonpath={.current-context}') => Process::result(output: 'larakube-cloud-installer'),
            str_contains($cmd, '--flatten') => Process::result(output: "apiVersion: v1\nkind: Config\n"),
            str_contains($cmd, ' top pods ') => $top === null ? Process::result(errorOutput: 'error: Metrics API not available', exitCode: 1) : Process::result(output: $top),
            str_contains($cmd, 'get pods -n larakube-guest-abc -l app=james-blog-blog-example-com') => Process::result(output: (string) json_encode(['items' => $pods])),
            str_contains($cmd, 'get deployment/james-blog-blog-example-com -n larakube-guest-abc -o json') => Process::result(output: (string) json_encode($deployment)),
            default => Process::result(output: ''),
        };
    });

    $exit = Artisan::call('cloud:apps:status', ['--kubeconfig' => $kubeconfig, '--domain' => 'blog.example.com', '--json' => true, ...$options]);
    $lines = preg_split('/\R/', trim(Artisan::output())) ?: [];

    return ['exit' => $exit, ...(array) json_decode((string) end($lines), true)];
}

/** @return array<string, mixed> */
function cloudAppsStatusPod(array $containerStatus, array $extra = []): array
{
    return ['metadata' => ['name' => 'web-abc'], 'status' => ['phase' => 'Running', 'containerStatuses' => [['name' => 'web', 'restartCount' => 0, ...$containerStatus]], ...$extra]];
}

test('cloud:apps:status reports a running part with its memory and limit', function (): void {
    $result = cloudAppsStatus([cloudAppsStatusPod(['ready' => true, 'state' => ['running' => ['startedAt' => '2026-01-01T00:00:00Z']]])], "web-abc   3m   121Mi\n");

    expect($result)->toMatchArray(['exit' => 0, 'success' => true, 'host' => 'blog.example.com', 'error' => null])
        ->and($result['parts'])->toHaveCount(1)
        ->and($result['parts'][0])->toMatchArray(['name' => 'web', 'wanted' => 1, 'ready' => 1, 'memory_limit_mb' => 352])
        ->and($result['parts'][0]['copies'][0])->toBe(['state' => 'running', 'reason' => null, 'step' => null, 'restarts' => 0, 'started_at' => '2026-01-01T00:00:00Z', 'last_end' => null, 'memory_used_mb' => 121]);
});

test('cloud:apps:status says how a restarting part last ended, and leaves memory out when it can\'t be read', function (): void {
    $result = cloudAppsStatus([cloudAppsStatusPod([
        'ready' => false,
        'restartCount' => 7,
        'state' => ['waiting' => ['reason' => 'CrashLoopBackOff']],
        'lastState' => ['terminated' => ['reason' => 'OOMKilled', 'exitCode' => 137, 'finishedAt' => '2026-01-01T00:05:00Z']],
    ])]);

    expect($result['success'])->toBeTrue()
        ->and($result['parts'][0]['ready'])->toBe(0)
        ->and($result['parts'][0]['copies'][0])->toMatchArray([
            'state' => 'failing', 'reason' => 'CrashLoopBackOff', 'restarts' => 7, 'memory_used_mb' => null,
            'last_end' => ['reason' => 'OOMKilled', 'exit_code' => 137, 'at' => '2026-01-01T00:05:00Z'],
        ]);
});

test('cloud:apps:status names the set-up step that failed', function (): void {
    $result = cloudAppsStatus([cloudAppsStatusPod(['ready' => false, 'state' => ['waiting' => ['reason' => 'PodInitializing']]], [
        'initContainerStatuses' => [['name' => 'migrate', 'restartCount' => 4, 'state' => ['waiting' => ['reason' => 'CrashLoopBackOff']], 'lastState' => ['terminated' => ['reason' => 'Error', 'exitCode' => 1, 'finishedAt' => '2026-01-01T00:02:00Z']]]],
    ])]);

    expect($result['parts'][0]['copies'][0])->toMatchArray(['state' => 'failing', 'step' => 'migrate', 'restarts' => 4])
        ->and($result['parts'][0]['copies'][0]['last_end']['exit_code'])->toBe(1);
});

test('cloud:apps:status tells a copy with no room or no image from one still starting', function (array $status, array $extra, string $state): void {
    $result = cloudAppsStatus([cloudAppsStatusPod($status, $extra)]);

    expect($result['parts'][0]['copies'][0]['state'])->toBe($state);
})->with([
    'no room' => [[], ['conditions' => [['type' => 'PodScheduled', 'status' => 'False', 'reason' => 'Unschedulable']]], 'no_room'],
    'no image' => [['state' => ['waiting' => ['reason' => 'ImagePullBackOff']]], [], 'no_image'],
    'starting' => [['state' => ['waiting' => ['reason' => 'ContainerCreating']]], [], 'starting'],
    'not ready yet' => [['ready' => false, 'state' => ['running' => ['startedAt' => '2026-01-01T00:00:00Z']]], [], 'starting'],
]);

test('cloud:apps:status reports a paused part with no copies', function (): void {
    $result = cloudAppsStatus([], replicas: 0);

    expect($result['success'])->toBeTrue()
        ->and($result['parts'][0])->toMatchArray(['wanted' => 0, 'ready' => 0, 'copies' => []]);
});

test('cloud:apps:status refuses an app outside the renter\'s own space', function (): void {
    $result = cloudAppsStatus([], options: ['--guest' => 'zzz']);

    expect($result['success'])->toBeFalse()
        ->and($result['parts'])->toBe([]);
});

test('cloud:apps:status says there is no room when the space refused a new copy', function (): void {
    $result = cloudAppsStatus([], conditions: [['type' => 'ReplicaFailure', 'status' => 'True', 'reason' => 'FailedCreate', 'message' => 'exceeded quota: guest-quota']]);

    expect($result['success'])->toBeTrue()
        ->and($result['parts'][0]['copies'])->toHaveCount(1)
        ->and($result['parts'][0]['copies'][0])->toMatchArray(['state' => 'no_room', 'reason' => 'FailedCreate']);
});
