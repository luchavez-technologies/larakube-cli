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
})->with(['neither' => [''], 'both' => ['--all --tool=zitadel']]);

test('--all re-runs every instance that is behind with the options it was installed with, and skips current ones', function (): void {
    Process::fake(toolUpdateFakes(
        [
            ['tool' => 'openbao', 'instance' => 'secrets-example-com', 'host' => 'secrets.example.com'],
            ['tool' => 'zitadel', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com'],
        ],
        [
            toolUpdateWorkload('openbao', 'secrets-example-com', [Labels::REVISION => 'aaaaaaaaaaaa', Labels::INSTALL_OPTIONS => '{"vpn-only":true}']),
            toolUpdateWorkload('zitadel', 'jobs-example-com', [Labels::REVISION => ToolRevision::for(ClusterTool::ZITADEL)]),
        ],
    ));

    $results = toolUpdateDryRun($this, '--all');

    expect($results)->toHaveCount(1)
        ->and($results[0]['tool'])->toBe('openbao')
        ->and($results[0]['outcome'])->toBe('planned')
        ->and($results[0]['command'])->toBe('larakube tool:init --tool=openbao --vpn-only --domain=secrets.example.com --context=test --force');
});

test('an untracked install keeps its VPN restriction, Commons choice and admin email from what the cluster still knows', function (): void {
    Process::fake(toolUpdateFakes(
        [['tool' => 'zitadel', 'instance' => 'sso-example-com', 'host' => 'sso.example.com', 'noPlex' => true, 'adminEmail' => 'admin@example.com']],
        [toolUpdateWorkload('zitadel', 'sso-example-com')],
        [[
            'metadata' => ['annotations' => ['traefik.ingress.kubernetes.io/router.middlewares' => 'larakube-sso-zitadel-vpn-only-sso-example-com@kubernetescrd']],
            'spec' => ['rules' => [['host' => 'sso.example.com']]],
        ]],
    ));

    $command = toolUpdateDryRun($this, '--all')[0]['command'];

    expect($command)->toContain('--admin-email=admin@example.com')
        ->and($command)->toContain('--vpn-only')
        ->and($command)->toContain('--no-plex')
        ->and($command)->toContain('--domain=sso.example.com');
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
        [['tool' => 'zitadel', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com']],
        [toolUpdateWorkload('zitadel', 'jobs-example-com', [Labels::REVISION => ToolRevision::for(ClusterTool::ZITADEL)])],
    ));

    $results = toolUpdateDryRun($this, '--tool=zitadel');

    expect($results[0]['was'])->toBe('current')
        ->and($results[0]['command'])->toContain('--tool=zitadel --domain=jobs.example.com');
});

test('--all with nothing behind says so and runs nothing', function (): void {
    Process::fake(toolUpdateFakes(
        [['tool' => 'zitadel', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com']],
        [toolUpdateWorkload('zitadel', 'jobs-example-com', [Labels::REVISION => ToolRevision::for(ClusterTool::ZITADEL)])],
    ));

    $this->artisan('tool:update --context=test --all')
        ->assertExitCode(0)
        ->expectsOutputToContain('Every installed tool is up to date.');
});

test('--all carries on past an instance whose re-run throws, and reports it as failed', function (): void {
    Process::fake(toolUpdateFakes(
        [
            ['tool' => 'zitadel', 'instance' => 'notes-example-com', 'host' => 'notes.example.com'],
            ['tool' => 'openbao', 'instance' => 'secrets-example-com', 'host' => 'secrets.example.com'],
        ],
        [toolUpdateWorkload('zitadel', 'notes-example-com'), toolUpdateWorkload('openbao', 'secrets-example-com')],
    ));

    // A stand-in tool:init: Zitadel throws the way a missing --admin-email did live.
    $stub = new class extends Illuminate\Console\Command
    {
        /** @var list<string> */
        public array $ran = [];

        protected $signature = 'tool:init {--tool=} {--domain=} {--context=} {--force}';

        public function handle(): int
        {
            $this->ran[] = (string) $this->option('tool');

            if ($this->option('tool') === 'zitadel') {
                throw new App\Exceptions\MissingFlagException('admin-email', 'Primary administrator email for Zitadel');
            }

            return self::SUCCESS;
        }
    };
    app(Illuminate\Contracts\Console\Kernel::class)->registerCommand($stub);

    expect(Artisan::call('tool:update --context=test --all --json'))->toBe(1);

    $results = collect(json_decode(Artisan::output(), true))->keyBy('tool');

    expect($stub->ran)->toBe(['openbao', 'zitadel'])
        ->and($results['zitadel']['outcome'])->toBe('failed')
        ->and($results['zitadel']['error'])->toContain('admin-email')
        ->and($results['openbao']['outcome'])->toBe('updated');
});

test('each instance gets a start line and a closing line, which Desktop reads for per-app progress', function (): void {
    Process::fake(toolUpdateFakes(
        [
            ['tool' => 'zitadel', 'instance' => 'notes-example-com', 'host' => 'notes.example.com'],
            ['tool' => 'openbao', 'instance' => 'secrets-example-com', 'host' => 'secrets.example.com'],
        ],
        [toolUpdateWorkload('zitadel', 'notes-example-com'), toolUpdateWorkload('openbao', 'secrets-example-com')],
    ));

    app(Illuminate\Contracts\Console\Kernel::class)->registerCommand(new class extends Illuminate\Console\Command
    {
        protected $signature = 'tool:init {--tool=} {--domain=} {--context=} {--force}';

        public function handle(): int
        {
            if ($this->option('tool') === 'zitadel') {
                throw new App\Exceptions\MissingFlagException('admin-email', 'Primary administrator email for Zitadel');
            }

            return self::SUCCESS;
        }
    });

    $this->artisan('tool:update --context=test --all')
        ->expectsOutputToContain('Updating Zitadel (notes.example.com)...')
        ->expectsOutputToContain('Update failed: Zitadel (notes.example.com): Missing required --admin-email')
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
            ['tool' => 'zitadel', 'instance' => 'monitor-example-com', 'host' => 'monitor.example.com'],
        ],
        [
            toolUpdatePausedWorkload('openbao', 'secrets-example-com'),
            toolUpdateWorkload('zitadel', 'monitor-example-com', [Labels::REVISION => 'aaaaaaaaaaaa']),
        ],
    ));

    $results = collect(toolUpdateDryRun($this, '--all'))->keyBy('tool');

    expect($results['openbao']['outcome'])->toBe('skipped')
        ->and($results['openbao']['error'])->toBe('paused')
        ->and($results['zitadel']['outcome'])->toBe('planned');
});

test('a running Deployment that still carries a pause marker is not paused, so it updates', function (): void {
    Process::fake(toolUpdateFakes(
        [['tool' => 'zitadel', 'instance' => 'monitor-example-com', 'host' => 'monitor.example.com']],
        [array_replace_recursive(toolUpdatePausedWorkload('zitadel', 'monitor-example-com'), ['spec' => ['replicas' => 1]])],
    ));

    expect(toolUpdateDryRun($this, '--all')[0]['outcome'])->toBe('planned');
});
