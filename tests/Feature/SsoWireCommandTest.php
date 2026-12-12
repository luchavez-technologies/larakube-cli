<?php

use App\Data\GlobalConfigData;
use App\Enums\ClusterTool;
use App\Http\Integrations\Netbird\Requests\CreateIdentityProviderRequest;
use App\Http\Integrations\Netbird\Requests\ListAccountsRequest;
use App\Http\Integrations\Netbird\Requests\ListIdentityProvidersRequest;
use App\Http\Integrations\Netbird\Requests\UpdateIdentityProviderRequest;
use App\Http\Integrations\OpenBao\Requests\DynamicNoBodyRequest;
use App\Http\Integrations\OpenBao\Requests\DynamicRequest;
use App\Http\Integrations\Zitadel\Requests\CreateActionRequest;
use App\Http\Integrations\Zitadel\Requests\CreateOidcAppRequest;
use App\Http\Integrations\Zitadel\Requests\CreateProjectRequest;
use App\Http\Integrations\Zitadel\Requests\CreateProjectRoleRequest;
use App\Http\Integrations\Zitadel\Requests\DeleteProjectAppRequest;
use App\Http\Integrations\Zitadel\Requests\GetFlowRequest;
use App\Http\Integrations\Zitadel\Requests\GetProjectAppRequest;
use App\Http\Integrations\Zitadel\Requests\GetProjectRequest;
use App\Http\Integrations\Zitadel\Requests\SearchActionsRequest;
use App\Http\Integrations\Zitadel\Requests\SearchProjectAppsRequest;
use App\Http\Integrations\Zitadel\Requests\SearchProjectRolesRequest;
use App\Http\Integrations\Zitadel\Requests\SearchProjectsRequest;
use App\Http\Integrations\Zitadel\Requests\SetFlowTriggerActionsRequest;
use App\Http\Integrations\Zitadel\Requests\UpdateActionRequest;
use App\Http\Integrations\Zitadel\Requests\UpdateProjectRequest;
use App\Traits\InteractsWithZitadelApi;
use Illuminate\Support\Facades\Process;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;
use Spatie\TemporaryDirectory\TemporaryDirectory;

afterEach(function (): void {
    MockClient::destroyGlobal();
});

test('sso:wire is registered', function (): void {
    ssoRegistered();
    $this->artisan('list --no-interaction')
        ->assertExitCode(0)
        ->expectsOutputToContain('sso:wire');
});

test('sso:wire rejects a tool with no OIDC support', function (): void {
    ssoRegistered();
    $this->artisan('sso:wire', ['--tool' => 'external-dns', '--no-interaction' => true])
        ->assertExitCode(1)
        ->expectsOutputToContain("can't be wired to SSO");
});

test('sso:wire rejects an unknown tool', function (): void {
    ssoRegistered();
    $this->artisan('sso:wire', ['--tool' => 'not-a-real-tool', '--no-interaction' => true])
        ->assertExitCode(1)
        ->expectsOutputToContain("Unknown tool 'not-a-real-tool'");
});

test('sso:wire errors when Zitadel is not installed', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: ''),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'grafana', '--no-interaction' => true, '--context' => 'ctx'])
        ->assertExitCode(1)
        ->expectsOutputToContain('Zitadel is not installed');
});

test('sso:wire resolves a cloud tool host from the cluster registry when .larakube.json has none', function (): void {
    // Regression for a real live failure 2026-08-06: tool:init --tool=grafana records
    // Grafana's host via ResolvesToolHost::promptForCloudHost(), which
    // persists to the CLUSTER REGISTRY, not .larakube.json — the project
    // file's `hosts` map never gets a `metrics` entry at all. sso:wire's
    // targetHost() only ever read .larakube.json, so it reported "No host is
    // configured for Grafana or Zitadel" even
    // though both :init commands had clearly already run. This fixture
    // mirrors that exact state: .larakube.json knows about `sso` (an older
    // tool, wired before the registry migration) but nothing about
    // `metrics`, whose host lives only in the registry.
    $temporaryDirectory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $dir = $temporaryDirectory->path();
    $cwd = getcwd();

    try {
        file_put_contents($dir.'/.larakube.json', json_encode([
            'name' => 'luchtech',
            'environments' => [
                'production' => [
                    'hosts' => ['sso' => 'sso.luchtech.dev'],
                ],
            ],
        ]));
        chdir($dir);

        Process::fake([
            '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
            '*get deployment*grafana*' => Process::result(output: 'grafana   1/1   1   1   10d'),
            '*get secret zitadel-secrets-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
            '*get secret grafana-sso*' => Process::result(output: ''),
            '*get secret larakube-tools-registry*' => Process::result(
                output: base64_encode((string) json_encode([
                    ssoRegistryRow(),
                    ['tool' => 'grafana', 'instance' => 'main', 'installed_at' => '2026-08-01T00:00:00+00:00', 'host' => 'metrics.luchtech.dev'],
                ])),
            ),
            '*create secret generic*' => Process::result(output: 'secret created'),
            '*apply -f -*' => Process::result(output: 'applied'),
            '*apply -f*' => Process::result(output: 'ingress applied'),
            '*set env deployment/*grafana*' => Process::result(output: 'deployment.apps/grafana env updated'),
            '*rollout restart*' => Process::result(output: 'deployment.apps/grafana restarted'),
        ]);

        Saloon::fake([
            SearchActionsRequest::class => MockResponse::make(['result' => []]),
            CreateActionRequest::class => MockResponse::make(['id' => 'action-1']),
            GetFlowRequest::class => MockResponse::make(['flow' => ['triggerActions' => []]]),
            SetFlowTriggerActionsRequest::class => MockResponse::make([]),
            SearchProjectAppsRequest::class => MockResponse::make(['result' => []]),
            SearchProjectsRequest::class => MockResponse::make(['result' => []]),
            CreateProjectRequest::class => MockResponse::make(['id' => 'proj-1']),
            CreateOidcAppRequest::class => MockResponse::make(['appId' => 'app-1', 'clientId' => 'cid-1', 'clientSecret' => 'csecret-1']),
            GetProjectRequest::class => MockResponse::make(['project' => ['id' => 'proj-1', 'name' => 'LaraKube RBAC', 'projectRoleAssertion' => true, 'projectRoleCheck' => true]]),
            SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
            CreateProjectRoleRequest::class => MockResponse::make([]),
        ]);

        $this->artisan('sso:wire', ['environment' => 'production', '--context' => 'ctx', '--tool' => 'grafana', '--no-interaction' => true])
            ->assertExitCode(0)
            ->doesntExpectOutputToContain('No host is configured')
            ->expectsOutputToContain('wired to Zitadel SSO');

        Saloon::assertSent(fn ($request) => $request instanceof CreateOidcAppRequest
            && str_contains($request->body()->get('redirectUris')[0] ?? '', 'metrics.luchtech.dev'));
    } finally {
        chdir($cwd);
        $temporaryDirectory->delete();
    }
});

