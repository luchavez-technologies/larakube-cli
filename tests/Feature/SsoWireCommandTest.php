<?php

use App\Data\GlobalConfigData;
use App\Http\Integrations\Netbird\Requests\CreateIdentityProviderRequest;
use App\Http\Integrations\Netbird\Requests\ListAccountsRequest;
use App\Http\Integrations\Netbird\Requests\ListIdentityProvidersRequest;
use App\Http\Integrations\Netbird\Requests\UpdateIdentityProviderRequest;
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
use LuchTech\OpenBao\Http\Requests\Raw\RawBodyRequest;
use LuchTech\OpenBao\Http\Requests\Raw\RawRequest;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;
use Spatie\TemporaryDirectory\TemporaryDirectory;

// Zitadel is an installed sign-on app: its spec ConfigMap answers before any other fake.
beforeEach(function (): void {
    fakeSsoSpec();
});

afterEach(function (): void {
    MockClient::destroyGlobal();
});

test('sso:wire is registered', function (): void {
    ssoRegistered();
    $this->artisan('list --no-interaction')
        ->assertExitCode(0)
        ->expectsOutputToContain('sso:wire');
});

test('sso:wire rejects an app with no OIDC login to wire', function (): void {
    ssoRegistered();
    $this->artisan('sso:wire', ['--tool' => 'zitadel', '--no-interaction' => true])
        ->assertExitCode(1)
        ->expectsOutputToContain('Zitadel has no OIDC login to wire');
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

    $this->artisan('sso:wire', ['--tool' => 'openbao', '--no-interaction' => true, '--context' => 'ctx'])
        ->assertExitCode(1)
        ->expectsOutputToContain('Zitadel is not installed');
});

function ssoWireGrafanaSpecYaml(): string
{
    return <<<'YAML'
schema: 1
name: Grafana
slug: grafana
version: 10.4.2
category: monitoring
description: Metrics and dashboards
namespace: larakube-shared
images:
  grafana:
    repository: grafana/grafana
    tag: 10.4.2
components:
  - name: grafana
    resources:
      requests: { cpu: 50m, memory: 128Mi }
wiring:
  oidc:
    redirect_path: /login/generic_oauth
    static:
      GF_AUTH_GENERIC_OAUTH_ENABLED: "true"
      GF_AUTH_GENERIC_OAUTH_ALLOW_SIGN_UP: "true"
    sso_only_vars:
      GF_AUTH_DISABLE_LOGIN_FORM: "true"
      GF_USERS_ALLOW_SIGN_UP: "false"
    rbac_roles:
      grafana-admin: Admin
      grafana-editor: Editor
      grafana-user: Viewer
manifests:
  - file: manifests/grafana.yaml
YAML;
}

function ssoWireGrafanaProcessFakes(array $extra = []): array
{
    $tld = GlobalConfigData::load()->getLocalTld();

    return array_merge($extra, [
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ssoRegistryRow(),
            ['tool' => 'grafana', 'instance' => 'grafana-dev-test', 'host' => "grafana.{$tld}", 'namespace' => 'larakube-shared', 'spec_configmap' => 'grafana-app-spec-grafana-dev-test'],
        ]))),
        '*get configmap/grafana-app-spec-grafana-dev-test*' => Process::result(output: json_encode(['data' => ['spec.yaml' => ssoWireGrafanaSpecYaml()]])),
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*get secret grafana-sso*' => Process::result(output: ''),
        '*apply -f -*' => Process::result(output: 'applied'),
        '*rollout restart*' => Process::result(output: 'deployment.apps/grafana-grafana-dev-test restarted'),
        '*' => Process::result(output: ''),
    ]);
}

