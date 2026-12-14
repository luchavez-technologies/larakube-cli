<?php

use App\Enums\ClusterTool;
use App\Support\Labels;
use App\Support\ToolRevision;
use Illuminate\Support\Facades\Process;

/** @param  list<array<string, mixed>>  $workloads */
function toolOutdatedFakes(array $registry, array $workloads = []): array
{
    return [
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode(json_encode($registry))),
        '*get deployment,statefulset,daemonset -A*' => Process::result(output: json_encode(['items' => $workloads])),
        '*' => Process::result(output: ''),
    ];
}

/** @param  array<string, string>  $annotations */
function toolOutdatedWorkload(string $tool, string $instance, array $annotations = [], string $image = 'example/image:1'): array
{
    return [
        'metadata' => [
            'labels' => [Labels::MANAGED_BY => 'larakube', Labels::TOOL => $tool, Labels::INSTANCE => $instance],
            'annotations' => $annotations,
        ],
        'spec' => ['template' => ['spec' => ['containers' => [['image' => $image]]]]],
    ];
}

test('tool:outdated tells current, outdated and never-stamped instances apart', function (): void {
    Process::fake(toolOutdatedFakes(
        [
            ['tool' => 'zitadel', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com'],
            ['tool' => 'openbao', 'instance' => 'design-example-com', 'host' => 'design.example.com'],
            ['tool' => 'zitadel', 'instance' => 'notes-example-com', 'host' => 'notes.example.com'],
        ],
        [
            toolOutdatedWorkload('zitadel', 'jobs-example-com', [Labels::REVISION => ToolRevision::for(ClusterTool::ZITADEL)], 'ghcr.io/zitadel/zitadel:v2.0.0'),
            toolOutdatedWorkload('openbao', 'design-example-com', [Labels::REVISION => 'aaaaaaaaaaaa', Labels::INSTALL_OPTIONS => '{"vpn-only":true}']),
            // Zitadel still carries no stamp: installed before revisions existed.
            toolOutdatedWorkload('zitadel', 'notes-example-com'),
        ],
    ));

    expect(Artisan::call('tool:outdated --context=test --json'))->toBe(0);

    $decoded = json_decode(Artisan::output(), true);
    $rows = collect($decoded)->keyBy('instance');

    expect($rows['jobs-example-com']['status'])->toBe('current')
        ->and($rows['jobs-example-com']['images'])->toBe(['ghcr.io/zitadel/zitadel:v2.0.0'])
        ->and($rows['design-example-com']['status'])->toBe('outdated')
        ->and($rows['design-example-com']['installedRevision'])->toBe('aaaaaaaaaaaa')
        ->and($rows['design-example-com']['installOptions'])->toBe(['vpn-only' => true])
        ->and($rows['notes-example-com']['status'])->toBe('unstamped')
        // Worst first, so the table leads with what needs attention.
        ->and(array_column($decoded, 'instance'))->toBe(['notes-example-com', 'design-example-com', 'jobs-example-com']);
});

test('tool:outdated points at tool:update for the same cluster when anything is behind', function (): void {
    Process::fake(toolOutdatedFakes([['tool' => 'zitadel', 'instance' => 'notes-example-com', 'host' => 'notes.example.com']]));

    $this->artisan('tool:outdated --context=test')
        ->assertExitCode(0)
        ->expectsOutputToContain('tool:update --context=test --all');
});

test('a workload missing its stamp makes the whole instance count as unstamped', function (): void {
    // What a half-finished update looks like: one component re-applied, one not.
    Process::fake(toolOutdatedFakes(
        [['tool' => 'zitadel', 'instance' => 'sso-example-com', 'host' => 'sso.example.com']],
        [
            toolOutdatedWorkload('zitadel', 'sso-example-com', [Labels::REVISION => ToolRevision::for(ClusterTool::ZITADEL)]),
            toolOutdatedWorkload('zitadel', 'sso-example-com'),
        ],
    ));

    expect(Artisan::call('tool:outdated --context=test --json'))->toBe(0)
        ->and(json_decode(Artisan::output(), true)[0]['status'])->toBe('unstamped');
});

test('tool:outdated lists every container with its running image, main one first, and this build\'s pin where known', function (): void {
    $workload = fn (string $name, ?string $component, array $containers): array => [
        'metadata' => [
            'name' => $name,
            'labels' => array_filter([Labels::MANAGED_BY => 'larakube', Labels::TOOL => 'openbao', Labels::INSTANCE => 'jobs-example-com', Labels::COMPONENT => $component]),
            'annotations' => [],
        ],
        'spec' => ['template' => ['spec' => ['containers' => $containers]]],
    ];

    Process::fake(toolOutdatedFakes(
        [['tool' => 'openbao', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com']],
        [
            $workload('zz-sidecar-jobs-example-com', 'sidecar', [['name' => 'helper', 'image' => 'busybox:1.36']]),
            $workload(App\Data\ToolInstance::forInstance(ClusterTool::OPENBAO, 'jobs-example-com')->deployment(), 'openbao', [['name' => 'openbao', 'image' => 'openbao/openbao:2.0.0']]),
        ],
    ));

    expect(Artisan::call('tool:outdated --context=test --json'))->toBe(0);

    $containers = json_decode(Artisan::output(), true)[0]['containers'];

    expect($containers[0])->toBe([
        'component' => 'openbao',
        'container' => 'openbao',
        'running' => 'openbao/openbao:2.0.0',
        'available' => ClusterTool::OPENBAO->vendor()->image('openbao'),
        'primary' => true,
        'digests' => [],
    ])
        ->and($containers[1]['running'])->toBe('busybox:1.36')
        ->and($containers[1]['primary'])->toBeFalse()
        // Nothing in openbao's pins mentions busybox: unknown, not "unchanged".
        ->and($containers[1]['available'])->toBeNull();
});

test('each container carries the digest its pods actually pulled, matched through the workload\'s selector', function (): void {
    $deployment = App\Data\ToolInstance::forInstance(ClusterTool::OPENBAO, 'jobs-example-com')->deployment();
    $digest = fn (string $c): string => 'sha256:'.str_repeat($c, 64);
    $pod = fn (string $app, string $imageId): array => [
        'metadata' => ['namespace' => 'larakube-secrets', 'labels' => ['app' => $app, 'pod-template-hash' => 'x']],
        'status' => ['containerStatuses' => [['name' => 'openbao', 'imageID' => "ghcr.io/openbao/openbao@{$imageId}"]]],
    ];

    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode(json_encode([['tool' => 'openbao', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com']]))),
        '*get deployment,statefulset,daemonset -A*' => Process::result(output: json_encode(['items' => [[
            'metadata' => [
                'name' => $deployment,
                'namespace' => 'larakube-secrets',
                'labels' => [Labels::MANAGED_BY => 'larakube', Labels::TOOL => 'openbao', Labels::INSTANCE => 'jobs-example-com', Labels::COMPONENT => 'openbao'],
                'annotations' => [],
            ],
            'spec' => [
                'selector' => ['matchLabels' => ['app' => $deployment]],
                'template' => ['spec' => ['containers' => [['name' => 'openbao', 'image' => 'ghcr.io/openbao/openbao:2.1.0']]]],
            ],
        ]]])),
        '*get pods -A*' => Process::result(output: json_encode(['items' => [
            // Mid-rollout: two pods of this Deployment on different digests.
            $pod($deployment, $digest('a')),
            $pod($deployment, $digest('b')),
            // Another workload's pod in the same namespace is never counted.
            $pod('something-else', $digest('c')),
        ]])),
        '*' => Process::result(output: ''),
    ]);

    expect(Artisan::call('tool:outdated --context=test --json'))->toBe(0)
        ->and(json_decode(Artisan::output(), true)[0]['containers'][0]['digests'])->toBe([$digest('a'), $digest('b')]);
});
