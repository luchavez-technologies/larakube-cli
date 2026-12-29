<?php

use App\Enums\ClusterTool;
use App\Http\Integrations\Zitadel\Requests\CreateProjectRequest;
use App\Http\Integrations\Zitadel\Requests\CreateUserGrantRequest;
use App\Http\Integrations\Zitadel\Requests\CreateUserRequest;
use App\Http\Integrations\Zitadel\Requests\SearchProjectRolesRequest;
use App\Http\Integrations\Zitadel\Requests\SearchProjectsRequest;
use App\Http\Integrations\Zitadel\Requests\SearchUserGrantsRequest;
use App\Http\Integrations\Zitadel\Requests\SearchUsersRequest;
use App\Http\Integrations\Zitadel\Requests\UpdateUserGrantRequest;
use Illuminate\Support\Facades\Process;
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

test('sso:grant is registered', function (): void {
    ssoRegistered();
    $this->artisan('list --no-interaction')
        ->assertExitCode(0)
        ->expectsOutputToContain('sso:grant');
});

test('sso:grant rejects a tool with no role-gated access', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
    ]);

    Saloon::fake([
        SearchProjectsRequest::class => MockResponse::make(['result' => [['id' => 'proj-1']]]),
    ]);

    // zitadel has no rbacRoles() — genuinely open,
    // unlike openbao.
    $this->artisan('sso:grant', ['--tool' => 'zitadel', '--role' => 'whatever', '--email' => 'james@luchtech.dev', '--no-interaction' => true])
        ->assertExitCode(1)
        ->expectsOutputToContain('has no role-gated access to grant');
});

test('sso:grant --domain= resolves the exact named instance\'s project', function (): void {
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*get secret larakube-tools-registry*' => Process::result(
            output: base64_encode((string) json_encode([
                ssoRegistryRow(),
                ['tool' => 'openbao', 'instance' => 'monitor-luchtech-dev', 'installedAt' => '2026-08-01T00:00:00+00:00', 'host' => 'monitor.luchtech.dev'],
                ['tool' => 'openbao', 'instance' => 'reports-example-com', 'installedAt' => '2026-08-02T00:00:00+00:00', 'host' => 'reports.example.com'],
            ])),
        ),
    ]);

    Saloon::fake([
        SearchUsersRequest::class => MockResponse::make(['result' => [['userId' => 'uid-1']]]),
        SearchProjectsRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRequest::class => MockResponse::make(['id' => 'proj-blog-instance']),
        SearchUserGrantsRequest::class => MockResponse::make(['result' => [['id' => 'grant-1', 'roleKeys' => ['openbao-admin']]]]),
        CreateUserGrantRequest::class => MockResponse::make([]),
    ]);

    $this->artisan('sso:grant', ['--tool' => 'openbao', '--domain' => 'reports.example.com', '--role' => 'openbao-admin', '--email' => 'james@luchtech.dev', '--no-interaction' => true])
        ->assertExitCode(0);

    Saloon::assertSent(fn ($request) => $request instanceof CreateProjectRequest
        && $request->body()->get('name') === 'openbao-reports-example-com');
});

test('sso:grant rejects an unknown tool', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
    ]);

    Saloon::fake([
        SearchProjectsRequest::class => MockResponse::make(['result' => [['id' => 'proj-1']]]),
    ]);

    $this->artisan('sso:grant', ['--tool' => 'not-a-real-tool', '--no-interaction' => true])
        ->assertExitCode(1)
        ->expectsOutputToContain("Unknown tool 'not-a-real-tool'");
});

