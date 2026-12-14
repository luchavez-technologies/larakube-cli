<?php

use Illuminate\Support\Facades\Process;
use Laravel\Prompts\Prompt;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

Prompt::interactive(false);

afterEach(function (): void {
    MockClient::destroyGlobal();
});

function fakeSyncedRotateExternalSecret(): array
{
    return [
        '*].status}*' => Process::result(output: 'True'),
        '*].reason}*' => Process::result(output: 'SecretSynced'),
        '*refreshTime}*' => Process::sequence([
            Process::result(output: ''),
            Process::result(output: '2026-08-12T00:00:00Z'),
        ]),
    ];
}

test('secrets:rotate fails when OpenBao is not deployed', function (): void {
    openBaoRegistered();
    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: '', exitCode: 1),
        '*' => Process::result(),
    ]);

    $this->artisan('secrets:rotate local --tool=zitadel --force')
        ->assertExitCode(1)
        ->expectsOutputToContain('OpenBao is not deployed.');
});

test('secrets:rotate fails when the database engine is not mounted', function (): void {
    openBaoRegistered();
    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*port-forward*' => Process::result(output: ''),
        '*' => Process::result(),
    ]);

    Saloon::fake([MockResponse::make(['data' => ['secret/' => ['type' => 'kv']]])]);

    $this->artisan('secrets:rotate local --tool=zitadel --force')
        ->assertExitCode(1)
        ->expectsOutputToContain('database secrets engine is not mounted');
});

test('secrets:rotate rotates an OpenBao-wired tool immediately', function (): void {
    openBaoRegistered();
    Process::fake(array_merge(fakeSyncedRotateExternalSecret(), [
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*get deployment*' => Process::result(output: 'zitadel'),
        '*port-forward*' => Process::result(output: ''),
        '*annotate externalsecret*' => Process::result(output: 'annotated'),
        '*rollout restart*' => Process::result(output: 'restarted'),
        '*' => Process::result(),
    ]));

    Saloon::fake([
        // databaseEngineMounted()
        MockResponse::make(['data' => ['database/' => ['type' => 'database']]]),
        // staticRoleExists('zitadel') -> GET /v1/database/static-roles/zitadel
        MockResponse::make(['data' => ['username' => 'zitadel']]),
        // rotateStaticRole('zitadel') -> POST /v1/database/rotate-role/zitadel
        MockResponse::make([]),
    ]);

    $this->artisan('secrets:rotate local --tool=zitadel --force')
        ->assertExitCode(0);

    Saloon::assertSent(fn ($request) => str_contains($request->resolveEndpoint(), '/v1/database/rotate-role/zitadel'));
});

test('secrets:rotate --tool=X with no --domain never resolves the instance against an unrelated SECRETS registry entry', function (): void {
    Process::fake(array_merge(fakeSyncedRotateExternalSecret(), [
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode(json_encode([
            openBaoRegistryRow(),
            ['tool' => 'openbao', 'host' => 'secrets.example.com', 'instance' => 'secrets-own-instance'],
        ]))),
        '*get deployment zitadel -n*' => Process::result(output: 'zitadel'),
        '*get deployment zitadel-*' => Process::result(output: '', exitCode: 1),
        '*port-forward*' => Process::result(output: ''),
        '*annotate externalsecret*' => Process::result(output: 'annotated'),
        '*rollout restart*' => Process::result(output: 'restarted'),
        '*' => Process::result(),
    ]));

    Saloon::fake([
        MockResponse::make(['data' => ['database/' => ['type' => 'database']]]),
        // staticRoleExists('zitadel') — the BARE name, proving no instance
        // suffix leaked in from SECRETS' unrelated registry entry.
        MockResponse::make(['data' => ['username' => 'zitadel']]),
        MockResponse::make([]),
    ]);

    $this->artisan('secrets:rotate local --tool=zitadel --force')
        ->assertExitCode(0);

    Saloon::assertSent(fn ($request) => str_contains($request->resolveEndpoint(), '/v1/database/static-roles/zitadel')
        && ! str_contains($request->resolveEndpoint(), 'secrets-own-instance'));
});

test('secrets:rotate rejects an un-wired tool', function (): void {
    openBaoRegistered();
    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*get deployment*' => Process::result(output: 'zitadel'),
        '*port-forward*' => Process::result(output: ''),
        '*' => Process::result(),
    ]);

    Saloon::fake([
        // databaseEngineMounted()
        MockResponse::make(['data' => ['database/' => ['type' => 'database']]]),
        // staticRoleExists('zitadel') -> GET /v1/database/static-roles/zitadel (404)
        MockResponse::make([], 404),
        // staticRoleExists('tenant-zitadel') -> GET /v1/database/static-roles/tenant-zitadel (404)
        MockResponse::make([], 404),
    ]);

    $this->artisan('secrets:rotate local --tool=zitadel --force')
        ->assertExitCode(1);
});
