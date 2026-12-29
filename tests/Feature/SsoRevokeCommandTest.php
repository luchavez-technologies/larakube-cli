<?php

use App\Http\Integrations\Zitadel\Requests\DeleteUserGrantRequest;
use App\Http\Integrations\Zitadel\Requests\SearchProjectRolesRequest;
use App\Http\Integrations\Zitadel\Requests\SearchProjectsRequest;
use App\Http\Integrations\Zitadel\Requests\SearchUserGrantsRequest;
use App\Http\Integrations\Zitadel\Requests\SearchUsersRequest;
use App\Http\Integrations\Zitadel\Requests\UpdateUserGrantRequest;
use Illuminate\Support\Facades\Process;
use Laravel\Prompts\Key;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

// Zitadel is an installed sign-on app: its spec ConfigMap answers before any other fake.
beforeEach(function (): void {
    fakeSsoSpec();
});

afterEach(function (): void {
    MockClient::destroyGlobal();
});

test('sso:revoke is registered', function (): void {
    ssoRegistered();
    $this->artisan('list --no-interaction')
        ->assertExitCode(0)
        ->expectsOutputToContain('sso:revoke');
});

test('sso:revoke rejects an explicit role no tool defines', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
    ]);

    Saloon::fake([
        SearchProjectsRequest::class => MockResponse::make(['result' => [['id' => 'proj-1']]]),
        SearchUsersRequest::class => MockResponse::make(['result' => [['userId' => 'uid-1']]]),
    ]);

    $this->artisan('sso:revoke', ['--role' => 'not-a-real-role', '--email' => 'james@luchtech.dev', '--force' => true, '--no-interaction' => true])
        ->assertExitCode(1)
        ->expectsOutputToContain("isn't a role any wired tool defines");
});

test('sso:revoke declines to act without --force under non-interactive confirmation', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
    ]);

    Saloon::fake([
        SearchProjectsRequest::class => MockResponse::make(['result' => [['id' => 'proj-1']]]),
        SearchUsersRequest::class => MockResponse::make(['result' => [['userId' => 'uid-1']]]),
    ]);

    $this->artisan('sso:revoke', ['--role' => 'openbao-admin', '--email' => 'james@luchtech.dev', '--no-interaction' => true])
        ->expectsConfirmation('Revoke [openbao-admin] from james@luchtech.dev?', 'no')
        ->assertExitCode(0)
        ->expectsOutputToContain('Cancelled');

    Saloon::assertNotSent(SearchUserGrantsRequest::class);
});

test('sso:revoke --role skips the discovery picker entirely, resolving the owning tool automatically', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
    ]);

    $grantSearchCallCount = 0;
    Saloon::fake([
        SearchProjectsRequest::class => MockResponse::make(['result' => [['id' => 'proj-1']]]),
        SearchUsersRequest::class => MockResponse::make(['result' => [['userId' => 'uid-1']]]),
        SearchUserGrantsRequest::class => function () use (&$grantSearchCallCount) {
            $grantSearchCallCount++;

            return $grantSearchCallCount === 1
                ? MockResponse::make(['result' => [['id' => 'grant-1', 'roleKeys' => ['openbao-admin', 'openbao-operator']]]])
                : MockResponse::make(['result' => [['id' => 'grant-1', 'roleKeys' => ['openbao-admin']]]]);
        },
        UpdateUserGrantRequest::class => MockResponse::make([]),
    ]);

    // No --tool at all — the owning tool is derived from the role key itself.
    $this->artisan('sso:revoke', ['--role' => 'openbao-operator', '--email' => 'james@luchtech.dev', '--force' => true, '--no-interaction' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('Revoked [openbao-operator] from james@luchtech.dev')
        ->expectsOutputToContain('openbao-admin');

    Saloon::assertNotSent(SearchProjectRolesRequest::class);
});

test('sso:revoke --role resolves a dynamic secrets:grant-issued per-app role key too, with no --tool needed', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
    ]);

    $grantSearchCallCount = 0;
    Saloon::fake([
        SearchProjectsRequest::class => MockResponse::make(['result' => [['id' => 'proj-1']]]),
        SearchUsersRequest::class => MockResponse::make(['result' => [['userId' => 'uid-1']]]),
        SearchUserGrantsRequest::class => function () use (&$grantSearchCallCount) {
            $grantSearchCallCount++;

            return $grantSearchCallCount === 1
                ? MockResponse::make(['result' => [['id' => 'grant-1', 'roleKeys' => ['secrets-my-app-local-developer']]]])
                : MockResponse::make(['result' => [['id' => 'grant-1', 'roleKeys' => []]]]);
        },
        DeleteUserGrantRequest::class => MockResponse::make([]),
    ]);

    // secrets:grant mints role keys like "secrets-my-app-local-developer"
    // dynamically — sso:revoke must still resolve which project it lives on
    // (the RBAC project, same as the fixed openbao-* tiers) from the key
    // alone, closing the incident-sweep blind spot a separate revoke system
    // would otherwise create.
    $this->artisan('sso:revoke', ['--role' => 'secrets-my-app-local-developer', '--email' => 'james@luchtech.dev', '--force' => true, '--no-interaction' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('Revoked [secrets-my-app-local-developer] from james@luchtech.dev');

    Saloon::assertNotSent(SearchProjectRolesRequest::class);
});