test('sso:wire registers a new OIDC client and wires it to Grafana', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get deployment*grafana*' => Process::result(output: 'grafana-grafana-dev-test   1/1   1   1   10d'),
        '*get secret zitadel-secrets-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*get secret grafana-sso*' => Process::result(output: ''),
        '*create secret generic*' => Process::result(output: 'secret created'),
        '*apply -f -*' => Process::result(output: 'applied'),
        '*set env deployment/*grafana*' => Process::result(output: 'deployment.apps/grafana env updated'),
        '*rollout restart*' => Process::result(output: 'deployment.apps/grafana restarted'),
    ]);

    Saloon::fake([
        SearchActionsRequest::class => MockResponse::make(['result' => []]),
        CreateActionRequest::class => MockResponse::make(['id' => 'action-1']),
        GetFlowRequest::class => MockResponse::make(['flow' => ['triggerActions' => []]]),
        SetFlowTriggerActionsRequest::class => MockResponse::make([]),
        SearchProjectAppsRequest::class => MockResponse::make(['result' => []]),
        SearchProjectsRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRequest::class => MockResponse::make(['id' => 'proj-1']),
        CreateOidcAppRequest::class => MockResponse::make(['appId' => 'app-1', 'clientId' => 'cid-1', 'clientSecret' => 'csecret-1']),
        // Grafana is RBAC-gated (ClusterTool::requiresRbacGating) — sso:wire
        // also ensures the LaraKube RBAC project's role-assertion, the
        // grafana-user role, and the org-wide claim-flattening Action.
        GetProjectRequest::class => MockResponse::make(['project' => ['id' => 'proj-1', 'name' => 'LaraKube RBAC', 'projectRoleAssertion' => true, 'projectRoleCheck' => true]]),
        SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRoleRequest::class => MockResponse::make([]),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'grafana', '--no-interaction' => true, '--context' => 'ctx'])
        ->assertExitCode(0)
        ->expectsOutputToContain('Registering Grafana (Metrics & Dashboards) as an OIDC client in Zitadel')
        ->expectsOutputToContain('wired to Zitadel SSO');

    Saloon::assertSent(fn ($request) => $request instanceof CreateOidcAppRequest
        && $request->body()->get('redirectUris')[0] === 'https://grafana.'.GlobalConfigData::load()->getLocalTld().'/login/generic_oauth');

    // The actual point of the 2026-08-20 per-tool-project change: Monitor
    // registers under its OWN project, not the old shared 'LaraKube RBAC'
    // bucket every RBAC-gated tool used to share (which meant a grant for
    // ANY one of them authenticated into ALL of them — projectRoleCheck is
    // project-wide in Zitadel, not per-role). The project name is the exact
    // live Deployment name (2026-08-20, replacing the earlier "LaraKube
    // RBAC: {brand}" scheme) — no separate naming convention to keep in sync.
    Saloon::assertSent(fn ($request) => $request instanceof CreateProjectRequest
        && str_starts_with($request->body()->get('name'), 'grafana'));
});

test('sso:wire --sso-only writes sso_only_vars into the Secret declaratively, never as a literal env override', function (): void {
    ssoRegistered();
    // ADR 0018: sso_only_vars merged into $staticVars must land in the
    // Secret (reached via --from=secret) — a literal `set env KEY=value`
    // pass would desync kubectl apply's bookkeeping for the next
    // tool:init --tool=grafana re-apply, exactly the bug this test guards against.
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get deployment*grafana*' => Process::result(output: 'grafana-grafana-dev-test   1/1   1   1   10d'),
        '*get secret zitadel-secrets-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*get secret grafana-sso*' => Process::result(output: ''),
        '*create secret generic*' => Process::result(output: 'secret created'),
        '*apply -f -*' => Process::result(output: 'applied'),
        '*set env deployment/*grafana*' => Process::result(output: 'deployment.apps/grafana env updated'),
        '*rollout restart*' => Process::result(output: 'deployment.apps/grafana restarted'),
    ]);

    Saloon::fake([
        SearchActionsRequest::class => MockResponse::make(['result' => []]),
        CreateActionRequest::class => MockResponse::make(['id' => 'action-1']),
        GetFlowRequest::class => MockResponse::make(['flow' => ['triggerActions' => []]]),
        SetFlowTriggerActionsRequest::class => MockResponse::make([]),
        SearchProjectAppsRequest::class => MockResponse::make(['result' => []]),
        SearchProjectsRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRequest::class => MockResponse::make(['id' => 'proj-1']),
        CreateOidcAppRequest::class => MockResponse::make(['appId' => 'app-1', 'clientId' => 'cid-1', 'clientSecret' => 'csecret-1']),
        GetProjectRequest::class => MockResponse::make(['project' => ['id' => 'proj-1', 'name' => 'LaraKube RBAC', 'projectRoleAssertion' => true, 'projectRoleCheck' => true]]),
        SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRoleRequest::class => MockResponse::make([]),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'grafana', '--sso-only' => true, '--no-interaction' => true, '--context' => 'ctx'])
        ->assertExitCode(0);

    Process::assertRan(fn ($process) => str_starts_with(appliedSecret($process)['name'] ?? '', 'grafana-oidc')
        && (appliedSecret($process)['data']['GF_AUTH_DISABLE_LOGIN_FORM'] ?? null) === 'true'
        && (appliedSecret($process)['data']['GF_USERS_ALLOW_SIGN_UP'] ?? null) === 'false');

    // No literal `set env deployment/grafana GF_AUTH_DISABLE_LOGIN_FORM=...`
    // override — only --from=secret (declarative) and the harmless KEY-
    // unset shape are allowed to touch the Deployment directly.
    Process::assertNotRan(fn ($process) => str_contains($process->command, 'set env deployment/')
        && str_contains($process->command, 'GF_AUTH_DISABLE_LOGIN_FORM='));
});

