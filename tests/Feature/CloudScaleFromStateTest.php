<?php

use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Spatie\TemporaryDirectory\TemporaryDirectory;

beforeEach(function (): void {
    $this->home = TemporaryDirectory::make()->deleteWhenDestroyed();
    $_SERVER['HOME'] = $this->home->path();
    $this->tofu = $this->home->path().'/tofu';
    file_put_contents($this->tofu, "#!/bin/sh\nexit 0\n");
    chmod($this->tofu, 0755);
    file_put_contents($this->home->path().'/gcp.json', '{"type":"service_account","project_id":"example"}');

    $this->before = [];
    foreach ([
        'LARAKUBE_TOFU_STATE_ID' => '01jexamplestateid000000000',
        'LARAKUBE_TOFU_STATE_BUCKET' => 'example-bucket',
        'LARAKUBE_TOFU_STATE_ENDPOINT' => 'https://example.com',
        'LARAKUBE_TOFU_PASSPHRASE' => 'not-a-real-passphrase-000',
    ] as $key => $value) {
        $this->before[$key] = getenv($key);
        putenv("{$key}={$value}");
    }
    Sleep::fake();
});

afterEach(function (): void {
    foreach ($this->before as $key => $value) {
        putenv($value === false ? $key : "{$key}={$value}");
    }
});

/** @param list<array<string, mixed>> $changes what the plan would do */
function fakeResizePlan(string $tofu, array $changes, int $applyExit = 0): void
{
    $server = ['name' => 'cloud-server', 'zone' => 'asia-east1-a', 'machine_type' => 'e2-standard-2'];

    Process::fake([
        'command -v tofu' => Process::result($tofu),
        '*tofu* version*' => Process::result('OpenTofu v1.13.14'),
        '*show -json resize.tfplan*' => Process::result((string) json_encode(['planned_values' => ['root_module' => []], 'resource_changes' => $changes])),
        '*show -json*' => Process::result((string) json_encode(['values' => ['root_module' => ['resources' => [['address' => 'google_compute_instance.larakube', 'values' => $server]]]]])),
        '* apply *' => Process::result(exitCode: $applyExit),
        '*' => Process::result(),
    ]);
}

/** @param array<string, mixed> $after */
function serverChange(array $actions, array $after): array
{
    return ['address' => 'google_compute_instance.larakube', 'change' => ['actions' => $actions, 'before' => ['machine_type' => 'e2-standard-2', 'tags' => ['web']], 'after' => ['machine_type' => 'e2-standard-2', 'tags' => ['web'], ...$after]]];
}

function resizeArgs(object $test, array $with = []): array
{
    return ['environment' => 'cloud-server', '--size' => 'e2-medium', '--provider' => 'gcp', '--force' => true, '--gcp-project' => 'example-project', '--gcp-credentials' => $test->home->path().'/gcp.json', ...$with];
}

test('resizes from remote state, planning the server alone and keeping everything else', function (): void {
    fakeResizePlan($this->tofu, [
        ['address' => 'google_compute_address.larakube', 'change' => ['actions' => ['no-op'], 'before' => [], 'after' => []]],
        serverChange(['update'], ['machine_type' => 'e2-medium']),
    ]);

    $this->artisan('cloud:scale', resizeArgs($this))->assertExitCode(0);

    $folder = $this->home->path().'/.larakube/tofu/cloud-server';
    expect((string) file_get_contents($folder.'/main.tf'))
        ->toContain('machine_type = "e2-medium"')
        ->toContain('zone         = "asia-east1-a"')
        ->toContain('ignore_changes = [boot_disk, network_interface, metadata,')
        // Reading this back needs a Google API that many projects have switched off.
        ->not->toContain('google_project_service')
        ->and((string) file_get_contents($folder.'/backend.tf'))->toContain('tofu-state/01jexamplestateid000000000/terraform.tfstate');
    Process::assertRan(fn ($process): bool => str_contains($process->command, ' plan ') && str_contains($process->command, '-target=google_compute_instance.larakube'));
    Process::assertRan(fn ($process): bool => str_contains($process->command, ' apply ') && str_contains($process->command, 'resize.tfplan'));
});

test('refuses a plan that does more than change the size', function (array $change): void {
    fakeResizePlan($this->tofu, [$change]);

    $this->artisan('cloud:scale', resizeArgs($this))->assertExitCode(1);

    Process::assertDidntRun(fn ($process): bool => str_contains($process->command, ' apply '));
})->with([
    'rebuilds the server' => fn (): array => serverChange(['delete', 'create'], ['machine_type' => 'e2-medium']),
    'changes its firewall tags too' => fn (): array => serverChange(['update'], ['machine_type' => 'e2-medium', 'tags' => []]),
    'changes something else' => fn (): array => ['address' => 'google_compute_address.larakube', 'change' => ['actions' => ['update'], 'before' => [], 'after' => []]],
]);

test('a server that already has the size is left alone', function (): void {
    fakeResizePlan($this->tofu, [serverChange(['no-op'], [])]);

    $this->artisan('cloud:scale', resizeArgs($this))->assertExitCode(0);

    Process::assertDidntRun(fn ($process): bool => str_contains($process->command, ' apply '));
});

test('a resize that OpenTofu cannot finish is a failure', function (): void {
    fakeResizePlan($this->tofu, [serverChange(['update'], ['machine_type' => 'e2-medium'])], applyExit: 1);

    $this->artisan('cloud:scale', resizeArgs($this))->assertExitCode(1);
});

test('refuses a server the state does not hold, and a size that is not one', function (array $with): void {
    fakeResizePlan($this->tofu, []);

    $this->artisan('cloud:scale', resizeArgs($this, $with))->assertExitCode(1);

    Process::assertDidntRun(fn ($process): bool => str_contains($process->command, ' plan '));
})->with([
    'another server' => [['environment' => 'someone-else']],
    'not a size' => [['--size' => 'e2-medium"; x']],
    'another provider' => [['--provider' => 'do']],
]);
