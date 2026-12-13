<?php

use App\Enums\ClusterTool;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;

test('every tool that serves a host has a show command', function (): void {
    $commands = $this->app->make(Kernel::class)->all();

    foreach (ClusterTool::cases() as $tool) {
        if ($tool->service() === null) {
            // ExternalDNS has no ingress of its own — nothing to show a URL for.
            expect($commands)->not->toHaveKey($tool->showCommand());

            continue;
        }

        expect($commands)->toHaveKey($tool->showCommand());
    }
});

test('show commands take the environment as their only positional and default to local', function (): void {
    $commands = $this->app->make(Kernel::class)->all();

    foreach (ClusterTool::cases() as $tool) {
        if ($tool->service() === null) {
            continue;
        }

        $definition = $commands[$tool->showCommand()]->getDefinition();

        expect(array_keys($definition->getArguments()))->toBe(['environment'])
            ->and($definition->getArgument('environment')->getDefault())->toBe('local');
    }
});

test('show exits non-zero and points at init when the tool is not installed', function (): void {
    Process::fake([
        // Empty registry: nothing is installed on this cluster.
        '*larakube-tools-registry*' => Process::result(output: ''),
        '*' => Process::result(output: ''),
    ]);

    $this->artisan('grafana:show local')
        ->assertExitCode(1)
        ->expectsOutputToContain('is not installed')
        ->expectsOutputToContain('tool:init local --tool=grafana');
});

test('the tool:show --tool= proxy forwards --domain= to the underlying {tool}:show', function (): void {
    // Regression: the dispatcher's own signature never declared --domain, so
    // `tool:show --tool=grafana --domain=X` failed outright ("The
    // --domain option does not exist") before this was fixed — silently
    // breaking any caller (e.g. the Desktop app) that targets one instance
    // through the generic entry point instead of grafana:show directly.
    Process::fake([
        '*larakube-tools-registry*' => Process::result(output: ''),
        '*get deployment -n larakube-shared *' => Process::result(output: 'grafana-peanut-example-com'),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('tool:show local --tool=grafana --domain=peanut.example.com --json --no-interaction');
    $payload = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0)
        ->and($payload['tool'])->toBe('grafana')
        ->and($payload['instance'])->toBe('peanut-example-com');
});

test('show without --domain still resolves normally when only one instance is registered', function (): void {
    Process::fake([
        '*larakube-tools-registry*' => Process::result(
            output: base64_encode((string) json_encode([
                ['tool' => 'netbird', 'instance' => 'vpn-one-example-com', 'installedAt' => '2026-08-01T00:00:00+00:00', 'host' => 'vpn-one.example.com'],
            ])),
        ),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('netbird:show local --json --no-interaction');
    $payload = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0)
        ->and($payload['instance'])->toBe('vpn-one-example-com')
        ->and($payload['host'])->toBe('vpn-one.example.com');
});

test('--json emits a machine-readable object instead of a table', function (): void {
    Process::fake([
        // The registry Secret holds base64'd JSON — a flat list across every tool/instance.
        '*larakube-tools-registry*' => Process::result(
            output: base64_encode((string) json_encode([
                ['tool' => 'netbird', 'instance' => 'main', 'installedAt' => '2026-08-01T00:00:00+00:00', 'host' => 'vpn.example.com'],
            ])),
        ),
        '*' => Process::result(output: ''),
    ]);

    // Asserted on the raw buffer rather than expectsOutputToContain(): the whole
    // document is emitted as ONE line() call, which that matcher doesn't split.
    $exit = Artisan::call('netbird:show local --json');
    $payload = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0)
        ->and($payload)->toMatchArray([
            'tool' => 'netbird',
            'environment' => 'local',
            'installed' => true,
            'namespace' => 'larakube-vpn',
            'host' => 'vpn.example.com',
            'url' => 'https://vpn.example.com',
        ])
        ->and($payload['wirings'])->toHaveKeys(['sso', 'mail', 'secrets', 'vpn', 'meet'])
        ->and($payload['components'][0])->toHaveKeys(['key', 'role', 'deployment', 'labels'])
        ->and($payload['components'][0]['deployment'])->toEndWith('-main');
});

test('--json reports component readiness and replicas from live cluster deployments', function (): void {
    $deploymentListJson = json_encode([
        'items' => [
            [
                'metadata' => ['name' => 'grafana-monitor-main'],
                'spec' => ['replicas' => 1],
                'status' => ['readyReplicas' => 1, 'replicas' => 1],
            ],
            [
                'metadata' => ['name' => 'prometheus-monitor-main'],
                'spec' => ['replicas' => 1],
                'status' => ['readyReplicas' => 1, 'replicas' => 1],
            ],
        ],
    ]);

    Process::fake([
        '*larakube-tools-registry*' => Process::result(
            output: base64_encode((string) json_encode([
                ['tool' => 'grafana', 'instance' => 'monitor-main', 'installedAt' => '2026-08-01T00:00:00+00:00', 'host' => 'grafana.example.com'],
            ])),
        ),
        '*get deployment -n larakube-shared -o json*' => Process::result(output: (string) $deploymentListJson),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('grafana:show local --json');
    $payload = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0)
        ->and($payload['components'])->not->toBeEmpty()
        ->and($payload['components'][0])->toMatchArray([
            'key' => 'grafana',
            'deployed' => true,
            'ready' => true,
            'replicas' => '1/1',
            'paused' => false,
        ])
        ->and($payload['components'][1])->toMatchArray([
            'key' => 'prometheus',
            'deployed' => true,
            'ready' => true,
            'replicas' => '1/1',
            'paused' => false,
        ]);
});

test('--json reports paused when a deployment carries the pause annotation', function (): void {
    $deploymentListJson = json_encode([
        'items' => [
            [
                'metadata' => ['name' => 'grafana-monitor-main', 'annotations' => ['larakube.app/paused-replicas' => '1']],
                'spec' => ['replicas' => 0],
                'status' => ['readyReplicas' => 0, 'replicas' => 0],
            ],
            [
                'metadata' => ['name' => 'prometheus-monitor-main'],
                'spec' => ['replicas' => 0],
                'status' => ['readyReplicas' => 0, 'replicas' => 0],
            ],
        ],
    ]);

    Process::fake([
        '*larakube-tools-registry*' => Process::result(
            output: base64_encode((string) json_encode([
                ['tool' => 'grafana', 'instance' => 'monitor-main', 'installedAt' => '2026-08-01T00:00:00+00:00', 'host' => 'grafana.example.com'],
            ])),
        ),
        '*get deployment -n larakube-shared -o json*' => Process::result(output: (string) $deploymentListJson),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('grafana:show local --json');
    $payload = json_decode(Artisan::output(), true);

    expect($exit)->toBe(0)
        ->and($payload['components'][0])->toMatchArray(['key' => 'grafana', 'paused' => true])
        ->and($payload['components'][1])->toMatchArray(['key' => 'prometheus', 'paused' => false]);
});