test('sso:wire without --sso-only unsets a previously-written sso_only_var instead of leaving it stuck on', function (): void {
    ssoRegistered();
    // The one legitimate remaining imperative Deployment touch (ADR 0018
    // point 4): there's no declarative way to remove an env var a PAST
    // --sso-only run may have written, so toggling back off still needs
    // `kubectl set env deployment/X KEY-`.
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get deployment*grafana*' => Process::result(output: 'grafana-grafana-dev-test   1/1   1   1   10d'),
        '*get secret zitadel-secrets-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*get secret grafana-sso*' => Process::result(output: ''),
        '*create secret generic*' => Process::result(output: 'secret created'),
        '*apply -f -*' => Process::result(output: 'applied'),
        '*set env deployment/*grafana*' => Process::result(output: 'deployment.apps/grafana env updated'),
        '*rollout restart*' => Process::result(output: 'deployment.apps/grafana restarted'),
    ]);

    Saloon::fake([
        SearchActionsRequest::class => MockResponse::make(['result' => []]),
        CreateActionRequest::class => MockResponse::make(['id' => 'action-1']),
        GetFlowRequest::class => MockResponse::make(['flow' => ['triggerActions' => []]]),
        SetFlowTriggerActionsRequest::class => MockResponse::make([]),
        SearchProjectAppsRequest::class => MockResponse::make(['result' => []]),
        SearchProjectsRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRequest::class => MockResponse::make(['id' => 'proj-1']),
        CreateOidcAppRequest::class => MockResponse::make(['appId' => 'app-1', 'clientId' => 'cid-1', 'clientSecret' => 'csecret-1']),
        GetProjectRequest::class => MockResponse::make(['project' => ['id' => 'proj-1', 'name' => 'LaraKube RBAC', 'projectRoleAssertion' => true, 'projectRoleCheck' => true]]),
        SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRoleRequest::class => MockResponse::make([]),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'grafana', '--no-interaction' => true, '--context' => 'ctx'])
        ->assertExitCode(0);

    Process::assertRan(fn ($process) => str_contains($process->command, 'set env deployment/')
        && str_contains($process->command, 'GF_AUTH_DISABLE_LOGIN_FORM-')
        && str_contains($process->command, 'GF_USERS_ALLOW_SIGN_UP-'));

    // The unset command must be a pure removal — never carry a value for
    // the same key alongside the `-` suffix.
    Process::assertNotRan(fn ($process) => str_contains($process->command, 'set env deployment/')
        && str_contains($process->command, "GF_AUTH_DISABLE_LOGIN_FORM='true'"));
});

test('sso:wire refreshes a stale flattenLaraKubeRoles script to add the groups claim', function (): void {
    ssoRegistered();
    // Regression: flattenLaraKubeRoles only ever emitted larakube_roles, never
    // the `groups` claim. This asserts an EXISTING (pre-groups) Action gets its
    // script updated in place, same self-heal as the flattenLaraKubeRoles refresh above.
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get deployment*grafana*' => Process::result(output: 'grafana   1/1   1   1   10d'),
        '*get secret zitadel-secrets-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*get secret grafana-sso*' => Process::result(output: ''),
        '*create secret generic*' => Process::result(output: 'secret created'),
        '*apply -f -*' => Process::result(output: 'applied'),
        '*set env deployment/*grafana*' => Process::result(output: 'deployment.apps/grafana env updated'),
        '*rollout restart*' => Process::result(output: 'deployment.apps/grafana restarted'),
    ]);

    Saloon::fake([
        SearchActionsRequest::class => MockResponse::make(['result' => [
            ['id' => 'action-rbac', 'name' => 'flattenLaraKubeRoles', 'script' => 'function flattenLaraKubeRoles(ctx, api) { api.v1.claims.setClaim("larakube_roles", []); }'],
        ]]),
        UpdateActionRequest::class => MockResponse::make([]),
        GetFlowRequest::class => MockResponse::make(['flow' => ['triggerActions' => []]]),
        SetFlowTriggerActionsRequest::class => MockResponse::make([]),
        SearchProjectAppsRequest::class => MockResponse::make(['result' => []]),
        SearchProjectsRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRequest::class => MockResponse::make(['id' => 'proj-1']),
        CreateOidcAppRequest::class => MockResponse::make(['appId' => 'app-1', 'clientId' => 'cid-1', 'clientSecret' => 'csecret-1']),
        GetProjectRequest::class => MockResponse::make(['project' => ['id' => 'proj-1', 'name' => 'LaraKube RBAC', 'projectRoleAssertion' => true, 'projectRoleCheck' => true]]),
        SearchProjectRolesRequest::class => function ($pendingRequest) {
            $key = $pendingRequest->getRequest()->body()->get('queries')[0]['keyQuery']['key'] ?? '';

            return MockResponse::make(['result' => [['key' => $key]]]);
        },
    ]);

    $this->artisan('sso:wire', ['--tool' => 'grafana', '--no-interaction' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('wired to Zitadel SSO');

    Saloon::assertSent(fn ($request) => $request instanceof UpdateActionRequest
        && $request->resolveEndpoint() === 'management/v1/actions/action-rbac'
        && str_contains($request->body()->get('script'), 'setClaim("groups", roles)')
        && $request->body()->get('fieldMask') === ['paths' => ['name', 'script']]);
});

