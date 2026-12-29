<?php

use App\Enums\ClusterTool;
use App\Support\Labels;
use App\Support\ToolRevision;
use Illuminate\Support\Facades\Process;

/**
 * @param  list<array<string, mixed>>  $registry
 * @param  list<array<string, mixed>>  $workloads
 * @param  list<array<string, mixed>>  $ingresses
 */
function toolUpdateFakes(array $registry, array $workloads = [], array $ingresses = []): array
{
    return [
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode(json_encode($registry))),
        '*get deployment,statefulset,daemonset -A*' => Process::result(output: json_encode(['items' => $workloads])),
        '*get ingress *' => Process::result(output: json_encode(['items' => $ingresses])),
        '*' => Process::result(output: ''),
    ];
}

function toolUpdateWorkload(string $tool, string $instance, array $annotations = []): array
{
    return [
        'metadata' => [
            'labels' => [Labels::MANAGED_BY => 'larakube', Labels::TOOL => $tool, Labels::INSTANCE => $instance],
            'annotations' => $annotations,
        ],
        'spec' => ['template' => ['spec' => ['containers' => [['image' => 'example/image:1']]]]],
    ];
}

/** @return list<array<string, mixed>> */
function toolUpdateDryRun(object $test, string $arguments): array
{
    $exit = Artisan::call(trim("tool:update --context=test {$arguments} --dry-run --json"));

    expect($exit)->toBe(0);

    return json_decode(Artisan::output(), true);
}

test('tool:update needs exactly one of --tool or --all', function (string $arguments): void {
    Process::fake(toolUpdateFakes([]));

    $this->artisan("tool:update --context=test {$arguments}")
        ->assertExitCode(1)
        ->expectsOutputToContain('Pass either --tool=NAME or --all.');
})->with(['neither' => [''], 'both' => ['--all --tool=openbao']]);

