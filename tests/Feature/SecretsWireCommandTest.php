<?php

use App\Commands\Secrets\SecretsWireCommand;
use App\Exceptions\MissingFlagException;
use App\Http\Integrations\OpenBao\Requests\DynamicNoBodyRequest;
use App\Http\Integrations\OpenBao\Requests\DynamicRequest;
use Illuminate\Support\Facades\Process;
use Laravel\Prompts\Prompt;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

Prompt::interactive(false);

afterEach(function (): void {
    MockClient::destroyGlobal();
});

/** Fakes a fully-synced ExternalSecret poll: refreshTime differs the instant after "before" is read. */
function fakeSyncedExternalSecret(): array
{
    return [
        '*].status}*' => Process::result(output: 'True'),
        '*].reason}*' => Process::result(output: 'SecretSynced'),
        '*refreshTime}*' => Process::sequence([
            Process::result(output: ''),
            Process::result(output: '2026-07-31T00:00:00Z'),
        ]),
    ];
}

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

test('secrets:wire --tool=zitadel registers a static role, wires the ExternalSecret, waits for sync, and restarts the deployment', function (): void {
    // fakeSyncedExternalSecret()'s patterns must come BEFORE the catch-all
    // '*' below — Process::fake() matches in array declaration order, and a
    // '*' listed first would swallow the more specific refreshTime/status/
    // reason patterns before they ever get a chance to match.
    Process::fake(array_merge(fakeSyncedExternalSecret(), [
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*get secret zitadel-secrets-sso-kube*' => Process::result(output: base64_encode('db-pw')),
        '*get deployment zitadel*' => Process::result(output: 'zitadel-sso-kube'),
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            openBaoRegistryRow(),
            ['tool' => 'zitadel', 'instance' => 'sso-kube', 'host' => 'sso.kube'],
        ]))),
        '*port-forward*' => Process::result(output: ''),
        '*apply -f *' => Process::result(output: 'applied'),
        '*rollout restart*' => Process::result(output: 'restarted'),
        '*' => Process::result(),
    ]));

    Saloon::fake([
        // databaseEngineMounted()
        MockResponse::make(['data' => ['database/' => ['type' => 'database']]]),
        // kubernetesAuthEnabled()
        MockResponse::make(['data' => ['kubernetes/' => ['type' => 'kubernetes']]]),
        // registerStaticRole() -> POST /v1/database/static-roles/zitadel_sso_kube
        MockResponse::make([]),
        // rotateStaticRole() -> POST /v1/database/rotate-role/zitadel_sso_kube
        MockResponse::make([]),
    ]);

    $this->artisan('secrets:wire local --tool=zitadel --force')
        ->assertExitCode(0)
        ->expectsOutputToContain("Zitadel (Identity Provider & SSO)'s DB password is now rotated by OpenBao every 168h");

    Saloon::assertSent(fn ($request) => $request instanceof DynamicRequest
        && str_contains($request->resolveEndpoint(), '/v1/database/static-roles/zitadel_sso_kube')
        && ($request->body()->get('username') ?? null) === 'zitadel_sso_kube'
        && ($request->body()->get('db_name') ?? null) === 'plex-postgres');

    Saloon::assertSent(fn ($request) => $request instanceof DynamicNoBodyRequest
        && str_contains($request->resolveEndpoint(), '/v1/database/rotate-role/zitadel_sso_kube'));

    Process::assertRan(fn ($process) => str_contains($process->command, 'apply -f'));
    Process::assertRan(fn ($process) => str_contains($process->command, 'externalsecret zitadel-secrets-sso-kube-db'));
    Process::assertRan(fn ($process) => str_contains($process->command, 'rollout restart deployment/zitadel-sso-kube'));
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

test('secrets:wire rejects a tool that is not installed', function (): void {
    openBaoRegistered();
    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*get deployment zitadel*' => Process::result(output: '', exitCode: 1),
        '*port-forward*' => Process::result(output: ''),
        '*' => Process::result(),
    ]);

    Saloon::fake([
        MockResponse::make(['data' => ['database/' => ['type' => 'database']]]),
        MockResponse::make(['data' => ['kubernetes/' => ['type' => 'kubernetes']]]),
    ]);

    $this->artisan('secrets:wire local --tool=zitadel --force')
        ->assertExitCode(1)
        ->expectsOutputToContain('is not installed');
});

test('secrets:wire --all wires every installed DB-rotatable tool and skips uninstalled ones', function (): void {
    // fakeSyncedExternalSecret()'s patterns must come BEFORE the catch-all
    // '*' below — Process::fake() matches in array declaration order, and a
    // '*' listed first would swallow the more specific refreshTime/status/
    // reason patterns before they ever get a chance to match.
    Process::fake(array_merge(fakeSyncedExternalSecret(), [
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*get secret zitadel-secrets-sso-kube*' => Process::result(output: base64_encode('db-pw')),
        '*get deployment zitadel*' => Process::result(output: 'zitadel-sso-kube'),
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            openBaoRegistryRow(),
            ['tool' => 'zitadel', 'instance' => 'sso-kube', 'host' => 'sso.kube'],
        ]))),
        '*get deployment *' => Process::result(output: '', exitCode: 1),
        '*port-forward*' => Process::result(output: ''),
        '*apply -f *' => Process::result(output: 'applied'),
        '*rollout restart*' => Process::result(output: 'restarted'),
        '*' => Process::result(),
    ]));

    Saloon::fake([
        MockResponse::make(['data' => ['database/' => ['type' => 'database']]]),
        MockResponse::make(['data' => ['kubernetes/' => ['type' => 'kubernetes']]]),
        MockResponse::make([]),
        MockResponse::make([]),
    ]);

    $this->artisan('secrets:wire local --all --force')
        ->assertExitCode(0)
        ->expectsOutputToContain("Zitadel (Identity Provider & SSO)'s DB password is now rotated by OpenBao every 168h");

    Process::assertRan(fn ($process) => str_contains($process->command, 'rollout restart deployment/zitadel-sso-kube'));
    Process::assertNotRan(fn ($process) => str_contains($process->command, 'rollout restart deployment/openbao'));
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

    Saloon::assertNotSent(fn ($request) => str_contains($request->resolveEndpoint(), '/v1/database/static-roles/drive'));
});