test('sso:wire turns projectRoleCheck on immediately, not just projectRoleAssertion', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get deployment*grafana*' => Process::result(output: 'grafana-grafana-dev-test   1/1   1   1   10d'),
        '*get secret zitadel-secrets-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*get secret grafana-sso*' => Process::result(output: ''),
        '*create secret generic*' => Process::result(output: 'secret created'),
        '*apply -f -*' => Process::result(output: 'applied'),
        '*set env deployment/*grafana*' => Process::result(output: 'deployment.apps/grafana env updated'),
        '*rollout restart*' => Process::result(output: 'deployment.apps/grafana restarted'),
    ]);

    Saloon::fake([
        SearchActionsRequest::class => MockResponse::make(['result' => []]),
        CreateActionRequest::class => MockResponse::make(['id' => 'action-1']),
        GetFlowRequest::class => MockResponse::make(['flow' => ['triggerActions' => []]]),
        SetFlowTriggerActionsRequest::class => MockResponse::make([]),
        SearchProjectAppsRequest::class => MockResponse::make(['result' => []]),
        SearchProjectsRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRequest::class => MockResponse::make(['id' => 'proj-1']),
        CreateOidcAppRequest::class => MockResponse::make(['appId' => 'app-1', 'clientId' => 'cid-1', 'clientSecret' => 'csecret-1']),
        // A fresh/never-configured project — neither flag set yet. This is
        // the actual "first tool wired on this cluster" scenario, distinct
        // from the other tests' already-both-true steady state.
        GetProjectRequest::class => MockResponse::make(['project' => ['id' => 'proj-1', 'name' => 'LaraKube RBAC']]),
        UpdateProjectRequest::class => MockResponse::make(['details' => []]),
        SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRoleRequest::class => MockResponse::make([]),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'grafana', '--no-interaction' => true, '--context' => 'ctx'])
        ->assertExitCode(0)
        ->expectsOutputToContain('Nobody, including you, can SSO into Grafana (Metrics & Dashboards) until then');

    Saloon::assertSent(fn ($request) => $request instanceof UpdateProjectRequest
        && $request->body()->get('projectRoleAssertion') === true
        && $request->body()->get('projectRoleCheck') === true);
});

test('sso:wire aborts before registering an OIDC client if role-gating setup fails', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get deployment*grafana*' => Process::result(output: 'grafana-grafana-dev-test   1/1   1   1   10d'),
        '*get secret zitadel-secrets-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
    ]);

    // Simulates the real bug found live 2026-07-30: the claim-flattening
    // Action's search 400s. ensureRbacGating() must now surface this as a
    // hard failure instead of silently proceeding to register an OIDC app
    // and wire bound_claims/role_attribute_path against infrastructure that
    // was never confirmed to exist.
    Saloon::fake([
        SearchActionsRequest::class => MockResponse::make(['code' => 3, 'message' => 'proto: syntax error'], 400),
        CreateActionRequest::class => MockResponse::make(['code' => 6, 'message' => 'Errors.Action.AlreadyExists'], 409),
        SearchProjectsRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRequest::class => MockResponse::make(['id' => 'proj-1']),
        GetProjectRequest::class => MockResponse::make(['project' => ['id' => 'proj-1', 'name' => 'LaraKube RBAC', 'projectRoleAssertion' => true, 'projectRoleCheck' => true]]),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'grafana', '--no-interaction' => true, '--context' => 'ctx'])
        ->assertExitCode(1)
        ->expectsOutputToContain('Could not set up role-gated access');

    Saloon::assertNotSent(CreateOidcAppRequest::class);
});

test('sso:wire gates Grafana behind Zitadel roles — the actual tool from the live 2026-08-20 incident', function (): void {
    ssoRegistered();
    // A partner org's ORG_OWNER (created by sso:org, a real and legitimate
    // Zitadel identity) could read internal Grafana docs, because Grafana
    // had no rbacRoles() and every SSO-wired tool without one admits any
    // authenticated Zitadel user regardless of org. This is the direct
    // regression guard for that incident, not just a generic RBAC test.
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get deployment grafana*' => Process::result(output: 'grafana   1/1   1   1   10d'),
        '*get secret zitadel-secrets-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*get secret grafana-sso*' => Process::result(output: ''),
        '*create secret generic*' => Process::result(output: 'secret created'),
        '*apply -f -*' => Process::result(output: 'applied'),
        '*set env deployment/grafana*' => Process::result(output: 'deployment.apps/grafana env updated'),
        '*rollout restart*' => Process::result(output: 'deployment.apps/grafana restarted'),
    ]);

    Saloon::fake([
        SearchActionsRequest::class => MockResponse::make(['result' => []]),
        CreateActionRequest::class => MockResponse::make(['id' => 'action-1']),
        GetFlowRequest::class => MockResponse::make(['flow' => ['triggerActions' => []]]),
        SetFlowTriggerActionsRequest::class => MockResponse::make([]),
        SearchProjectAppsRequest::class => MockResponse::make(['result' => []]),
        SearchProjectsRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRequest::class => MockResponse::make(['id' => 'proj-1']),
        CreateOidcAppRequest::class => MockResponse::make(['appId' => 'app-1', 'clientId' => 'cid-1', 'clientSecret' => 'csecret-1']),
        // Deliberately reports both flags off, unlike the other RBAC tests
        // in this file — so the PUT that actually turns them on gets
        // exercised and asserted below, instead of short-circuiting.
        GetProjectRequest::class => MockResponse::make(['project' => ['id' => 'proj-1', 'name' => 'LaraKube RBAC', 'projectRoleAssertion' => false, 'projectRoleCheck' => false]]),
        UpdateProjectRequest::class => MockResponse::make([]),
        SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRoleRequest::class => MockResponse::make([]),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'grafana', '--no-interaction' => true, '--context' => 'ctx'])
        ->assertExitCode(0)
        ->expectsOutputToContain('wired to Zitadel SSO');

    Saloon::assertSent(fn ($request) => $request instanceof CreateOidcAppRequest
        && $request->body()->get('redirectUris')[0] === 'https://grafana.'.GlobalConfigData::load()->getLocalTld().'/login/generic_oauth');

    // The project role check must actually get turned on — this is what
    // would have stopped the incident: a zero-role login denied at the
    // Zitadel layer, before Grafana's own app is ever reached.
    Saloon::assertSent(fn ($request) => $request instanceof UpdateProjectRequest
        && ($request->body()->get('projectRoleCheck') ?? null) === true
        && ($request->body()->get('projectRoleAssertion') ?? null) === true);
});