test('sso:wire resolves a cloud tool host from the cluster registry when .larakube.json has none', function (): void {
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
            '*get deployment openbao-main*' => Process::result(output: 'openbao-main   1/1   1   1   10d'),
            '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
            '*get secret openbao-secrets-main*' => Process::result(output: base64_encode('root-token')),
            '*get secret openbao-sso*' => Process::result(output: ''),
            '*get secret larakube-tools-registry*' => Process::result(
                output: base64_encode((string) json_encode([
                    ssoRegistryRow(),
                    ['tool' => 'openbao', 'instance' => 'main', 'installed_at' => '2026-08-01T00:00:00+00:00', 'host' => 'secrets.luchtech.dev'],
                ])),
            ),
            '*exec -i deploy/openbao-main*' => Process::result(output: ''),
            '*apply -f -*' => Process::result(output: 'applied'),
            '*' => Process::result(output: ''),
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
            RawRequest::class => MockResponse::make(['data' => ['secret/' => ['type' => 'kv']]]),
            RawBodyRequest::class => MockResponse::make(['data' => ['value' => 'ok']]),
            GetProjectRequest::class => MockResponse::make(['project' => ['id' => 'proj-1', 'name' => 'openbao', 'projectRoleAssertion' => true, 'projectRoleCheck' => true]]),
            SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
            CreateProjectRoleRequest::class => MockResponse::make([]),
        ]);

        $this->artisan('sso:wire', ['environment' => 'production', '--context' => 'ctx', '--tool' => 'openbao', '--no-interaction' => true])
            ->assertExitCode(0)
            ->doesntExpectOutputToContain('No host is configured')
            ->expectsOutputToContain('wired to Zitadel SSO');

        Saloon::assertSent(fn ($request) => $request instanceof CreateOidcAppRequest
            && str_contains($request->body()->get('redirectUris')[0] ?? '', 'secrets.luchtech.dev'));
    } finally {
        chdir($cwd);
        $temporaryDirectory->delete();
    }
});

test('sso:wire registers a new OIDC client and wires it to Grafana', function (): void {
    Process::fake(ssoWireGrafanaProcessFakes());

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
        UpdateProjectRequest::class => MockResponse::make(['details' => []]),
        SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRoleRequest::class => MockResponse::make([]),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'grafana', '--no-interaction' => true, '--context' => 'ctx'])
        ->assertExitCode(0)
        ->expectsOutputToContain('Registering Grafana as an OIDC client in Zitadel')
        ->expectsOutputToContain('now signs in through Zitadel');

    Saloon::assertSent(fn ($request) => $request instanceof CreateOidcAppRequest
        && $request->body()->get('redirectUris')[0] === 'https://grafana.'.GlobalConfigData::load()->getLocalTld().'/login/generic_oauth');

    Saloon::assertSent(fn ($request) => $request instanceof CreateProjectRequest
        && str_starts_with($request->body()->get('name'), 'grafana'));
});

test('sso:wire --sso-only writes sso_only_vars into the Secret declaratively, never as a literal env override', function (): void {
    Process::fake(ssoWireGrafanaProcessFakes());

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
        UpdateProjectRequest::class => MockResponse::make(['details' => []]),
        SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRoleRequest::class => MockResponse::make([]),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'grafana', '--sso-only' => true, '--no-interaction' => true, '--context' => 'ctx'])
        ->assertExitCode(0);

    Process::assertRan(fn ($process) => str_starts_with(appliedSecret($process)['name'] ?? '', 'grafana-oidc')
        && (appliedSecret($process)['data']['GF_AUTH_DISABLE_LOGIN_FORM'] ?? null) === 'true'
        && (appliedSecret($process)['data']['GF_USERS_ALLOW_SIGN_UP'] ?? null) === 'false');

    Process::assertNotRan(fn ($process) => str_contains($process->command, 'set env deployment/'));
});

test('sso:wire without --sso-only omits sso_only_vars from the Secret instead of leaving them stuck on', function (): void {
    Process::fake(ssoWireGrafanaProcessFakes());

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
        UpdateProjectRequest::class => MockResponse::make(['details' => []]),
        SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRoleRequest::class => MockResponse::make([]),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'grafana', '--no-interaction' => true, '--context' => 'ctx'])
        ->assertExitCode(0);

    Process::assertRan(fn ($process) => str_starts_with(appliedSecret($process)['name'] ?? '', 'grafana-oidc')
        && ! array_key_exists('GF_AUTH_DISABLE_LOGIN_FORM', appliedSecret($process)['data'])
        && ! array_key_exists('GF_USERS_ALLOW_SIGN_UP', appliedSecret($process)['data']));
});

