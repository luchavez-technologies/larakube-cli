<?php

use App\Commands\Secrets\SecretsWireCommand;
use Illuminate\Support\Facades\Process;
use Laravel\Prompts\Prompt;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

Prompt::interactive(false);

afterEach(function (): void {
    MockClient::destroyGlobal();
});

test('secrets:wire fails when OpenBao is not deployed', function (): void {
    openBaoRegistered();
    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: '', exitCode: 1),
        '*' => Process::result(),
    ]);

    $this->artisan('secrets:wire local --tool=zitadel --force')
        ->assertExitCode(1)
        ->expectsOutputToContain('OpenBao is not deployed.');
});

test('secrets:wire fails when the database engine is not mounted', function (): void {
    openBaoRegistered();
    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*port-forward*' => Process::result(output: ''),
        '*' => Process::result(),
    ]);

    Saloon::fake([
        MockResponse::make(['data' => ['secret/' => ['type' => 'kv']]]),
    ]);

    $this->artisan('secrets:wire local --tool=zitadel --force')
        ->assertExitCode(1)
        ->expectsOutputToContain('database secrets engine is not mounted');
});

test('secrets:wire fails when Vault Kubernetes auth is not configured', function (): void {
    openBaoRegistered();
    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*port-forward*' => Process::result(output: ''),
        '*' => Process::result(),
    ]);

    Saloon::fake([
        // databaseEngineMounted()
        MockResponse::make(['data' => ['database/' => ['type' => 'database']]]),
        // kubernetesAuthEnabled() -> no kubernetes/ key
        MockResponse::make(['data' => ['token/' => ['type' => 'token']]]),
    ]);

    $this->artisan('secrets:wire local --tool=zitadel --force')
        ->assertExitCode(1)
        ->expectsOutputToContain('Vault Kubernetes auth is not configured');
});

test('waitForExternalSecretSynced requires status=True, reason=SecretSynced, AND a fresh refreshTime', function (): void {
    openBaoRegistered();
    $command = new class extends SecretsWireCommand
    {
        public function wait(string $kubectl, string $ns, string $name, ?string $before, int $timeout): bool
        {
            return $this->waitForExternalSecretSynced($kubectl, $ns, $name, $before, $timeout);
        }
    };

    // Never reports Ready — simulates a stuck/failing sync. 2s timeout keeps this fast.
    Process::fake([
        '*].status}*' => Process::result(output: 'False'),
        '*].reason}*' => Process::result(output: 'SecretSyncedError'),
        '*refreshTime}*' => Process::result(output: ''),
        '*' => Process::result(),
    ]);
    expect($command->wait('kubectl', 'larakube-shared', 'x-db', null, 2))->toBeFalse();

    // Ready, but refreshTime is IDENTICAL to before — a stale status left
    // over from a prior sync of the OLD password, not proof of a fresh one.
    Process::fake([
        '*].status}*' => Process::result(output: 'True'),
        '*].reason}*' => Process::result(output: 'SecretSynced'),
        '*refreshTime}*' => Process::result(output: '2026-07-30T22:40:49Z'),
        '*' => Process::result(),
    ]);
    expect($command->wait('kubectl', 'larakube-shared', 'x-db', '2026-07-30T22:40:49Z', 2))->toBeFalse();

    // Ready AND refreshTime has moved on from "before" — genuinely fresh.
    Process::fake([
        '*].status}*' => Process::result(output: 'True'),
        '*].reason}*' => Process::result(output: 'SecretSynced'),
        '*refreshTime}*' => Process::result(output: '2026-07-30T22:45:49Z'),
        '*' => Process::result(),
    ]);
    expect($command->wait('kubectl', 'larakube-shared', 'x-db', '2026-07-30T22:40:49Z', 2))->toBeTrue();
});

test('secrets:wire rejects Drive (oCIS has no Commons database password to rotate)', function (): void {
    openBaoRegistered();
    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*get deployment drive-ocis*' => Process::result(output: 'drive-ocis'),
        '*get secret bulwark-secrets*' => Process::result(output: '', exitCode: 1),
        '*port-forward*' => Process::result(output: ''),
        '*' => Process::result(),
    ]);

    Saloon::fake([
        MockResponse::make(['data' => ['database/' => ['type' => 'database']]]),
        MockResponse::make(['data' => ['kubernetes/' => ['type' => 'kubernetes']]]),
    ]);

    $this->artisan('secrets:wire local --tool=bulwark --force')
        ->assertExitCode(1)
        ->expectsOutputToContain("'bulwark' does not have a Commons database password OpenBao can rotate.");

    Saloon::assertNotSent(fn ($request) => str_contains($request->resolveEndpoint(), '/database/static-roles/drive'));
});