test('sso:grant\'s picker offers every role-bearing tool without a live-role probe', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
    ]);

    $grantSearchCallCount = 0;
    Saloon::fake([
        SearchUsersRequest::class => MockResponse::make(['result' => [['userId' => 'uid-1']]]),
        SearchProjectsRequest::class => MockResponse::make(['result' => [['id' => 'openbao-proj-1']]]),
        SearchUserGrantsRequest::class => function () use (&$grantSearchCallCount) {
            $grantSearchCallCount++;

            return $grantSearchCallCount === 1
                ? MockResponse::make(['result' => []])
                : MockResponse::make(['result' => [['id' => 'grant-1', 'roleKeys' => ['openbao-admin']]]]);
        },
        CreateUserGrantRequest::class => MockResponse::make([]),
    ]);

    $expectedTools = [];
    foreach (array_filter(ClusterTool::cases(), fn (ClusterTool $t) => $t->rbacRoles() !== []) as $t) {
        $expectedTools[$t->value] = $t->getLabel();
    }

    // No --tool: the picker resolves OpenBao from the enum's role schema — the grant
    // succeeds even though Zitadel here knows nothing about any roles yet.
    $this->artisan('sso:grant', ['--role' => 'openbao-admin', '--email' => 'admin@luchtech.dev', '--no-interaction' => true])
        ->expectsChoice('Which tool?', 'openbao', $expectedTools)
        ->assertExitCode(0)
        ->expectsOutputToContain("Granted 'openbao-admin' to admin@luchtech.dev");

    // The grant targets the tool's own project (found by name, requiresRbacGating()
    // resolves it — no sso-app secret read) — and the picker never
    // consulted the live role lists at all.
    Saloon::assertSent(fn ($request) => $request instanceof CreateUserGrantRequest
        && $request->body()->get('projectId') === 'openbao-proj-1'
        && $request->body()->get('roleKeys') === ['openbao-admin']);
    Saloon::assertNotSent(SearchProjectRolesRequest::class);
});

test('sso:grant rejects a role the tool does not define', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
    ]);

    Saloon::fake([
        SearchProjectsRequest::class => MockResponse::make(['result' => [['id' => 'proj-1']]]),
    ]);

    $this->artisan('sso:grant', ['--tool' => 'openbao', '--role' => 'openbao-superuser', '--email' => 'james@luchtech.dev', '--no-interaction' => true])
        ->assertExitCode(1)
        ->expectsOutputToContain("isn't a role");
});

test('sso:grant errors when Zitadel is not installed', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: ''),
    ]);

    $this->artisan('sso:grant', ['--tool' => 'openbao', '--role' => 'openbao-admin', '--email' => 'james@luchtech.dev', '--no-interaction' => true])
        ->assertExitCode(1)
        ->expectsOutputToContain('Zitadel is not installed');
});

test('sso:grant errors when Zitadel user cannot be resolved or created', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
    ]);

    Saloon::fake([
        SearchProjectsRequest::class => MockResponse::make(['result' => [['id' => 'proj-1']]]),
        SearchUsersRequest::class => MockResponse::make(['result' => []]),
        CreateUserRequest::class => MockResponse::make([], 500),
    ]);

    $this->artisan('sso:grant', ['--tool' => 'openbao', '--role' => 'openbao-admin', '--email' => 'ghost@luchtech.dev', '--no-interaction' => true])
        ->assertExitCode(1)
        ->expectsOutputToContain('Failed to resolve or create Zitadel user');
});

test('sso:grant creates a fresh UserGrant when the user holds none on the RBAC project yet', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
    ]);

    $grantSearchCallCount = 0;
    Saloon::fake([
        SearchUsersRequest::class => MockResponse::make(['result' => [['userId' => 'uid-1']]]),
        SearchProjectsRequest::class => MockResponse::make(['result' => [['id' => 'proj-1']]]),
        SearchUserGrantsRequest::class => function () use (&$grantSearchCallCount) {
            $grantSearchCallCount++;

            // no existing grant (call 1) → create path, then the
            // post-write readback (call 2).
            return $grantSearchCallCount === 1
                ? MockResponse::make(['result' => []])
                : MockResponse::make(['result' => [['id' => 'grant-1', 'roleKeys' => ['openbao-admin']]]]);
        },
        CreateUserGrantRequest::class => MockResponse::make([]),
    ]);

    $this->artisan('sso:grant', ['--tool' => 'openbao', '--role' => 'openbao-admin', '--email' => 'james@luchtech.dev', '--no-interaction' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain("Granted 'openbao-admin' to james@luchtech.dev")
        ->expectsOutputToContain('openbao-admin');

    Saloon::assertSent(fn ($request) => $request instanceof CreateUserGrantRequest
        && $request->body()->get('roleKeys') === ['openbao-admin']);
});

