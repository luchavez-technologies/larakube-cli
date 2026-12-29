<?php

use App\Enums\ClusterTool;
use App\Support\Labels;
use App\Support\ToolRevision;
use Illuminate\Support\Facades\Process;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

afterEach(function (): void {
    MockClient::destroyGlobal();
});

function toolRevisionStampFakes(): array
{
    return [
        '*get secret larakube-tools-registry*--ignore-not-found*' => Process::result(output: ''),
        '*get secret *' => Process::result(output: '', exitCode: 1),
        '*create namespace*' => Process::result(output: 'namespace created'),
        '*create secret generic*' => Process::result(output: 'secret created'),
        '*apply -f *' => Process::result(output: 'applied'),
        '*rollout *' => Process::result(output: 'rollout success'),
        '*wait *' => Process::result(output: 'wait success'),
        '*exec *' => Process::result(output: 'success'),
        '*annotate *' => Process::result(output: 'annotated'),
    ];
}

/** The `kubectl annotate` the install ran, or null. */
function toolRevisionStampCommand(): ?string
{
    $stamp = null;

    Process::assertRan(function ($process) use (&$stamp): bool {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        if (str_contains($command, ' annotate ') && str_contains($command, Labels::REVISION)) {
            $stamp = $command;

            return true;
        }

        return false;
    });

    return $stamp;
}

test('an install stamps its workloads with the revision that rendered them and the options it ran with', function (): void {
    openBaoRegistered();
    Process::fake([
        '*get secret*root-token*' => Process::result(output: base64_encode('hvs.existing')),
        '*get secret*unseal-key*' => Process::result(output: base64_encode('existing-unseal-key')),
        '*get secret*admin-username*' => Process::result(output: base64_encode('admin')),
        '*get secret*admin-password*' => Process::result(output: base64_encode('existing-pw')),
        ...toolRevisionStampFakes(),
        '*' => Process::result(),
    ]);
    Saloon::fake([
        MockResponse::make(['initialized' => true]),
        MockResponse::make(['sealed' => false]),
        MockResponse::make(['data' => ['secret/' => ['type' => 'kv']]]),
        MockResponse::make(['userpass/' => ['type' => 'userpass']]),
        MockResponse::make([]),
        MockResponse::make([]),
    ]);

    $this->artisan('tool:init --tool=openbao local --vpn-only --no-interaction')->assertExitCode(0);

    $stamp = toolRevisionStampCommand();

    expect($stamp)->not->toBeNull()
        ->and($stamp)->toContain('deployment,statefulset,daemonset')
        ->and($stamp)->toContain(Labels::TOOL.'=openbao')
        ->and($stamp)->toContain(Labels::REVISION.'='.ToolRevision::for(ClusterTool::OPENBAO))
        ->and($stamp)->toContain('"vpn-only":true')
        ->and($stamp)->toContain('--overwrite')
        // Mechanics are never replayed.
        ->and($stamp)->not->toContain('"force"')
        ->and($stamp)->not->toContain('"context"');
});

test('a revision is a short hash that stays the same while the tool\'s templates and pins do', function (): void {
    $openbao = ToolRevision::for(ClusterTool::OPENBAO);

    expect($openbao)->toMatch('/^[0-9a-f]{12}$/')
        ->and(ToolRevision::for(ClusterTool::OPENBAO))->toBe($openbao);
});

test('mechanics are excluded from the install-options annotation while durable flags are kept', function (): void {
    $command = new class extends Illuminate\Console\Command
    {
        use App\Traits\DeploysClusterTool;

        protected $signature = 'stamp:probe {--domain=} {--vpn-only} {--context=} {--force}';

        public function handle(): int
        {
            return self::SUCCESS;
        }

        public function recorded(): array
        {
            return $this->recordableInstallOptions(ClusterTool::OPENBAO);
        }
    };

    $command->setLaravel(app());
    $command->run(new Symfony\Component\Console\Input\ArrayInput([
        '--domain' => 'secrets.example.com',
        '--vpn-only' => true,
        '--context' => 'prod',
        '--force' => true,
    ]), new Symfony\Component\Console\Output\NullOutput);

    $recorded = $command->recorded();

    expect($recorded)->toHaveKey('domain', 'secrets.example.com')
        ->and($recorded)->toHaveKey('vpn-only', true)
        ->and($recorded)->not->toHaveKey('context')
        ->and($recorded)->not->toHaveKey('force');
});
