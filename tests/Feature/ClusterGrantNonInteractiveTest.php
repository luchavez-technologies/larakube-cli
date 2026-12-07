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