test('sso:wire refreshes a stale flattenLaraKubeRoles script to add the groups claim', function (): void {
    Process::fake(ssoWireGrafanaProcessFakes());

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
        ->expectsOutputToContain('now signs in through Zitadel');

    Saloon::assertSent(fn ($request) => $request instanceof UpdateActionRequest
        && $request->resolveEndpoint() === 'management/v1/actions/action-rbac'
        && str_contains($request->body()->get('script'), 'setClaim("groups", roles)')
        && $request->body()->get('fieldMask') === ['paths' => ['name', 'script']]);
});

test('sso:wire turns projectRoleCheck on immediately, not just projectRoleAssertion', function (): void {
    Process::fake(ssoWireGrafanaProcessFakes());

    Saloon::fake([
        SearchActionsRequest::class => MockResponse::make(['result' => []]),
        CreateActionRequest::class => MockResponse::make(['id' => 'action-1']),
        GetFlowRequest::class => MockResponse::make(['flow' => ['triggerActions' => []]]),
        SetFlowTriggerActionsRequest::class => MockResponse::make([]),
        SearchProjectAppsRequest::class => MockResponse::make(['result' => []]),
        SearchProjectsRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRequest::class => MockResponse::make(['id' => 'proj-1']),
        CreateOidcAppRequest::class => MockResponse::make(['appId' => 'app-1', 'clientId' => 'cid-1', 'clientSecret' => 'csecret-1']),
        GetProjectRequest::class => MockResponse::make(['project' => ['id' => 'proj-1', 'name' => 'LaraKube RBAC']]),
        UpdateProjectRequest::class => MockResponse::make(['details' => []]),
        SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRoleRequest::class => MockResponse::make([]),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'grafana', '--no-interaction' => true, '--context' => 'ctx'])
        ->assertExitCode(0)
        ->expectsOutputToContain('Nobody, including you, can SSO into Grafana until then');

    Saloon::assertSent(fn ($request) => $request instanceof UpdateProjectRequest
        && $request->body()->get('projectRoleAssertion') === true
        && $request->body()->get('projectRoleCheck') === true);
});

test('sso:wire aborts before registering an OIDC client if role-gating setup fails', function (): void {
    Process::fake(ssoWireGrafanaProcessFakes());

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
    Process::fake(ssoWireGrafanaProcessFakes());

    Saloon::fake([
        SearchActionsRequest::class => MockResponse::make(['result' => []]),
        CreateActionRequest::class => MockResponse::make(['id' => 'action-1']),
        GetFlowRequest::class => MockResponse::make(['flow' => ['triggerActions' => []]]),
        SetFlowTriggerActionsRequest::class => MockResponse::make([]),
        SearchProjectAppsRequest::class => MockResponse::make(['result' => []]),
        SearchProjectsRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRequest::class => MockResponse::make(['id' => 'proj-1']),
        CreateOidcAppRequest::class => MockResponse::make(['appId' => 'app-1', 'clientId' => 'cid-1', 'clientSecret' => 'csecret-1']),
        GetProjectRequest::class => MockResponse::make(['project' => ['id' => 'proj-1', 'name' => 'LaraKube RBAC', 'projectRoleAssertion' => false, 'projectRoleCheck' => false]]),
        UpdateProjectRequest::class => MockResponse::make([]),
        SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRoleRequest::class => MockResponse::make([]),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'grafana', '--no-interaction' => true, '--context' => 'ctx'])
        ->assertExitCode(0)
        ->expectsOutputToContain('now signs in through Zitadel');

    Saloon::assertSent(fn ($request) => $request instanceof CreateOidcAppRequest
        && $request->body()->get('redirectUris')[0] === 'https://grafana.'.GlobalConfigData::load()->getLocalTld().'/login/generic_oauth');

    Saloon::assertSent(fn ($request) => $request instanceof UpdateProjectRequest
        && ($request->body()->get('projectRoleCheck') ?? null) === true
        && ($request->body()->get('projectRoleAssertion') ?? null) === true);
});