test('sso:revoke reports nothing to do when the user holds no role-gated access', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
    ]);

    Saloon::fake([
        SearchProjectsRequest::class => MockResponse::make(['result' => [['id' => 'proj-1']]]),
        SearchUsersRequest::class => MockResponse::make(['result' => [['userId' => 'uid-1']]]),
        SearchUserGrantsRequest::class => MockResponse::make(['result' => []]),
    ]);

    // No --role given → discovery path, but there's nothing to discover.
    $this->artisan('sso:revoke', ['--email' => 'james@luchtech.dev', '--no-interaction' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('holds no role-gated access');
});

test('sso:revoke\'s discovery sweep checks every RBAC-gated tool\'s OWN project, not two fixed ones', function (): void {
    $netbirdSpec = <<<'YAML'
schema: 1
name: NetBird
slug: netbird
version: 0.36.0
category: networking
description: Zero-Trust VPN
namespace: larakube-shared
images:
  netbird:
    repository: netbirdio/management
    tag: 0.36.0
components:
  - name: netbird
    resources:
      requests: { cpu: 50m, memory: 128Mi }
provides:
  vpn: {}
wiring:
  oidc:
    redirect_path: /oauth2/callback
    rbac_roles:
      netbird-user: Can join the VPN via SSO
manifests:
  - file: manifests/netbird.yaml
YAML;

    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ssoRegistryRow(),
            ['tool' => 'netbird', 'source' => 'data', 'instance' => 'vpn-example-com', 'host' => 'vpn.example.com', 'namespace' => 'larakube-shared', 'spec_configmap' => 'netbird-app-spec-vpn-example-com'],
        ]))),
        '*get configmap/netbird-app-spec-vpn-example-com*' => Process::result(output: json_encode(['data' => ['spec.yaml' => $netbirdSpec]])),
    ]);

    $searchedNames = [];
    Saloon::fake([
        SearchUsersRequest::class => MockResponse::make(['result' => [['userId' => 'uid-1']]]),
        SearchProjectsRequest::class => function ($pendingRequest) use (&$searchedNames) {
            $name = $pendingRequest->getRequest()->body()->get('queries')[0]['nameQuery']['name'] ?? '';
            $searchedNames[] = $name;

            return MockResponse::make(['result' => [['id' => 'proj-'.md5($name)]]]);
        },
        SearchUserGrantsRequest::class => function ($pendingRequest) {
            $queries = $pendingRequest->getRequest()->body()->get('queries');
            $projectId = $queries[1]['projectIdQuery']['projectId'] ?? '';

            // Only NetBird's own project actually holds a grant for this user —
            // every other project (including the shared one) is empty. If
            // the sweep skipped NetBird's project, this role would never
            // surface at all.
            return MockResponse::make(['result' => $projectId === 'proj-'.md5('netbird-vpn-example-com')
                ? [['id' => 'grant-netbird', 'roleKeys' => ['netbird-user']]]
                : []]);
        },
    ]);

    $this->artisan('sso:revoke', ['--email' => 'jamescarloluchavez@gmail.com', '--no-interaction' => true])
        ->expectsChoice(
            "jamescarloluchavez@gmail.com's current access — select what to revoke",
            [],
            ['netbird-user' => 'NetBird (vpn.example.com) — Can join the VPN via SSO'],
        )
        ->assertExitCode(0);

    // Confirms the sweep actually reached both built-in and data-app RBAC-gated projects.
    expect($searchedNames)->toContain('openbao')
        ->and($searchedNames)->toContain('netbird-vpn-example-com')
        ->and($searchedNames)->toContain('LaraKube Shared Tools');
});

test('sso:revoke\'s discovery picker defaults to an empty selection under non-interactive mode — no accidental full wipe', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
    ]);

    Saloon::fake([
        SearchProjectsRequest::class => MockResponse::make(['result' => [['id' => 'proj-1']]]),
        SearchUsersRequest::class => MockResponse::make(['result' => [['userId' => 'uid-1']]]),
        SearchUserGrantsRequest::class => MockResponse::make(['result' => [
            ['id' => 'grant-1', 'roleKeys' => ['openbao-admin', 'openbao-operator']],
        ]]),
    ]);

    // --force bypasses the SEPARATE confirm() gate deliberately, so this
    // isolates multiselect's own default — without --force, confirm()
    // alone would already block a wipe regardless of what multiselect
    // defaulted to, which would leave this test unable to tell the two
    // safety nets apart (confirmed by mutation-testing this exact case).
    $this->artisan('sso:revoke', ['--email' => 'james@luchtech.dev', '--force' => true, '--no-interaction' => true])
        ->expectsChoice(
            "james@luchtech.dev's current access — select what to revoke",
            [],
            [
                'openbao-admin' => 'OpenBao (Secrets & Encryption) — Full read/write on all secrets and Commons database credentials',
                'openbao-operator' => 'OpenBao (Secrets & Encryption) — Read-only on production secrets and static database roles',
            ],
        )
        ->assertExitCode(0);

    Saloon::assertNotSent(fn ($request) => ($request instanceof UpdateUserGrantRequest || $request instanceof DeleteUserGrantRequest));
});
