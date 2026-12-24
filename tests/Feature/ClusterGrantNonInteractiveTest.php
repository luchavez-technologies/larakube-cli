<?php

/**
 * cluster:grant headless behavior — LaraKube Cloud drives this to mint a
 * scoped teammate kubeconfig from a job container (§5 of larakube-cloud.md,
 * Teams/RBAC). Covers the non-interactive guards that must fail clearly
 * instead of hanging on a required prompt, and the --json wrapper's failure
 * shape. The full grant flow needs a real cluster + kubectl (the trait
 * helpers it uses are unit-tested in TeammateRbacTest); these tests exercise
 * the pre-kubectl guards only.
 */

use App\Facades\State;
use Illuminate\Support\Facades\Process;
use Laravel\Prompts\Prompt;
use Spatie\TemporaryDirectory\TemporaryDirectory;

beforeEach(function (): void {
    Prompt::interactive(false);

    // Run outside any project so resolveClusterTarget takes the standalone
    // (literal namespace + --context) branch — the path a Cloud job uses.
    $this->temporaryDirectory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $this->tempDir = $this->temporaryDirectory->path();
    $this->originalDir = getcwd();
    chdir($this->tempDir);
});

afterEach(function (): void {
    chdir($this->originalDir);
    $this->temporaryDirectory->delete();
});

test('a missing --name fails clearly under --no-interaction instead of prompting', function (): void {
    $this->artisan('cluster:grant', [
        'environment' => 'blue-production',
        '--context' => 'do-nyc1-blue',
        '--no-interaction' => true,
    ])->assertExitCode(1);

    expect(State::lastError())->toContain('--name=');
});

test('a missing namespace/context target fails clearly, not with a hang', function (): void {
    // No environment arg and no project → standalone branch with nothing to
    // target. Must error, not prompt.
    $this->artisan('cluster:grant', ['--name' => 'lloyd', '--no-interaction' => true])
        ->assertExitCode(1);

    expect(State::lastError())->toContain('namespace');
});