test('sso:wire reuses an already-registered OIDC client', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get deployment*grafana*' => Process::result(output: 'grafana-grafana-dev-test   1/1   1   1   10d'),
        '*get secret zitadel-secrets-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*grafana-sso*client-id*' => Process::result(output: base64_encode('cached-cid')),
        '*grafana-sso*client-secret*' => Process::result(output: base64_encode('cached-secret')),
        '*grafana-sso*app-id*' => Process::result(output: base64_encode('cached-appid')),
        '*create secret generic*' => Process::result(output: 'secret created'),
        '*apply -f -*' => Process::result(output: 'applied'),
        '*set env deployment/*grafana*' => Process::result(output: 'deployment.apps/grafana env updated'),
        '*rollout restart*' => Process::result(output: 'deployment.apps/grafana restarted'),
    ]);

    // Keyed on the APP id, not the client id. Zitadel's app endpoint 404s on a
    // client id, so faking that URL only ever agreed with the bug.
    $tld = GlobalConfigData::load()->getLocalTld();

    Saloon::fake([
        SearchActionsRequest::class => MockResponse::make(['result' => []]),
        CreateActionRequest::class => MockResponse::make(['id' => 'action-1']),
        GetFlowRequest::class => MockResponse::make(['flow' => ['triggerActions' => []]]),
        SetFlowTriggerActionsRequest::class => MockResponse::make([]),
        // The GET returns the registered app's current redirect URIs — the wire
        // command compares them against the tool's desired set and only reuses
        // when they still match (a stale registration, such as a confidential root-only app, must be
        // re-registered instead).

        GetProjectAppRequest::class => MockResponse::make(['app' => ['id' => 'cached-appid', 'oidcConfig' => ['redirectUris' => ["https://grafana.{$tld}/login/generic_oauth"]]]]),
        SearchProjectsRequest::class => MockResponse::make(['result' => [['id' => 'proj-1']]]),
        // Grafana is RBAC-gated — see the equivalent fakes in the "registers
        // a new OIDC client" test above for what each endpoint is for.
        GetProjectRequest::class => MockResponse::make(['project' => ['id' => 'proj-1', 'name' => 'LaraKube RBAC', 'projectRoleAssertion' => true, 'projectRoleCheck' => true]]),
        SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRoleRequest::class => MockResponse::make([]),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'grafana', '--no-interaction' => true, '--context' => 'ctx'])
        ->assertExitCode(0)
        ->expectsOutputToContain("Reusing Grafana (Metrics & Dashboards)'s existing Zitadel OIDC client")
        ->expectsOutputToContain('wired to Zitadel SSO');

    // Reuse means reuse: no re-registration, so the client secret is not rotated.
    Saloon::assertNotSent(CreateOidcAppRequest::class);
});