test('secrets:wire requires --tool or --all when it cannot prompt', function (): void {
    openBaoRegistered();
    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*get deployment zitadel*' => Process::result(output: 'zitadel'),
        '*get deployment *' => Process::result(output: '', exitCode: 1),
        '*port-forward*' => Process::result(output: ''),
        '*' => Process::result(),
    ]);

    Saloon::fake([
        MockResponse::make(['data' => ['database/' => ['type' => 'database']]]),
        MockResponse::make(['data' => ['kubernetes/' => ['type' => 'kubernetes']]]),
    ]);

    $this->artisan('secrets:wire local --no-interaction')->run();
})->throws(MissingFlagException::class, 'Missing required --tool');

test('secrets:wire --tool=zitadel registers a static role for zitadel and restarts zitadel deployment', function (): void {
    Tests\Support\FakeToolRegistry::install([
        ['tool' => 'openbao', 'instance' => 'secrets-example-com', 'host' => 'secrets.example.com'],
    ]);
    Process::fake(array_merge(fakeSyncedExternalSecret(), [
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*get secret sso-secrets*' => Process::result(output: base64_encode('store-pw')),
        '*get deployment zitadel*' => Process::result(output: 'zitadel'),
        '*port-forward*' => Process::result(output: ''),
        '*apply -f *' => Process::result(output: 'applied'),
        '*rollout restart*' => Process::result(output: 'restarted'),
        '*' => Process::result(),
    ]));

    Saloon::fake([
        MockResponse::make(['data' => ['database/' => ['type' => 'database']]]),
        MockResponse::make(['data' => ['kubernetes/' => ['type' => 'kubernetes']]]),
        MockResponse::make([]),
        MockResponse::make([]),
    ]);

    $this->artisan('secrets:wire local --tool=zitadel --force')
        ->assertExitCode(0)
        ->expectsOutputToContain("Zitadel (Identity Provider & SSO)'s DB password is now rotated by OpenBao every 168h");

    Saloon::assertSent(fn ($request) => $request instanceof DynamicRequest
        && str_contains($request->resolveEndpoint(), '/v1/database/static-roles/zitadel')
        && ($request->body()->get('username') ?? null) === 'zitadel'
        && ($request->body()->get('db_name') ?? null) === 'plex-postgres');

    Saloon::assertSent(fn ($request) => $request instanceof DynamicNoBodyRequest
        && str_contains($request->resolveEndpoint(), '/v1/database/rotate-role/zitadel'));

    Process::assertRan(fn ($process) => str_contains($process->command, 'apply -f'));
    Process::assertRan(fn ($process) => str_contains($process->command, 'externalsecret sso-secrets-db'));
    Process::assertRan(fn ($process) => str_contains($process->command, 'rollout restart deployment/zitadel'));
});

test('secrets:wire --tool=zitadel does not restart the deployment when the forced rotation fails', function (): void {
    Tests\Support\FakeToolRegistry::install([
        ['tool' => 'openbao', 'instance' => 'secrets-example-com', 'host' => 'secrets.example.com'],
    ]);
    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*get secret sso-secrets*' => Process::result(output: base64_encode('store-pw')),
        '*get deployment zitadel*' => Process::result(output: 'zitadel'),
        '*port-forward*' => Process::result(output: ''),
        '*' => Process::result(),
    ]);

    Saloon::fake([
        MockResponse::make(['data' => ['database/' => ['type' => 'database']]]),
        MockResponse::make(['data' => ['kubernetes/' => ['type' => 'kubernetes']]]),
        // registerStaticRole() succeeds...
        MockResponse::make([]),
        // ...but the forced rotate-role call fails.
        MockResponse::make([], 500),
    ]);

    $this->artisan('secrets:wire local --tool=zitadel --force')
        ->assertExitCode(1)
        ->expectsOutputToContain("Could not confirm Zitadel (Identity Provider & SSO)'s static role password with OpenBao.");

    Process::assertNotRan(fn ($process) => str_contains($process->command, 'apply -f'));
    Process::assertNotRan(fn ($process) => str_contains($process->command, 'rollout restart'));
});

test('secrets:wire supports zitadel', function (): void {
    openBaoRegistered();
    foreach (['zitadel' => 'sso-secrets'] as $toolSlug => $secretName) {
        expect(App\Enums\ClusterTool::from($toolSlug)->dbSecretRef())->not->toBeNull();
    }
});