test('--json on a failing grant emits one parseable failure object', function (): void {
    $this->artisan('cluster:grant', [
        'environment' => 'blue-production',
        '--context' => 'do-nyc1-blue',
        '--json' => true,
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('"success":false')
        ->assertExitCode(1);
});

test('standalone cluster-wide grant resolves context without requiring an environment argument', function (): void {
    $this->artisan('cluster:grant', [
        '--name' => 'alice',
        '--context' => 'do-nyc1-blue',
        '--cluster' => true,
        '--no-interaction' => true,
    ]);

    expect(State::lastError())->not->toContain('Provide a namespace, or run inside a project to pick an environment.');
});

test('standalone scoped grant with --namespaces resolves context without requiring an environment argument', function (): void {
    $this->artisan('cluster:grant', [
        '--name' => 'alice',
        '--context' => 'do-nyc1-blue',
        '--namespaces' => 'production',
        '--no-interaction' => true,
    ]);

    expect(State::lastError())->not->toContain('Provide a namespace, or run inside a project to pick an environment.');
});

test('cluster:grant accepts --output and --export-rbac options without validation error', function (): void {
    $this->artisan('cluster:grant', [
        '--name' => 'alice',
        '--context' => 'do-nyc1-blue',
        '--cluster' => true,
        '--output' => '/tmp/alice.kubeconfig',
        '--export-rbac' => '/tmp/alice-rbac.yaml',
        '--no-interaction' => true,
    ]);

    expect(State::lastError())->not->toContain('does not exist');
});

test('a failing identity apply reports kubectl\'s own reason, so Cloud can show why', function (): void {
    Process::fake([
        '*apply -f*' => Process::result(errorOutput: 'getting credentials: exec: executable gke-gcloud-auth-plugin not found', exitCode: 1),
        '*' => Process::result(),
    ]);

    $this->artisan('cluster:grant', [
        '--name' => 'larakube-cloud-reader',
        '--context' => 'gke-example',
        '--cluster' => true,
        '--read' => true,
        '--no-interaction' => true,
    ]);

    expect(State::lastError())->toContain('Failed to create the teammate identity: getting credentials: exec: executable gke-gcloud-auth-plugin not found');
});

/** @return array<string, mixed> */
function grantDeployerFakes(array $overrides = []): array
{
    return array_merge([
        '*version --client*' => Process::result(output: '{"clientVersion":{"minor":"34"}}'),
        '*get namespace*' => Process::result(output: 'namespace/larakube-widget'),
        '*apply -f*' => Process::result(output: 'serviceaccount/larakube-deployer-widget-example-com created'),
        '*{.data.token}*' => Process::result(output: base64_encode('deploy-token')),
        '*{.data.ca*crt}*' => Process::result(output: 'Q0EtREFUQQ=='),
        '*cluster.server*' => Process::result(output: 'https://203.0.113.10:6443'),
    ], $overrides, ['*' => Process::result(output: '')]);
}

test('--deployer mints deploy-only access to one install and writes its kubeconfig', function (): void {
    Process::fake(grantDeployerFakes());

    $this->artisan('cluster:grant', [
        '--deployer' => true,
        '--name' => 'widget.example.com',
        '--namespaces' => 'larakube-widget',
        '--context' => 'kiri',
        '--no-interaction' => true,
    ])->assertExitCode(0);

    $kubeconfig = (string) file_get_contents($this->tempDir.'/larakube-deployer-widget-example-com.kubeconfig');
    expect($kubeconfig)->toContain('namespace: larakube-widget')
        ->and($kubeconfig)->toContain('token: deploy-token');

    Process::assertNotRan(fn ($job) => str_contains($job->command, 'create namespace'));
    Process::assertNotRan(fn ($job) => str_contains($job->command, 'delete secret'));
});

test('--deployer refuses to mix with another access level', function (): void {
    Process::fake(grantDeployerFakes());

    $this->artisan('cluster:grant', [
        '--deployer' => true,
        '--edit' => true,
        '--name' => 'widget.example.com',
        '--namespaces' => 'larakube-widget',
        '--context' => 'kiri',
        '--no-interaction' => true,
    ])->assertExitCode(1);

    expect(State::lastError())->toContain('--deployer is its own access level');
    Process::assertNotRan(fn ($job) => str_contains($job->command, 'apply -f'));
});

test('--deployer covers exactly one install', function (): void {
    Process::fake(grantDeployerFakes());

    $this->artisan('cluster:grant', [
        '--deployer' => true,
        '--name' => 'widget.example.com',
        '--namespaces' => 'larakube-widget,larakube-other',
        '--context' => 'kiri',
        '--no-interaction' => true,
    ])->assertExitCode(1);

    expect(State::lastError())->toContain('exactly one install');
});

test('--deployer never creates a missing namespace', function (): void {
    Process::fake(grantDeployerFakes(['*get namespace*' => Process::result(output: '', exitCode: 1)]));

    $this->artisan('cluster:grant', [
        '--deployer' => true,
        '--name' => 'widget.example.com',
        '--namespaces' => 'larakube-widget',
        '--context' => 'kiri',
        '--no-interaction' => true,
    ])->assertExitCode(1);

    Process::assertNotRan(fn ($job) => str_contains($job->command, 'create namespace') || str_contains($job->command, 'apply -f'));
});

test('--rotate removes the old token before issuing a new one', function (): void {
    Process::fake(grantDeployerFakes());

    $this->artisan('cluster:grant', [
        '--deployer' => true,
        '--rotate' => true,
        '--name' => 'widget.example.com',
        '--namespaces' => 'larakube-widget',
        '--context' => 'kiri',
        '--no-interaction' => true,
    ])->assertExitCode(0);

    $seen = [];
    Process::assertNotRan(function ($job) use (&$seen): bool {
        $seen[] = $job->command;

        return false;
    });
    $commands = collect($seen);
    $deleted = $commands->search(fn (string $c) => str_contains($c, "delete secret 'larakube-deployer-widget-example-com-token'"));
    $applied = $commands->search(fn (string $c) => str_contains($c, 'apply -f'));

    expect($deleted)->not->toBeFalse()
        ->and($deleted)->toBeLessThan($applied);
});