test('sso:wire reuses an already-registered OIDC client', function (): void {
    Process::fake(ssoWireGrafanaProcessFakes([
        '*grafana-sso*client-id*' => Process::result(output: base64_encode('cached-cid')),
        '*grafana-sso*client-secret*' => Process::result(output: base64_encode('cached-secret')),
        '*grafana-sso*app-id*' => Process::result(output: base64_encode('cached-appid')),
        '*grafana-sso*project-id*' => Process::result(output: base64_encode('proj-1')),
        '*grafana-sso*owns-project*' => Process::result(output: base64_encode('true')),
    ]));

    $tld = GlobalConfigData::load()->getLocalTld();

    Saloon::fake([
        SearchActionsRequest::class => MockResponse::make(['result' => []]),
        CreateActionRequest::class => MockResponse::make(['id' => 'action-1']),
        GetFlowRequest::class => MockResponse::make(['flow' => ['triggerActions' => []]]),
        SetFlowTriggerActionsRequest::class => MockResponse::make([]),
        GetProjectAppRequest::class => MockResponse::make(['app' => ['id' => 'cached-appid', 'oidcConfig' => ['redirectUris' => ["https://grafana.{$tld}/login/generic_oauth"]]]]),
        SearchProjectsRequest::class => MockResponse::make(['result' => [['id' => 'proj-1']]]),
        GetProjectRequest::class => MockResponse::make(['project' => ['id' => 'proj-1', 'name' => 'LaraKube RBAC', 'projectRoleAssertion' => true, 'projectRoleCheck' => true]]),
        UpdateProjectRequest::class => MockResponse::make(['details' => []]),
        SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRoleRequest::class => MockResponse::make([]),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'grafana', '--no-interaction' => true, '--context' => 'ctx'])
        ->assertExitCode(0)
        ->expectsOutputToContain("Reusing Grafana's existing Zitadel OIDC client")
        ->expectsOutputToContain('now signs in through Zitadel');

    Saloon::assertNotSent(CreateOidcAppRequest::class);
});

test('sso:wire writes three bound_claims-gated roles to OpenBao, not one unconditional-admin role', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([openBaoRegistryRow(), ssoRegistryRow()]))),
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get deployment openbao-secrets-example-com*' => Process::result(output: 'openbao-secrets-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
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
        RawRequest::class => MockResponse::make(['data' => ['secret/' => ['type' => 'kv']]]),
        RawBodyRequest::class => MockResponse::make(['data' => ['value' => 'ok']]),
        GetProjectRequest::class => MockResponse::make(['project' => ['id' => 'proj-1', 'name' => 'LaraKube RBAC', 'projectRoleAssertion' => true, 'projectRoleCheck' => true]]),
        UpdateProjectRequest::class => MockResponse::make(['details' => []]),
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

test('sso:unwire deregisters the data app client and deletes its OIDC secret', function (): void {
    Process::fake(ssoWireGrafanaProcessFakes([
        '*grafana-sso*project-id*' => Process::result(output: base64_encode('proj-1')),
        '*grafana-sso*app-id*' => Process::result(output: base64_encode('app-1')),
        '*delete*' => Process::result(output: 'deleted'),
    ]));

    Saloon::fake([DeleteProjectAppRequest::class => MockResponse::make([], 200)]);

    $this->artisan('sso:unwire', ['--tool' => 'grafana', '--no-interaction' => true, '--context' => 'ctx'])
        ->assertExitCode(0)
        ->expectsOutputToContain('no longer signs in through Zitadel');

    Saloon::assertSent(fn ($request) => $request instanceof DeleteProjectAppRequest
        && $request->resolveEndpoint() === 'management/v1/projects/proj-1/apps/app-1');
});

function ssoWireNetbirdSpecYaml(): string
{
    return <<<'YAML'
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
  dashboard:
    repository: netbirdio/dashboard
    tag: 2.30.0
components:
  - name: netbird
    resources:
      requests: { cpu: 50m, memory: 128Mi }
  - name: dashboard
    resources:
      requests: { cpu: 50m, memory: 64Mi }
provides:
  vpn: {}
wiring:
  oidc:
    redirect_path: /oauth2/callback
    post_logout_redirect_paths:
      - /oauth2/logout/callback
    rbac_roles:
      netbird-user: Can join the VPN via SSO
manifests:
  - file: manifests/netbird.yaml
YAML;
}