test('sso:wire writes three bound_claims-gated roles to OpenBao, not one unconditional-admin role', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([openBaoRegistryRow(), ssoRegistryRow()]))),
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get deployment openbao-secrets-example-com*' => Process::result(output: 'openbao-secrets-example-com   1/1   1   1   10d'),
        '*get secret zitadel-secrets-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*get secret openbao-secrets-example-com-sso*' => Process::result(output: ''),
        '*create secret generic*' => Process::result(output: 'secret created'),
        '*apply -f -*' => Process::result(output: 'applied'),
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('root-tok')),
        '*bao auth list*' => Process::result(output: '{}'),
        '*bao auth enable oidc*' => Process::result(),
        '*bao policy write*' => Process::result(),
        '*bao write auth/oidc/config*' => Process::result(),
        '*bao delete auth/oidc/role/user*' => Process::result(),
        '*bao write auth/oidc/role/*' => Process::result(),
    ]);

    Saloon::fake([
        SearchActionsRequest::class => MockResponse::make(['result' => []]),
        CreateActionRequest::class => MockResponse::make(['id' => 'action-1']),
        GetFlowRequest::class => MockResponse::make(['flow' => ['triggerActions' => []]]),
        SetFlowTriggerActionsRequest::class => MockResponse::make([]),
        SearchProjectAppsRequest::class => MockResponse::make(['result' => []]),
        SearchProjectsRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRequest::class => MockResponse::make(['id' => 'proj-1']),
        CreateOidcAppRequest::class => MockResponse::make(['appId' => 'app-1', 'clientId' => 'cid-1', 'clientSecret' => 'csecret-1']),
        // sso:wire mirrors the client secret into OpenBao KV over a port-forward.
        // Unmocked it reaches a REAL localhost port, which under --parallel
        // intermittently picked up an unrelated service and failed only sometimes
        // — ADR 0019's exact warning, on the Saloon side.
        DynamicNoBodyRequest::class => MockResponse::make(['data' => ['secret/' => ['type' => 'kv']]]),
        DynamicRequest::class => MockResponse::make(['data' => ['value' => 'ok']]),
        GetProjectRequest::class => MockResponse::make(['project' => ['id' => 'proj-1', 'name' => 'LaraKube RBAC', 'projectRoleAssertion' => true, 'projectRoleCheck' => true]]),
        SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRoleRequest::class => MockResponse::make([]),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'openbao', '--no-interaction' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('wired to Zitadel SSO');

    // The old unconditional-admin role must be gone, and config must no
    // longer fall back to it by default.
    Process::assertRan(fn ($process) => str_contains($process->command, 'bao delete auth/oidc/role/user'));
    Process::assertRan(fn ($process) => str_contains($process->command, 'bao write auth/oidc/config')
        && ! str_contains($process->command, 'default_role'));

    // Each tier is gated on its own larakube_roles value, not shared. The
    // role is written as one JSON document piped over stdin (`write PATH
    // -`), not per-field key=value args — bao's k=v parser sends every
    // value as a JSON string, and never coerces a string into the "map"
    // type bound_claims needs, so per-field bound_claims='{"...":".."}'
    // 400s server-side even though the string is valid JSON. Confirmed live.
    foreach (['admin' => 'openbao-admin', 'operator' => 'openbao-operator', 'auditor' => 'openbao-auditor'] as $role => $roleKey) {
        Process::assertRan(function ($process) use ($role, $roleKey) {
            $expectedJson = json_encode([
                ssoRegistryRow(),
                'bound_claims' => ['larakube_roles' => $roleKey],
                'bound_claims_type' => 'string',
                'policies' => ["{$role}-policy"],
                'default_ttl' => '30m',
                'max_ttl' => '4h',
                'max_age' => '3600',
            ]);
            // Built as one associative array in the app code (different key
            // order than this test's), so compare the decoded payload
            // rather than the raw string.
            if (! str_contains($process->command, "bao write auth/oidc/role/{$role} -")) {
                return false;
            }

            if (! preg_match('/printf "%s" (\'.*\') \|/', $process->command, $m)) {
                return false;
            }

            $piped = json_decode(trim($m[1], "'"), true);
            $expected = json_decode($expectedJson, true);

            return $piped !== null
                && $piped['bound_claims'] === $expected['bound_claims']
                && $piped['bound_claims_type'] === $expected['bound_claims_type']
                && $piped['policies'] === $expected['policies']
                && $piped['default_ttl'] === $expected['default_ttl']
                && $piped['max_ttl'] === $expected['max_ttl']
                && $piped['max_age'] === $expected['max_age'];
        });
    }

    // Regression guard (live 2026-08-12): tool:list marks OIDC tools as
    // wired by probing for the {tool}-oidc Secret. OpenBao's config lives in
    // its own storage (`bao auth enable oidc` above), so this CLI path is
    // what must record the openbao-oidc-secrets-example-com marker itself — without it, tool:list
    // reports a working SSO login as unwired.
    Process::assertRan(fn ($process) => str_starts_with(appliedSecret($process)['name'] ?? '', 'openbao-oidc-secrets-example-com')
        && appliedSecret($process)['namespace'] === 'larakube-secrets'
        && array_key_exists('client-id', appliedSecret($process)['data']));
});

test('sso:wire refuses webmail — Bulwark SSO is disabled (see docs/decisions/0001)', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*-l luchtech.dev/tool=bulwark --no-headers*' => Process::result(output: 'bulwark-webmail-example-com   1/1   1   1   10d'),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'bulwark', '--no-interaction' => true])
        ->assertExitCode(1)
        ->expectsOutputToContain("can't be wired to SSO");
});

test('sso:wire --remove deregisters the app and unsets the tool\'s env vars', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get deployment*grafana*' => Process::result(output: 'grafana-grafana-dev-test   1/1   1   1   10d'),
        '*get secret zitadel-secrets-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*grafana-sso*project-id*' => Process::result(output: base64_encode('proj-1')),
        '*grafana-sso*app-id*' => Process::result(output: base64_encode('app-1')),
        '*delete secret grafana-sso*' => Process::result(output: 'secret deleted'),
        '*set env deployment/*grafana*' => Process::result(output: 'deployment.apps/grafana env updated'),
        '*rollout restart*' => Process::result(output: 'deployment.apps/grafana restarted'),
    ]);

    Saloon::fake([DeleteProjectAppRequest::class => MockResponse::make([], 200)]);

    $this->artisan('sso:unwire', ['--tool' => 'grafana', '--no-interaction' => true, '--context' => 'ctx'])
        ->assertExitCode(0)
        ->expectsOutputToContain('no longer uses Zitadel SSO');

    Saloon::assertSent(fn ($request) => $request instanceof DeleteProjectAppRequest
        && $request->resolveEndpoint() === 'management/v1/projects/proj-1/apps/app-1');
});