test('sso:grant merges a new role into an existing UserGrant instead of clobbering it', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
    ]);

    $grantSearchCallCount = 0;
    Saloon::fake([
        SearchUsersRequest::class => MockResponse::make(['result' => [['userId' => 'uid-1']]]),
        SearchProjectsRequest::class => MockResponse::make(['result' => [['id' => 'proj-1']]]),
        SearchUserGrantsRequest::class => function () use (&$grantSearchCallCount) {
            $grantSearchCallCount++;

            return $grantSearchCallCount === 1
                ? MockResponse::make(['result' => [['id' => 'grant-1', 'roleKeys' => ['openbao-admin']]]])
                : MockResponse::make(['result' => [['id' => 'grant-1', 'roleKeys' => ['openbao-admin', 'openbao-operator']]]]);
        },
        UpdateUserGrantRequest::class => MockResponse::make([]),
    ]);

    $this->artisan('sso:grant', ['--tool' => 'openbao', '--role' => 'openbao-operator', '--email' => 'james@luchtech.dev', '--no-interaction' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain("Granted 'openbao-operator' to james@luchtech.dev");

    Saloon::assertSent(fn ($request) => $request instanceof UpdateUserGrantRequest
        && $request->body()->get('roleKeys') === ['openbao-admin', 'openbao-operator']);
});

test('sso:grant grants a role on the tool\'s own project, found by name', function (): void {
    ssoRegistered();
    // requiresRbacGating() is checked first in resolveSsoProject(), so a
    // role-gated tool's grant resolves via zitadelEnsureProject(rbacProjectName())
    // (search-or-create by name), never a cached project-id from a secret.
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
    ]);

    $grantSearchCallCount = 0;
    Saloon::fake([
        SearchUsersRequest::class => MockResponse::make(['result' => [['userId' => 'uid-1']]]),
        SearchProjectsRequest::class => MockResponse::make(['result' => [['id' => 'openbao-proj-1']]]),
        SearchUserGrantsRequest::class => function () use (&$grantSearchCallCount) {
            $grantSearchCallCount++;

            return $grantSearchCallCount === 1
                ? MockResponse::make(['result' => []])
                : MockResponse::make(['result' => [['id' => 'grant-1', 'roleKeys' => ['openbao-admin']]]]);
        },
        CreateUserGrantRequest::class => MockResponse::make([]),
    ]);

    $this->artisan('sso:grant', ['--tool' => 'openbao', '--role' => 'openbao-admin', '--email' => 'admin@luchtech.dev', '--no-interaction' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain("Granted 'openbao-admin' to admin@luchtech.dev")
        ->expectsOutputToContain('openbao');

    Saloon::assertSent(fn ($request) => $request instanceof SearchProjectsRequest
        && $request->body()->get('queries')[0]['nameQuery']['name'] === 'openbao');
    Saloon::assertSent(fn ($request) => $request instanceof CreateUserGrantRequest
        && $request->body()->get('projectId') === 'openbao-proj-1'
        && $request->body()->get('roleKeys') === ['openbao-admin']);
});

test('sso:grant creates the tool\'s own project when none exists yet', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
    ]);

    $grantSearchCallCount = 0;
    Saloon::fake([
        SearchUsersRequest::class => MockResponse::make(['result' => [['userId' => 'uid-1']]]),
        SearchProjectsRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRequest::class => MockResponse::make(['id' => 'openbao-proj-1']),
        SearchUserGrantsRequest::class => function () use (&$grantSearchCallCount) {
            $grantSearchCallCount++;

            return $grantSearchCallCount === 1
                ? MockResponse::make(['result' => []])
                : MockResponse::make(['result' => [['id' => 'grant-1', 'roleKeys' => ['openbao-admin']]]]);
        },
        CreateUserGrantRequest::class => MockResponse::make([]),
    ]);

    $this->artisan('sso:grant', ['--tool' => 'openbao', '--role' => 'openbao-admin', '--email' => 'admin@luchtech.dev', '--no-interaction' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain("Granted 'openbao-admin' to admin@luchtech.dev");

    // The fallback created the tool's own project by name before granting —

    // not the shared LaraKube Shared Tools project.
    Saloon::assertSent(fn ($request) => $request instanceof CreateProjectRequest
        && $request->body()->get('name') === 'openbao');
});