test('sso:wire registers NetBird as a Zitadel identity provider via its own REST API', function (): void {
    $vpnHost = 'vpn.'.GlobalConfigData::load()->getLocalTld();
    $vpnInstance = str_replace('.', '-', $vpnHost);

    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get deployment netbird*' => Process::result(output: "netbird-{$vpnInstance}   1/1   1   1   10d"),
        "*rollout restart deployment/dashboard-{$vpnInstance}*" => Process::result(output: 'restarted'),
        "*patch secret netbird-sso-{$vpnInstance}*" => Process::result(output: 'patched'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        "*get secret netbird-sso-{$vpnInstance}*" => Process::result(output: ''),
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ssoRegistryRow(),
            ['tool' => 'netbird', 'source' => 'data', 'instance' => $vpnInstance, 'host' => $vpnHost, 'namespace' => 'larakube-shared', 'spec_configmap' => "netbird-app-spec-{$vpnInstance}"],
        ]))),
        "*get configmap/netbird-app-spec-{$vpnInstance}*" => Process::result(output: json_encode(['data' => ['spec.yaml' => ssoWireNetbirdSpecYaml()]])),
        '*netbird-secrets*data.pat*' => Process::result(output: base64_encode('netbird-pat')),
        '*create secret generic*' => Process::result(output: 'secret created'),
        '*apply -f -*' => Process::result(output: 'applied'),
        '*' => Process::result(output: ''),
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
        UpdateProjectRequest::class => MockResponse::make(['details' => ['sequence' => '2']]),
        SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRoleRequest::class => MockResponse::make([]),
        // Empty list — first-time registration, so wireNetbirdOidc() must
        // POST a new provider, not PUT an update.
        ListIdentityProvidersRequest::class => MockResponse::make([], 200),
        ListAccountsRequest::class => MockResponse::make([['id' => 'acc-1', 'domain' => 'example.com']], 200),
        CreateIdentityProviderRequest::class => MockResponse::make(['id' => 'idp-1', 'type' => 'zitadel', 'name' => 'Zitadel'], 200),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'netbird', '--no-interaction' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('now signs in through Zitadel');

    Saloon::assertSent(function ($request) {
        if (! $request instanceof CreateIdentityProviderRequest) {
            return false;
        }

        $body = $request->body()->all();

        return $body['type'] === 'zitadel'
            && $body['client_id'] === 'cid-vpn'
            && $body['client_secret'] === 'csecret-vpn'
            && $body['issuer'] === 'https://sso.example.com';
    });

    // Regression guard: tool:list marks an OIDC tool as SSO-wired by probing for
    // the `{tool}-oidc` Secret — NetBird's wiring lives in its own storage (the
    // API call above), so wireNetbirdOidc() writes the marker secret itself.
    Process::assertRan(fn ($process) => str_starts_with(appliedSecret($process)['name'] ?? '', 'netbird-oidc')
        && appliedSecret($process)['namespace'] === 'larakube-shared'
        && (appliedSecret($process)['data']['client-id'] ?? null) === 'cid-vpn');

    Process::assertRan(fn ($process) => str_starts_with(appliedSecret($process)['name'] ?? '', 'netbird-oidc')
        && ! isset(appliedSecret($process)['data']['auth-authority'])
        && ! isset(appliedSecret($process)['data']['auth-client-id']));

    Process::assertRan(fn ($process) => str_contains($process->command, "rollout restart deployment/dashboard-{$vpnInstance}"));

    Saloon::assertSent(fn ($request) => $request instanceof CreateProjectRequest
        && $request->body()->get('name') === "netbird-{$vpnInstance}");
});