test('sso:wire registers NetBird as a Zitadel identity provider via its own REST API', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get deployment netbird*' => Process::result(output: 'netbird   1/1   1   1   10d'),
        '*rollout restart deployment/netbird-dashboard*' => Process::result(output: 'restarted'),
        '*patch secret netbird-sso*' => Process::result(output: 'patched'),
        '*get secret zitadel-secrets-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*get secret netbird-sso*' => Process::result(output: ''),
        // vpnName() resolves the instance suffix from the tool registry.
        '*larakube-tools-registry*' => Process::result(output: ''),
        '*netbird-secrets*data.pat*' => Process::result(output: base64_encode('netbird-pat')),
        '*create secret generic*' => Process::result(output: 'secret created'),
        '*apply -f -*' => Process::result(output: 'applied'),
    ]);

    Saloon::fake([
        SearchActionsRequest::class => MockResponse::make(['result' => []]),
        CreateActionRequest::class => MockResponse::make(['id' => 'action-1']),
        GetFlowRequest::class => MockResponse::make(['flow' => ['triggerActions' => []]]),
        SetFlowTriggerActionsRequest::class => MockResponse::make([]),
        SearchProjectAppsRequest::class => MockResponse::make(['result' => []]),
        SearchProjectsRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRequest::class => MockResponse::make(['id' => 'proj-1']),
        CreateOidcAppRequest::class => MockResponse::make(['appId' => 'app-vpn', 'clientId' => 'cid-vpn', 'clientSecret' => 'csecret-vpn']),
        GetProjectRequest::class => MockResponse::make(['project' => ['id' => 'proj-1', 'name' => 'netbird', 'projectRoleAssertion' => true, 'projectRoleCheck' => true]]),
        // The fixture's project still carries its un-instanced name, so the
        // wire brings it up to date in place instead of making a second one.
        UpdateProjectRequest::class => MockResponse::make(['details' => ['sequence' => '2']]),
        SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRoleRequest::class => MockResponse::make([]),
        // Empty list — first-time registration, so wireNetbirdOidc() must
        // POST a new provider, not PUT an update.
        ListIdentityProvidersRequest::class => MockResponse::make([], 200),
        // wireNetbirdOidc() now inspects the account afterwards to decide whether
        // the domain-less bootstrap account needs retiring. One with a domain is
        // already correct, so this leaves it alone.
        ListAccountsRequest::class => MockResponse::make([['id' => 'acc-1', 'domain' => 'example.com']], 200),
        CreateIdentityProviderRequest::class => MockResponse::make(['id' => 'idp-1', 'type' => 'zitadel', 'name' => 'Zitadel'], 200),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'netbird', '--no-interaction' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('is wired to Zitadel SSO');

    Saloon::assertSent(function ($request) {
        // Untyped on purpose: the dashboard's public client is registered as a
        // second Zitadel app, so more request types now flow through this
        // closure and a typed parameter would TypeError before matching.
        if (! $request instanceof CreateIdentityProviderRequest) {
            return false;
        }

        $body = $request->body()->all();

        return $body['type'] === 'zitadel'
            && $body['client_id'] === 'cid-vpn'
            && $body['client_secret'] === 'csecret-vpn'
            && $body['issuer'] === 'https://sso.'.GlobalConfigData::load()->getLocalTld();
    });

    // Regression guard, same reasoning as OpenBao/Forgejo above: tool:list
    // marks an OIDC tool as SSO-wired by probing for the `{tool}-oidc`
    // Secret — NetBird's wiring lives in its own storage (the API call
    // above), so wireNetbirdOidc() must write the marker secret itself.
    Process::assertRan(fn ($process) => str_starts_with(appliedSecret($process)['name'] ?? '', 'netbird-oidc')
        && appliedSecret($process)['namespace'] === 'larakube-vpn'
        && (appliedSecret($process)['data']['client-id'] ?? null) === 'cid-vpn');

    // No auth-* keys: the dashboard logs in against the EMBEDDED IdP with its
    // own static client, and Dex federates to the Zitadel client above.
    // Writing them here is the retired standalone-IdP topology.
    Process::assertRan(fn ($process) => str_starts_with(appliedSecret($process)['name'] ?? '', 'netbird-oidc')
        && ! isset(appliedSecret($process)['data']['auth-authority'])
        && ! isset(appliedSecret($process)['data']['auth-client-id']));

    Process::assertRan(fn ($process) => str_contains($process->command, 'rollout restart deployment/netbird-dashboard'));

    // VPN grants private network access, not just a web login — gated via
    // rbacRoles(), not open to any org member.
    // Derived, not hardcoded: the project name follows deploymentName(), which
    // is instance-suffixed since VPN joined the naming convention (2026-08-29).
    $expectedProject = ClusterTool::NETBIRD->deploymentName(
        ClusterTool::NETBIRD->instanceSlugFromHost('vpn.'.GlobalConfigData::load()->getLocalTld()),
    );

    Saloon::assertSent(fn ($request) => $request instanceof CreateProjectRequest
        && $request->body()->get('name') === $expectedProject);
});