test('--all re-runs every instance that is behind with the options it was installed with, and skips current ones', function (): void {
    Process::fake(toolUpdateFakes(
        [
            ['tool' => 'openbao', 'instance' => 'secrets-example-com', 'host' => 'secrets.example.com'],
            ['tool' => 'openbao', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com'],
        ],
        [
            toolUpdateWorkload('openbao', 'secrets-example-com', [Labels::REVISION => 'aaaaaaaaaaaa', Labels::INSTALL_OPTIONS => '{"vpn-only":true}']),
            toolUpdateWorkload('openbao', 'jobs-example-com', [Labels::REVISION => ToolRevision::for(ClusterTool::OPENBAO)]),
        ],
    ));

    $results = toolUpdateDryRun($this, '--all');

    expect($results)->toHaveCount(1)
        ->and($results[0]['host'])->toBe('secrets.example.com')
        ->and($results[0]['outcome'])->toBe('planned')
        ->and($results[0]['command'])->toBe('larakube tool:init --tool=openbao --vpn-only --domain=secrets.example.com --context=test --force');
});

test('an untracked install keeps its VPN restriction from what the cluster still knows, and only options its init accepts', function (): void {
    $middleware = App\Data\ToolInstance::forHost(ClusterTool::OPENBAO, 'secrets.example.com')->vpnMiddleware()->traefikMiddleware();

    Process::fake(toolUpdateFakes(
        [['tool' => 'openbao', 'instance' => 'secrets-example-com', 'host' => 'secrets.example.com', 'adminEmail' => 'admin@example.com']],
        [toolUpdateWorkload('openbao', 'secrets-example-com')],
        [[
            'metadata' => ['annotations' => ['traefik.ingress.kubernetes.io/router.middlewares' => $middleware]],
            'spec' => ['rules' => [['host' => 'secrets.example.com']]],
        ]],
    ));

    $command = toolUpdateDryRun($this, '--all')[0]['command'];

    expect($command)->toContain('--vpn-only')
        ->and($command)->toContain('--domain=secrets.example.com')
        // The registry remembers an admin email, but OpenBao's init has no such option.
        ->and($command)->not->toContain('--admin-email');
});

test('a public untracked install is not made VPN-only', function (): void {
    Process::fake(toolUpdateFakes(
        [['tool' => 'openbao', 'instance' => 'notes-example-com', 'host' => 'notes.example.com']],
        [toolUpdateWorkload('openbao', 'notes-example-com')],
        [['metadata' => ['annotations' => []], 'spec' => ['rules' => [['host' => 'notes.example.com']]]]],
    ));

    expect(toolUpdateDryRun($this, '--all')[0]['command'])->not->toContain('--vpn-only');
});

test('--tool re-applies even an up-to-date instance, to repair drift', function (): void {
    Process::fake(toolUpdateFakes(
        [['tool' => 'openbao', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com']],
        [toolUpdateWorkload('openbao', 'jobs-example-com', [Labels::REVISION => ToolRevision::for(ClusterTool::OPENBAO)])],
    ));

    $results = toolUpdateDryRun($this, '--tool=openbao');

    expect($results[0]['was'])->toBe('current')
        ->and($results[0]['command'])->toContain('--tool=openbao --domain=jobs.example.com');
});

test('--all with nothing behind says so and runs nothing', function (): void {
    Process::fake(toolUpdateFakes(
        [['tool' => 'openbao', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com']],
        [toolUpdateWorkload('openbao', 'jobs-example-com', [Labels::REVISION => ToolRevision::for(ClusterTool::OPENBAO)])],
    ));

    $this->artisan('tool:update --context=test --all')
        ->assertExitCode(0)
        ->expectsOutputToContain('Every installed tool is up to date.');
});

test('--all carries on past an instance whose re-run throws, and reports it as failed', function (): void {
    Process::fake(toolUpdateFakes(
        [
            ['tool' => 'openbao', 'instance' => 'notes-example-com', 'host' => 'notes.example.com'],
            ['tool' => 'openbao', 'instance' => 'secrets-example-com', 'host' => 'secrets.example.com'],
        ],
        [toolUpdateWorkload('openbao', 'notes-example-com'), toolUpdateWorkload('openbao', 'secrets-example-com')],
    ));

    // A stand-in tool:init: one instance throws the way a missing --admin-email did live.
    $stub = new class extends Illuminate\Console\Command
    {
        /** @var list<string> */
        public array $ran = [];

        protected $signature = 'tool:init {--tool=} {--domain=} {--context=} {--force}';

        public function handle(): int
        {
            $this->ran[] = (string) $this->option('domain');

            if ($this->option('domain') === 'notes.example.com') {
                throw new App\Exceptions\MissingFlagException('admin-email', 'Primary administrator email');
            }

            return self::SUCCESS;
        }
    };
    app(Illuminate\Contracts\Console\Kernel::class)->registerCommand($stub);

    expect(Artisan::call('tool:update --context=test --all --json'))->toBe(1);

    $results = collect(json_decode(Artisan::output(), true))->keyBy('host');

    expect($stub->ran)->toEqualCanonicalizing(['secrets.example.com', 'notes.example.com'])
        ->and($results['notes.example.com']['outcome'])->toBe('failed')
        ->and($results['notes.example.com']['error'])->toContain('admin-email')
        ->and($results['secrets.example.com']['outcome'])->toBe('updated');
});

test('each instance gets a start line and a closing line, which Desktop reads for per-app progress', function (): void {
    Process::fake(toolUpdateFakes(
        [
            ['tool' => 'openbao', 'instance' => 'notes-example-com', 'host' => 'notes.example.com'],
            ['tool' => 'openbao', 'instance' => 'secrets-example-com', 'host' => 'secrets.example.com'],
        ],
        [toolUpdateWorkload('openbao', 'notes-example-com'), toolUpdateWorkload('openbao', 'secrets-example-com')],
    ));

    app(Illuminate\Contracts\Console\Kernel::class)->registerCommand(new class extends Illuminate\Console\Command
    {
        protected $signature = 'tool:init {--tool=} {--domain=} {--context=} {--force}';

        public function handle(): int
        {
            if ($this->option('domain') === 'notes.example.com') {
                throw new App\Exceptions\MissingFlagException('admin-email', 'Primary administrator email');
            }

            return self::SUCCESS;
        }
    });

    $this->artisan('tool:update --context=test --all')
        ->expectsOutputToContain('Updating OpenBao (notes.example.com)...')
        ->expectsOutputToContain('Update failed: OpenBao (notes.example.com): Missing required --admin-email')
        ->expectsOutputToContain('Updating OpenBao (secrets.example.com)...')
        ->expectsOutputToContain('Updated OpenBao (secrets.example.com).');
});

function toolUpdatePausedWorkload(string $tool, string $instance): array
{
    return array_replace_recursive(toolUpdateWorkload($tool, $instance, [
        Labels::REVISION => 'aaaaaaaaaaaa',
        'larakube.app/paused-replicas' => '1',
    ]), ['kind' => 'Deployment', 'spec' => ['replicas' => 0]]);
}

test('--all skips a paused instance instead of starting it again, and still updates the rest', function (): void {
    Process::fake(toolUpdateFakes(
        [
            ['tool' => 'openbao', 'instance' => 'secrets-example-com', 'host' => 'secrets.example.com'],
            ['tool' => 'openbao', 'instance' => 'monitor-example-com', 'host' => 'monitor.example.com'],
        ],
        [
            toolUpdatePausedWorkload('openbao', 'secrets-example-com'),
            toolUpdateWorkload('openbao', 'monitor-example-com', [Labels::REVISION => 'aaaaaaaaaaaa']),
        ],
    ));

    $results = collect(toolUpdateDryRun($this, '--all'))->keyBy('host');

    expect($results['secrets.example.com']['outcome'])->toBe('skipped')
        ->and($results['secrets.example.com']['error'])->toBe('paused')
        ->and($results['monitor.example.com']['outcome'])->toBe('planned');
});

test('a running Deployment that still carries a pause marker is not paused, so it updates', function (): void {
    Process::fake(toolUpdateFakes(
        [['tool' => 'openbao', 'instance' => 'monitor-example-com', 'host' => 'monitor.example.com']],
        [array_replace_recursive(toolUpdatePausedWorkload('openbao', 'monitor-example-com'), ['spec' => ['replicas' => 1]])],
    ));

    expect(toolUpdateDryRun($this, '--all')[0]['outcome'])->toBe('planned');
});