test('sso:wire re-wiring NetBird updates the existing identity provider via PUT, not a duplicate POST', function (): void {
    $vpnHost = 'vpn.'.GlobalConfigData::load()->getLocalTld();
    $vpnInstance = str_replace('.', '-', $vpnHost);

    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get deployment netbird*' => Process::result(output: "netbird-{$vpnInstance}   1/1   1   1   10d"),
        "*rollout restart deployment/dashboard-{$vpnInstance}*" => Process::result(output: 'restarted'),
        "*patch secret netbird-sso-{$vpnInstance}*" => Process::result(output: 'patched'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([
            ssoRegistryRow(),
            ['tool' => 'netbird', 'source' => 'data', 'instance' => $vpnInstance, 'host' => $vpnHost, 'namespace' => 'larakube-shared', 'spec_configmap' => "netbird-app-spec-{$vpnInstance}"],
        ]))),
        "*get configmap/netbird-app-spec-{$vpnInstance}*" => Process::result(output: json_encode(['data' => ['spec.yaml' => ssoWireNetbirdSpecYaml()]])),
        '*netbird-sso*project-id*' => Process::result(output: base64_encode('proj-1')),
        '*netbird-sso*owns-project*' => Process::result(output: base64_encode('true')),
        '*netbird-sso*app-id*' => Process::result(output: base64_encode('app-vpn')),
        '*netbird-sso*client-id*' => Process::result(output: base64_encode('cid-vpn')),
        '*netbird-sso*client-secret*' => Process::result(output: base64_encode('csecret-vpn')),
        '*netbird-secrets*data.pat*' => Process::result(output: base64_encode('netbird-pat')),
        '*create secret generic*' => Process::result(output: 'secret created'),
        '*apply -f -*' => Process::result(output: 'applied'),
        '*' => Process::result(output: ''),
    ]);

    Saloon::fake([
        SearchActionsRequest::class => MockResponse::make(['result' => []]),
        CreateActionRequest::class => MockResponse::make(['id' => 'action-1']),
        GetFlowRequest::class => MockResponse::make(['flow' => ['triggerActions' => []]]),
        SetFlowTriggerActionsRequest::class => MockResponse::make([]),
        SearchProjectsRequest::class => MockResponse::make(['result' => [['id' => 'proj-1', 'name' => "netbird-{$vpnInstance}"]]]),
        SearchProjectAppsRequest::class => MockResponse::make(['result' => []]),
        GetProjectAppRequest::class => MockResponse::make(['app' => [
            'oidcConfig' => [
                'redirectUris' => ["https://{$vpnHost}/oauth2/callback"],
                'postLogoutRedirectUris' => ["https://{$vpnHost}/oauth2/logout/callback"],
                'authMethodType' => 'OIDC_AUTH_METHOD_TYPE_BASIC',
            ],
        ]]),
        GetProjectRequest::class => MockResponse::make(['project' => ['id' => 'proj-1', 'name' => "netbird-{$vpnInstance}", 'projectRoleAssertion' => true, 'projectRoleCheck' => true]]),
        UpdateProjectRequest::class => MockResponse::make(['details' => ['sequence' => '2']]),
        SearchProjectRolesRequest::class => MockResponse::make(['result' => []]),
        CreateProjectRoleRequest::class => MockResponse::make([]),
        ListIdentityProvidersRequest::class => MockResponse::make([
            ['id' => 'idp-1', 'type' => 'zitadel', 'name' => 'Zitadel'],
        ], 200),
        ListAccountsRequest::class => MockResponse::make([['id' => 'acc-1', 'domain' => 'example.com']], 200),
        UpdateIdentityProviderRequest::class => MockResponse::make(['id' => 'idp-1', 'type' => 'zitadel', 'name' => 'Zitadel'], 200),
    ]);

    $this->artisan('sso:wire', ['--tool' => 'netbird', '--no-interaction' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('now signs in through Zitadel');

    Saloon::assertSent(function ($request) {
        if (! $request instanceof UpdateIdentityProviderRequest) {
            return false;
        }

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
            ['tool' => 'openbao', 'instance' => 'monitor-luchtech-dev', 'host' => 'monitor.luchtech.dev'],
            ['tool' => 'openbao', 'instance' => 'reports-luchtech-dev', 'host' => 'reports.luchtech.dev'],
        ]))),
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*' => Process::result(output: ''),
    ]);

    $this->artisan('sso:wire', ['--no-interaction' => false])
        ->expectsChoice('Wire which tool to Zitadel SSO?', 'openbao|reports.luchtech.dev', [
            'openbao|monitor.luchtech.dev' => 'OpenBao (Secrets & Encryption) (monitor.luchtech.dev)',
            'openbao|reports.luchtech.dev' => 'OpenBao (Secrets & Encryption) (reports.luchtech.dev)',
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
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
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