test('sso:wire re-wiring NetBird updates the existing identity provider via PUT, not a duplicate POST', function (): void {
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get deployment netbird*' => Process::result(output: 'netbird   1/1   1   1   10d'),
        '*rollout restart deployment/netbird-dashboard*' => Process::result(output: 'restarted'),
        '*patch secret netbird-sso*' => Process::result(output: 'patched'),
        '*get secret zitadel-secrets-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*netbird-sso*project-id*' => Process::result(output: base64_encode('proj-1')),
        '*netbird-sso*app-id*' => Process::result(output: base64_encode('app-vpn')),
        '*netbird-sso*client-id*' => Process::result(output: base64_encode('cid-vpn')),
        '*netbird-sso*client-secret*' => Process::result(output: base64_encode('csecret-vpn')),
        '*netbird-secrets*data.pat*' => Process::result(output: base64_encode('netbird-pat')),
        '*create secret generic*' => Process::result(output: 'secret created'),
        '*apply -f -*' => Process::result(output: 'applied'),
    ]);

    Saloon::fake([
        SearchActionsRequest::class => MockResponse::make(['result' => []]),
        CreateActionRequest::class => MockResponse::make(['id' => 'action-1']),
        GetFlowRequest::class => MockResponse::make(['flow' => ['triggerActions' => []]]),
        SetFlowTriggerActionsRequest::class => MockResponse::make([]),
        // zitadelEnsureProject() always resolves the project id first, reuse
        // or not.
        SearchProjectsRequest::class => MockResponse::make(['result' => [['id' => 'proj-1', 'name' => 'netbird']]]),
        // Registered app still exists, redirect URIs still match — reused,
        // not re-registered.
        SearchProjectAppsRequest::class => MockResponse::make(['result' => []]),
        GetProjectAppRequest::class => MockResponse::make(['app' => [
            'oidcConfig' => [
                'redirectUris' => ['https://vpn.'.GlobalConfigData::load()->getLocalTld().'/oauth2/callback'],
                'postLogoutRedirectUris' => ['https://vpn.'.GlobalConfigData::load()->getLocalTld().'/oauth2/logout/callback'],
                'authMethodType' => 'OIDC_AUTH_METHOD_TYPE_BASIC',
            ],
        ]]),
        GetProjectRequest::class => MockResponse::make(['project' => ['id' => 'proj-1', 'name' => 'netbird', 'projectRoleAssertion' => true, 'projectRoleCheck' => true]]),
        // The fixture's project still carries its un-instanced name, so the
        // wire brings it up to date in place instead of making a second one.
        UpdateProjectRequest::class => MockResponse::make(['details' => ['sequence' => '2']]),
        SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRoleRequest::class => MockResponse::make([]),
        // The 'zitadel' entry already exists from a previous wire — must PUT.
        // The dashboard's public client is a SECOND app in the same project.
        CreateOidcAppRequest::class => MockResponse::make(['appId' => 'dash-app-1', 'clientId' => 'dash-cid-1', 'clientSecret' => '']),
        ListIdentityProvidersRequest::class => MockResponse::make([
            ['id' => 'idp-1', 'type' => 'zitadel', 'name' => 'Zitadel'],
        ], 200),
        UpdateIdentityProviderRequest::class => MockResponse::make(['id' => 'idp-1', 'type' => 'zitadel', 'name' => 'Zitadel'], 200),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'netbird', '--no-interaction' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('is wired to Zitadel SSO');

    Saloon::assertSent(function (UpdateIdentityProviderRequest $request) {
        $body = $request->body()->all();

        return $body['type'] === 'zitadel' && str_contains($request->resolveEndpoint(), 'idp-1');
    });
    Saloon::assertNotSent(CreateIdentityProviderRequest::class);
});

test('a tool installed twice is selectable per instance', function (): void {
    // The old picker listed TOOLS, keyed by slug — so two instances of one tool
    // collapsed into a single unselectable entry and whichever host
    // targetHost() happened to return won. Listing instances is the only way to
    // express the choice at all.
    Process::fake([
        '*larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ssoRegistryRow(),
            ['tool' => 'grafana', 'instance' => 'monitor-luchtech-dev', 'host' => 'monitor.luchtech.dev'],
            ['tool' => 'grafana', 'instance' => 'reports-luchtech-dev', 'host' => 'reports.luchtech.dev'],
        ]))),
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*' => Process::result(output: ''),
    ]);

    $this->artisan('sso:wire', ['--no-interaction' => false])
        ->expectsChoice('Wire which tool to Zitadel SSO?', 'grafana|reports.luchtech.dev', [
            'grafana|monitor.luchtech.dev' => 'Grafana (Metrics & Dashboards) (monitor.luchtech.dev)',
            'grafana|reports.luchtech.dev' => 'Grafana (Metrics & Dashboards) (reports.luchtech.dev)',
        ]);
});

test('sso:wire says nothing is registered rather than nothing is installed', function (): void {
    Tests\Support\FakeToolRegistry::install([ssoRegistryRow()]);
    // An empty registry means no tool went through its own :init here — which is
    // a different thing from "your deployments are missing", and the old message
    // named Vaultwarden and Grafana as if they were expected to exist.
    Process::fake([
        '*larakube-tools-registry*' => Process::result(output: ''),
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*' => Process::result(output: ''),
    ]);

    $this->artisan('sso:wire', ['--no-interaction' => false])
        ->assertExitCode(1)
        ->expectsOutputToContain('No OIDC-capable tools are registered');
});

test('sso:wire keeps the project it already owns, renaming it rather than creating a second one', function (): void {
    // A project's name is derived from the tool's Deployment name, so it moves
    // when the tool does. Creating a new project instead of renaming strands
    // every user grant on the old one — a silent lockout of a role-gated tool
    // that is otherwise healthy.
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-secrets-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ssoRegistryRow(),
            ['tool' => 'grafana', 'instance' => 'monitor-example-com', 'host' => 'monitor.example.com'],
        ]))),
        '*grafana-sso-monitor-example-com*project-id*' => Process::result(output: base64_encode('proj-owned')),
        '*' => Process::result(output: ''),
    ]);

    Saloon::fake([
        GetProjectRequest::class => MockResponse::make(['project' => [
            'id' => 'proj-owned',
            'name' => 'grafana',
            'projectRoleAssertion' => true,
            'projectRoleCheck' => true,
        ]]),
        UpdateProjectRequest::class => MockResponse::make(['details' => ['sequence' => '2']]),
        CreateProjectRequest::class => MockResponse::make(['id' => 'proj-NEW']),
        SearchProjectsRequest::class => MockResponse::make(['result' => []]),
    ]);

    $namer = new class
    {
        use InteractsWithZitadelApi;

        public function ensure(?string $owned): ?string
        {
            return $this->zitadelEnsureProject('sso.kube', 'pat', 'grafana-monitor-example-com', $owned);
        }
    };

    expect($namer->ensure('proj-owned'))->toBe('proj-owned');

    Saloon::assertSent(UpdateProjectRequest::class);
    Saloon::assertNotSent(CreateProjectRequest::class);
});
