<?php

use App\Apps\AppLifecycleManager;
use App\Apps\Commons\DatabaseHandler;
use App\Apps\Commons\RedisHandler;
use App\Apps\Commons\StorageHandler;
use App\Apps\CommonsAllocator;
use App\Data\ResourceRef;
use App\Exceptions\MissingFlagException;
use App\Services\Databases\LoginOwner;
use App\Services\Databases\LoginResult;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeKubectl;
use Tests\Support\FakeToolRegistry;

function makeLifecycleApp(array $opts = []): string
{
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    $base = $dir->path();
    mkdir("{$base}/manifests", 0755, true);

    $version = $opts['version'] ?? '1.0.0';
    $envInputRequired = ($opts['envInputRequired'] ?? false) ? "    required: true\n" : '';
    $rbac = ($opts['rbac'] ?? false) ? "    rbac_roles:\n      widget-user: Can log in to Widget\n" : '';
    $spa = ($opts['spa'] ?? false)
        ? "    public_client: true\n    extra_redirect_paths: [/silent-renew.html]\n    post_logout_redirect_paths: [/]\n"
        : '';
    $breaking = ($opts['breaking'] ?? false) ? "breaking: true\nupgrade_notes: Back up before upgrading to 2.0.\n" : '';
    $appRequires = ($opts['appRequires'] ?? '') !== '' ? "  app:\n{$opts['appRequires']}\n" : '';
    $extraDeployment = ($opts['extraWorker'] ?? false)
        ? <<<'YAML'
---
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}-worker
  namespace: ${namespace}
spec:
  replicas: 1
  selector:
    matchLabels:
      app: ${name}-worker
  template:
    metadata:
      labels:
        app: ${name}-worker
    spec:
      containers:
        - name: worker
          image: ${image:app}
YAML
        : '';

    $appYaml = <<<YAML
schema: 1
name: Widget
slug: widget
version: {$version}
category: utility
description: Test lifecycle app
{$breaking}images:
  app:
    repository: example/widget
    tag: {$version}
inputs:
  - key: db
    type: select
    required: true
    default: postgres
  - key: workspace_title
    type: text
    required: true
  - key: api_token
    type: secret
  - key: stripe_secret
    type: secret
{$envInputRequired}    env: STRIPE_SECRET
  - key: support_email
    type: text
    env: SUPPORT_EMAIL
settings:
  - key: WIDGET_THEME
    label: Theme
    help: UI theme
    type: string
    default: light
secrets:
  - name: app-secret
    kind: hex
    length: 32
    reuse_existing: true
requires:
  postgres:
    source: commons
{$appRequires}components:
  - name: widget
    resources:
      requests:
        cpu: 50m
        memory: 128Mi
hosts:
  - prefix: widget
    port: 8080
    paths: ["/"]
wiring:
  oidc:
    redirect_path: /auth/callback
    vars:
      client_id: OIDC_CLIENT_ID
      client_secret: OIDC_CLIENT_SECRET
      issuer: OIDC_ISSUER
      auth_url: OIDC_AUTH_URL
      token_url: OIDC_TOKEN_URL
      userinfo_url: OIDC_USERINFO_URL
      well_known: OIDC_WELL_KNOWN
      callback_url: OIDC_CALLBACK_URL
{$rbac}{$spa}  smtp:
    mode: env
backup:
  volumes:
    - claim: storage
      size: 3Gi
manifests:
  - file: manifests/shared.yaml
YAML;

    $manifest = <<<YAML
apiVersion: v1
kind: PersistentVolumeClaim
metadata:
  name: \${volume:storage.name}
  namespace: \${namespace}
  labels:
    \${labels_yaml}
spec:
  accessModes: [ReadWriteOnce]
  resources:
    requests:
      storage: \${volume:storage.size}
---
apiVersion: apps/v1
kind: Deployment
metadata:
  name: \${name}
  namespace: \${namespace}
  labels:
    \${labels_yaml}
spec:
  replicas: 1
  selector:
    matchLabels:
      app: \${name}
  template:
    metadata:
      labels:
        app: \${name}
    spec:
      containers:
        - name: widget
          image: \${image:app}
          envFrom:
            - configMapRef:
                name: \${defaults_configmap}
            - configMapRef:
                name: \${custom_env_configmap}
            - secretRef:
                name: \${custom_env_secret}
          env:
            - name: WIDGET_TITLE
              value: "\${input:workspace_title}"
            - name: DB_HOST
              value: \${requires.postgres.host}
            - name: DB_SSL_MODE
              value: \${requires.postgres.ssl_mode}
          ports:
            - containerPort: 8080
---
apiVersion: v1
kind: Service
metadata:
  name: \${name}
  namespace: \${namespace}
spec:
  selector:
    app: \${name}
  ports:
    - port: 8080
      targetPort: 8080
{$extraDeployment}
YAML;

    file_put_contents("{$base}/app.yaml", $appYaml);
    file_put_contents("{$base}/manifests/shared.yaml", $manifest);

    static $pool = [];
    $pool[] = $dir;

    return $base;
}

/** A Commons that offers Postgres and Redis, and login services that always succeed. */
function lifecycleCommonsFake(): void
{
    Process::fake([
        '*get configmap plex-commons*' => Process::result(output: (string) json_encode(['services' => ['postgres' => ['enabled' => true], 'redis' => ['enabled' => true]]])),
        '*' => Process::result(),
    ]);
    $ok = fn (): LoginResult => LoginResult::ok(LoginOwner::CLUSTER);
    app()->instance(CommonsAllocator::class, new CommonsAllocator(handlers: [
        'database' => new DatabaseHandler($ok),
        'redis' => new RedisHandler($ok),
        's3' => new StorageHandler($ok),
    ]));
}

test('app:install deploys idempotently, strips secret inputs from spec ConfigMap, and fails on missing required input', function (): void {
    lifecycleCommonsFake();
    $fake = FakeKubectl::install();
    $registry = FakeToolRegistry::install();
    $appDir = makeLifecycleApp(['extraWorker' => true]);

    // Missing required workspace_title under --no-interaction must throw MissingFlagException
    expect(fn () => $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --allow-undigested --no-interaction"))
        ->toThrow(MissingFlagException::class);

    $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --input=workspace_title=Acme --input=api_token=s3cr3t --custom-env=FOO=bar --custom-env-secret=SEC=val --allow-undigested --no-interaction --json")
        ->assertExitCode(0)
        ->expectsOutputToContain('"success":true');

    $credSecret = new ResourceRef('Secret', 'widget-credentials-widget-example-com', 'larakube-widget');
    $firstAppSecret = $fake->secretValue('larakube-widget', 'widget-credentials-widget-example-com', 'app-secret');
    $specCm = $fake->object(new ResourceRef('ConfigMap', 'widget-app-spec-widget-example-com', 'larakube-widget'));

    expect($firstAppSecret)->toBeString()->toHaveLength(32)
        ->and($fake->secretValue('larakube-widget', 'widget-custom-widget-example-com', 'SEC'))->toBe('val')
        ->and($specCm['data']['meta.json'])->toContain('"workspace_title":"Acme"')
        ->and($specCm['data']['meta.json'])->not->toContain('s3cr3t')
        ->and($registry->hasSlug('widget', 'widget-example-com'))->toBeTrue();

    // Idempotent second run keeps generated secret unchanged
    // Each step prints as it starts, so Cloud's run panel isn't empty while the install works.
    $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --input=workspace_title=Acme --allow-undigested --no-interaction")
        ->expectsOutputToContain('Preparing its settings')
        ->expectsOutputToContain('Applying its manifests')
        ->assertExitCode(0);

    expect($fake->secretValue('larakube-widget', 'widget-credentials-widget-example-com', 'app-secret'))->toBe($firstAppSecret);
});

test('an inputs file without an inputs section keeps its oidc and bindings sections out of the inputs', function (): void {
    lifecycleCommonsFake();
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();
    $appDir = makeLifecycleApp();

    $tmp = TemporaryDirectory::make()->deleteWhenDestroyed();
    $file = $tmp->path().'/inputs.json';
    file_put_contents($file, json_encode([
        'workspace_title' => 'Acme',
        'oidc' => ['provider' => 'external', 'issuer_url' => 'https://sso.example.com', 'client_id' => 'c', 'client_secret' => 's'],
    ]));

    $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --inputs-file={$file} --allow-undigested --no-interaction")
        ->assertExitCode(0);

    $meta = $fake->object(new ResourceRef('ConfigMap', 'widget-app-spec-widget-example-com', 'larakube-widget'))['data']['meta.json'];

    expect($meta)->toContain('"workspace_title":"Acme"')
        ->and($meta)->not->toContain('issuer_url')
        ->and($meta)->not->toContain('"oidc"');
});

test('app:install refuses a host another app already serves, before creating anything', function (): void {
    lifecycleCommonsFake();
    $fake = FakeKubectl::install()->with([
        'apiVersion' => 'networking.k8s.io/v1',
        'kind' => 'Ingress',
        'metadata' => ['name' => 'kuma-widget-example-com', 'namespace' => 'larakube-shared', 'labels' => [
            App\Support\Labels::TOOL => 'kuma', App\Support\Labels::INSTANCE => 'widget-example-com',
        ]],
        'spec' => ['rules' => [['host' => 'widget.example.com']]],
    ]);
    FakeToolRegistry::install();
    $appDir = makeLifecycleApp();

    $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --input=workspace_title=Acme --allow-undigested --no-interaction")
        ->expectsOutputToContain('widget.example.com is already used by kuma (widget-example-com)')
        ->assertExitCode(1);

    expect($fake->has(new ResourceRef('Namespace', 'larakube-widget', '')))->toBeFalse()
        ->and($fake->has(new ResourceRef('Secret', 'widget-credentials-widget-example-com', 'larakube-widget')))->toBeFalse();
});

test('app:update gates breaking upgrades behind --force, rebinds to external AWS RDS, and safely prunes removed Deployments without touching PVCs or Secrets', function (): void {
    lifecycleCommonsFake();
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();

    $v1Dir = makeLifecycleApp(['version' => '1.0.0', 'extraWorker' => true]);
    $v2Dir = makeLifecycleApp(['version' => '2.0.0', 'breaking' => true, 'extraWorker' => false]);

    $this->artisan("app:install local --path={$v1Dir} --domain=widget.example.com --input=workspace_title=Acme --allow-undigested --no-interaction")
        ->assertExitCode(0);

    expect($fake->has(new ResourceRef('Deployment', 'widget-widget-example-com-worker', 'larakube-widget')))->toBeTrue();

    // Write bindings override JSON file simulating switch from Commons Postgres -> AWS RDS
    $tmp = TemporaryDirectory::make()->deleteWhenDestroyed();
    $bindingsFile = $tmp->path().'/rds.json';
    file_put_contents($bindingsFile, json_encode([
        'bindings' => [
            'postgres' => [
                'source' => 'external',
                'host' => 'prod.xyz.us-east-1.rds.amazonaws.com',
                'port' => '5432',
                'database' => 'widget_prod',
                'user' => 'widget_user',
                'ssl_mode' => 'require',
                'password' => 'rds-pw-123',
            ],
        ],
    ]));

    // Breaking v2 fails without --force in non-interactive mode
    $this->artisan("app:update local --path={$v2Dir} --domain=widget.example.com --inputs-file={$bindingsFile} --allow-undigested --no-interaction --json")
        ->assertExitCode(1)
        ->expectsOutputToContain('--force');

    // With --force it upgrades, rebinds Deployment env to RDS, writes external password Secret, and prunes worker Deployment while preserving PVC + Secret
    $updateExit = Artisan::call('app:update', [
        'environment' => 'local',
        '--path' => $v2Dir,
        '--domain' => 'widget.example.com',
        '--inputs-file' => $bindingsFile,
        '--allow-undigested' => true,
        '--force' => true,
        '--no-interaction' => true,
        '--json' => true,
    ]);
    $updatePayload = json_decode(Artisan::output(), true);

    expect($updateExit)->toBe(0)
        ->and($updatePayload['version'] ?? null)->toBe('2.0.0')
        ->and($updatePayload['prunedResources'] ?? [])->toContain('deployment/widget-widget-example-com-worker');

    $dep = $fake->object(new ResourceRef('Deployment', 'widget-widget-example-com', 'larakube-widget'));
    $env = $dep['spec']['template']['spec']['containers'][0]['env'];

    expect($fake->has(new ResourceRef('Deployment', 'widget-widget-example-com-worker', 'larakube-widget')))->toBeFalse()
        ->and($fake->has(new ResourceRef('PersistentVolumeClaim', 'widget-storage-widget-example-com', 'larakube-widget')))->toBeTrue()
        ->and($fake->has(new ResourceRef('Secret', 'widget-credentials-widget-example-com', 'larakube-widget')))->toBeTrue()
        ->and($fake->secretValue('larakube-widget', 'widget-external-postgres-widget-example-com', 'password'))->toBe('rds-pw-123')
        ->and($env[1]['value'])->toBe('prod.xyz.us-east-1.rds.amazonaws.com')
        ->and($env[2]['value'])->toBe('require');

    // Removing the app NEVER deletes external RDS; --keep-data preserves PVC + Secrets
    $this->artisan('app:remove local --app=widget --domain=widget.example.com --keep-data --force --no-interaction --json')
        ->assertExitCode(0)
        ->expectsOutputToContain('"skippedExternalServices":["postgres"]');

    expect($fake->has(new ResourceRef('PersistentVolumeClaim', 'widget-storage-widget-example-com', 'larakube-widget')))->toBeTrue()
        ->and(ToolRegistry::on('kubectl')->hasSlug('widget', 'widget-example-com'))->toBeFalse();
});

test('a VPN-only data app ships its own Middleware, and app:update keeps it VPN-only', function (): void {
    lifecycleCommonsFake();
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();
    $appDir = makeLifecycleApp();

    $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --input=workspace_title=Acme --vpn-only --allow-undigested --no-interaction")
        ->assertExitCode(0);

    $middleware = new ResourceRef('Middleware', 'widget-vpn-only-widget-example-com', 'larakube-widget');
    $ingressRef = new ResourceRef('Ingress', 'widget-widget-example-com', 'larakube-widget');
    expect($fake->has($middleware))->toBeTrue()
        ->and($fake->object($ingressRef)['metadata']['annotations']['traefik.ingress.kubernetes.io/router.middlewares'] ?? '')
        ->toContain('widget-vpn-only-widget-example-com');

    // An update that doesn't mention the VPN must not make the app public.
    $this->artisan("app:update local --path={$appDir} --domain=widget.example.com --allow-undigested --force --no-interaction")
        ->assertExitCode(0);

    expect($fake->has($middleware))->toBeTrue()
        ->and($fake->object($ingressRef)['metadata']['annotations']['traefik.ingress.kubernetes.io/router.middlewares'] ?? '')
        ->toContain('widget-vpn-only-widget-example-com');
});

test('vpn:wire and vpn:unwire switch a data app on and off the VPN through its saved inputs', function (): void {
    lifecycleCommonsFake();
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();
    $appDir = makeLifecycleApp();
    // vpn:wire re-renders the installed release from the local cache.
    $cached = home_path('.larakube/apps/widget/1.0.0');
    (new Illuminate\Filesystem\Filesystem)->copyDirectory($appDir, $cached);
    // A real release pins its images by digest.
    file_put_contents("{$cached}/app.yaml", str_replace(
        "    tag: 1.0.0\n",
        "    tag: 1.0.0\n    digest: \"sha256:".str_repeat('a', 64)."\"\n",
        (string) file_get_contents("{$cached}/app.yaml"),
    ));

    $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --input=workspace_title=Acme --allow-undigested --no-interaction")
        ->assertExitCode(0);
    $middleware = new ResourceRef('Middleware', 'widget-vpn-only-widget-example-com', 'larakube-widget');
    expect($fake->has($middleware))->toBeFalse();

    // Artisan::call, not $this->artisan(): the nested app:update swaps the mocked output.
    expect(Artisan::call('vpn:wire', ['environment' => 'local', '--tool' => 'widget', '--force' => true, '--no-interaction' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('Widget is now restricted to NetBird VPN peers only')
        ->and($fake->has($middleware))->toBeTrue();

    expect(Artisan::call('vpn:unwire', ['environment' => 'local', '--tool' => 'widget', '--force' => true, '--no-interaction' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('Widget is reachable without the VPN again')
        ->and($fake->has($middleware))->toBeFalse();
});

test('wiring SMTP restarts every component of a data app, and unwiring deletes its Secret', function (): void {
    lifecycleCommonsFake();
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();
    $appDir = makeLifecycleApp(['extraWorker' => true]);
    $spec = AppSpec::fromDirectory($appDir);
    $spec = AppSpec::fromYaml(str_replace(
        "components:\n  - name: widget\n",
        "components:\n  - name: widget\n  - name: widget-worker\n",
        (string) file_get_contents("{$appDir}/app.yaml"),
    ), $appDir);
    $manager = app(AppLifecycleManager::class);
    $kubectl = Kubectl::forContext('larakube-test');

    $manager->wireSmtp($kubectl, $spec, 'widget-example-com', 'larakube-widget', ['host' => 'mail.example.com', 'port' => '465', 'user' => 'bot@example.com', 'password' => 'pw']);

    $restarts = array_values(array_filter($fake->calls(), fn (array $args): bool => in_array('restart', $args, true)));
    expect($fake->secretValue('larakube-widget', 'widget-smtp-widget-example-com', 'SMTP_HOST'))->toBe('mail.example.com')
        ->and(array_map(fn (array $args): string => (string) collect($args)->first(fn (string $a): bool => str_starts_with($a, 'deployment/')), $restarts))
        ->toBe(['deployment/widget-widget-example-com', 'deployment/widget-worker-widget-example-com']);

    $manager->unwire($kubectl, $spec, 'widget-example-com', 'larakube-widget', 'smtp');
    expect($fake->has(new ResourceRef('Secret', 'widget-smtp-widget-example-com', 'larakube-widget')))->toBeFalse();
});

test('mail:wire, sso:wire and vpn:wire name an unknown tool, whether built-in or data', function (string $command): void {
    FakeKubectl::install();
    FakeToolRegistry::install();

    $this->artisan("{$command} local --tool=not-installed --force --no-interaction")
        ->expectsOutputToContain("Unknown tool 'not-installed'");
})->with(['sso:wire', 'vpn:wire', 'vpn:unwire', 'sso:unwire', 'mail:unwire']);

test('SMTP static values are written whether a package puts them beside vars or inside it', function (string $smtpYaml): void {
    FakeKubectl::install();
    $spec = AppSpec::fromYaml(<<<YAML
schema: 1
name: Photon
slug: photon
version: 1.4.0
category: media
description: Photo gallery
namespace: larakube-shared
images:
  photon:
    repository: example/photon
    tag: 1.4.0
components:
  - name: photon
manifests:
  - file: manifests/shared.yaml
wiring:
  smtp:
{$smtpYaml}
YAML);

    $wired = app(AppLifecycleManager::class)->wireSmtp(
        Kubectl::forContext('larakube-test'),
        $spec,
        'mail-example-com',
        'larakube-shared',
        ['host' => 'smtp.example.com', 'port' => '465', 'user' => 'mailer', 'password' => 'pw'],
        restart: false,
    );

    expect($wired['data'])->toMatchArray(['PHOTON_MAIL_SECURE' => 'true', 'SMTP_HOST' => 'smtp.example.com']);
})->with([
    'beside vars' => ["    static:\n      PHOTON_MAIL_SECURE: \"true\"\n    vars:\n      host: SMTP_HOST"],
    'inside vars' => ["    vars:\n      host: SMTP_HOST\n      static:\n        PHOTON_MAIL_SECURE: \"true\""],
]);

test('SMTP email_url mode writes one URL with the login encoded, plus the sender address', function (): void {
    FakeKubectl::install();
    $spec = AppSpec::fromYaml(<<<'YAML'
schema: 1
name: Beacon
slug: beacon
version: 1.0.0
category: devops
description: Error tracking
namespace: larakube-shared
images:
  beacon:
    repository: example/beacon
    tag: 1.0.0
components:
  - name: beacon
manifests:
  - file: manifests/shared.yaml
wiring:
  smtp:
    mode: email_url
    vars:
      from: DEFAULT_FROM_EMAIL
YAML);

    $wired = app(AppLifecycleManager::class)->wireSmtp(
        Kubectl::forContext('larakube-test'),
        $spec,
        'errors-example-com',
        'larakube-shared',
        ['host' => 'smtp.example.com', 'port' => '465', 'user' => 'errors@example.com', 'password' => 'p@ss/word', 'from' => 'errors@example.com'],
        restart: false,
    );

    expect($wired['data'])->toBe([
        'EMAIL_URL' => 'smtp+ssl://errors%40example.com:p%40ss%2Fword@smtp.example.com:465',
        'DEFAULT_FROM_EMAIL' => 'errors@example.com',
    ]);
});

test('sso:wire registers a data app in Zitadel with its package redirect path and writes the login into its own Secret', function (): void {
    lifecycleCommonsFake();
    ssoRegistered();
    $fake = FakeKubectl::install();
    $zitadelNs = App\Enums\ClusterTool::ZITADEL->namespace();
    $fake->with(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'zitadel-sso-example-com', 'namespace' => $zitadelNs]])
        ->with(['apiVersion' => 'v1', 'kind' => 'Secret', 'metadata' => ['name' => 'zitadel-secrets-sso-example-com', 'namespace' => $zitadelNs], 'data' => ['machine-pat' => base64_encode('zitadel-pat')]]);
    Saloon\Laravel\Facades\Saloon::fake([
        App\Http\Integrations\Zitadel\Requests\SearchProjectsRequest::class => Saloon\Http\Faking\MockResponse::make(['result' => []]),
        App\Http\Integrations\Zitadel\Requests\CreateProjectRequest::class => Saloon\Http\Faking\MockResponse::make(['id' => 'proj-1']),
        App\Http\Integrations\Zitadel\Requests\SearchProjectAppsRequest::class => Saloon\Http\Faking\MockResponse::make(['result' => []]),
        App\Http\Integrations\Zitadel\Requests\CreateOidcAppRequest::class => Saloon\Http\Faking\MockResponse::make(['appId' => 'app-1', 'clientId' => 'cid-1', 'clientSecret' => 'csecret-1']),
    ]);
    $appDir = makeLifecycleApp();

    $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --input=workspace_title=Acme --allow-undigested --no-interaction")
        ->assertExitCode(0);

    $this->artisan('sso:wire local --tool=widget --force --no-interaction')
        ->assertExitCode(0)
        ->expectsOutputToContain('Widget now signs in through Zitadel');

    Saloon\Laravel\Facades\Saloon::assertSent(fn ($request) => $request instanceof App\Http\Integrations\Zitadel\Requests\CreateOidcAppRequest
        && $request->body()->get('redirectUris') === ['https://widget.example.com/auth/callback']);
    expect($fake->secretValue('larakube-widget', 'widget-oidc-widget-example-com', 'OIDC_CLIENT_ID'))->toBe('cid-1')
        ->and($fake->secretValue('larakube-widget', 'widget-oidc-widget-example-com', 'OIDC_WELL_KNOWN'))->toBe('https://sso.test/.well-known/openid-configuration')
        ->and($fake->secretValue('larakube-widget', 'widget-oidc-widget-example-com', 'OIDC_CALLBACK_URL'))->toBe('https://widget.example.com/auth/callback')
        ->and($fake->secretValue($zitadelNs, 'widget-sso-widget-example-com', 'app-id'))->toBe('app-1');
});

test('sso:wire registers a browser app as a public client with its extra redirect and sign-out paths', function (): void {
    lifecycleCommonsFake();
    ssoRegistered();
    $fake = FakeKubectl::install();
    $zitadelNs = App\Enums\ClusterTool::ZITADEL->namespace();
    $fake->with(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'zitadel-sso-example-com', 'namespace' => $zitadelNs]])
        ->with(['apiVersion' => 'v1', 'kind' => 'Secret', 'metadata' => ['name' => 'zitadel-secrets-sso-example-com', 'namespace' => $zitadelNs], 'data' => ['machine-pat' => base64_encode('zitadel-pat')]]);
    Saloon\Laravel\Facades\Saloon::fake([
        App\Http\Integrations\Zitadel\Requests\SearchProjectsRequest::class => Saloon\Http\Faking\MockResponse::make(['result' => []]),
        App\Http\Integrations\Zitadel\Requests\CreateProjectRequest::class => Saloon\Http\Faking\MockResponse::make(['id' => 'proj-1']),
        App\Http\Integrations\Zitadel\Requests\SearchProjectAppsRequest::class => Saloon\Http\Faking\MockResponse::make(['result' => []]),
        App\Http\Integrations\Zitadel\Requests\CreateOidcAppRequest::class => Saloon\Http\Faking\MockResponse::make(['appId' => 'app-1', 'clientId' => 'cid-1']),
    ]);
    $appDir = makeLifecycleApp(['spa' => true]);

    $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --input=workspace_title=Acme --allow-undigested --no-interaction")
        ->assertExitCode(0);
    $this->artisan('sso:wire local --tool=widget --force --no-interaction')->assertExitCode(0);

    Saloon\Laravel\Facades\Saloon::assertSent(fn ($request) => $request instanceof App\Http\Integrations\Zitadel\Requests\CreateOidcAppRequest
        && $request->body()->get('redirectUris') === ['https://widget.example.com/auth/callback', 'https://widget.example.com/silent-renew.html']
        && $request->body()->get('postLogoutRedirectUris') === ['https://widget.example.com/']
        && $request->body()->get('authMethodType') === 'OIDC_AUTH_METHOD_TYPE_NONE');
    expect($fake->secretValue('larakube-widget', 'widget-oidc-widget-example-com', 'OIDC_CLIENT_ID'))->toBe('cid-1');
});

/** Zitadel fakes for wiring a role-gated data app: its own project, the role check, the claim Action and its roles. */
function lifecycleGatedZitadelFakes(array $overrides = []): void
{
    Saloon\Laravel\Facades\Saloon::fake($overrides + [
        App\Http\Integrations\Zitadel\Requests\SearchProjectsRequest::class => Saloon\Http\Faking\MockResponse::make(['result' => []]),
        App\Http\Integrations\Zitadel\Requests\CreateProjectRequest::class => Saloon\Http\Faking\MockResponse::make(['id' => 'proj-widget']),
        App\Http\Integrations\Zitadel\Requests\GetProjectRequest::class => Saloon\Http\Faking\MockResponse::make(['project' => ['id' => 'proj-widget', 'name' => 'widget-widget-example-com', 'projectRoleAssertion' => true, 'projectRoleCheck' => true]]),
        App\Http\Integrations\Zitadel\Requests\UpdateProjectRequest::class => Saloon\Http\Faking\MockResponse::make([]),
        App\Http\Integrations\Zitadel\Requests\SearchActionsRequest::class => Saloon\Http\Faking\MockResponse::make(['result' => []]),
        App\Http\Integrations\Zitadel\Requests\CreateActionRequest::class => Saloon\Http\Faking\MockResponse::make(['id' => 'action-1']),
        App\Http\Integrations\Zitadel\Requests\GetFlowRequest::class => Saloon\Http\Faking\MockResponse::make(['flow' => ['triggerActions' => []]]),
        App\Http\Integrations\Zitadel\Requests\SetFlowTriggerActionsRequest::class => Saloon\Http\Faking\MockResponse::make([]),
        App\Http\Integrations\Zitadel\Requests\SearchProjectRolesRequest::class => Saloon\Http\Faking\MockResponse::make(['result' => []]),
        App\Http\Integrations\Zitadel\Requests\CreateProjectRoleRequest::class => Saloon\Http\Faking\MockResponse::make([]),
        App\Http\Integrations\Zitadel\Requests\SearchProjectAppsRequest::class => Saloon\Http\Faking\MockResponse::make(['result' => []]),
        App\Http\Integrations\Zitadel\Requests\GetProjectAppRequest::class => Saloon\Http\Faking\MockResponse::make(['app' => ['oidcConfig' => ['redirectUris' => ['https://widget.example.com/auth/callback']]]]),
        App\Http\Integrations\Zitadel\Requests\CreateOidcAppRequest::class => Saloon\Http\Faking\MockResponse::make(['appId' => 'app-2', 'clientId' => 'cid-2', 'clientSecret' => 'csecret-2']),
        App\Http\Integrations\Zitadel\Requests\SearchUsersRequest::class => Saloon\Http\Faking\MockResponse::make(['result' => [['userId' => 'uid-1']]]),
        App\Http\Integrations\Zitadel\Requests\SearchUserGrantsRequest::class => Saloon\Http\Faking\MockResponse::make(['result' => [['id' => 'grant-1', 'roleKeys' => ['widget-user']]]]),
        App\Http\Integrations\Zitadel\Requests\CreateUserGrantRequest::class => Saloon\Http\Faking\MockResponse::make([]),
        App\Http\Integrations\Zitadel\Requests\UpdateUserGrantRequest::class => Saloon\Http\Faking\MockResponse::make([]),
        App\Http\Integrations\Zitadel\Requests\DeleteUserGrantRequest::class => Saloon\Http\Faking\MockResponse::make([]),
    ]);
}

/** Installs the widget app with rbac_roles and Zitadel, returning the fake cluster. */
function lifecycleInstallGatedWidget(?FakeKubectl $fake = null): FakeKubectl
{
    lifecycleCommonsFake();
    ssoRegistered();
    $fake ??= FakeKubectl::install();
    $zitadelNs = App\Enums\ClusterTool::ZITADEL->namespace();
    $fake->with(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'zitadel-sso-example-com', 'namespace' => $zitadelNs]])
        ->with(['apiVersion' => 'v1', 'kind' => 'Secret', 'metadata' => ['name' => 'zitadel-secrets-sso-example-com', 'namespace' => $zitadelNs], 'data' => ['machine-pat' => base64_encode('zitadel-pat')]]);
    $appDir = makeLifecycleApp(['rbac' => true]);
    test()->artisan("app:install local --path={$appDir} --domain=widget.example.com --input=workspace_title=Acme --allow-undigested --no-interaction")
        ->assertExitCode(0);

    return $fake;
}

test('sso:wire gives an app with rbac_roles its own Zitadel project, with the role check on and its roles made', function (): void {
    $fake = lifecycleInstallGatedWidget();
    lifecycleGatedZitadelFakes();

    $this->artisan('sso:wire local --tool=widget --force --no-interaction')
        ->assertExitCode(0)
        ->expectsOutputToContain('login is denied until you grant a role')
        ->expectsOutputToContain('larakube sso:grant --tool=widget');

    $zitadelNs = App\Enums\ClusterTool::ZITADEL->namespace();
    Saloon\Laravel\Facades\Saloon::assertSent(fn ($r) => $r instanceof App\Http\Integrations\Zitadel\Requests\CreateProjectRequest && $r->body()->get('name') === 'widget-widget-example-com');
    Saloon\Laravel\Facades\Saloon::assertSent(fn ($r) => $r instanceof App\Http\Integrations\Zitadel\Requests\CreateProjectRoleRequest && $r->body()->get('roleKey') === 'widget-user');
    Saloon\Laravel\Facades\Saloon::assertSent(fn ($r) => $r instanceof App\Http\Integrations\Zitadel\Requests\CreateOidcAppRequest && str_contains($r->resolveEndpoint(), 'proj-widget'));
    expect($fake->secretValue($zitadelNs, 'widget-sso-widget-example-com', 'project-id'))->toBe('proj-widget')
        ->and($fake->secretValue($zitadelNs, 'widget-sso-widget-example-com', 'owns-project'))->toBe('true');
});

test('sso:wire never adopts the shared project an app was wired to before it had roles', function (): void {
    $fake = lifecycleInstallGatedWidget();
    $zitadelNs = App\Enums\ClusterTool::ZITADEL->namespace();
    $fake->with(['apiVersion' => 'v1', 'kind' => 'Secret', 'metadata' => ['name' => 'widget-sso-widget-example-com', 'namespace' => $zitadelNs], 'data' => [
        'project-id' => base64_encode('proj-shared'), 'app-id' => base64_encode('app-1'),
        'client-id' => base64_encode('cid-1'), 'client-secret' => base64_encode('csecret-1'),
    ]]);
    lifecycleGatedZitadelFakes();

    $this->artisan('sso:wire local --tool=widget --force --no-interaction')->assertExitCode(0);

    Saloon\Laravel\Facades\Saloon::assertNotSent(fn ($r) => $r instanceof App\Http\Integrations\Zitadel\Requests\UpdateProjectRequest && str_contains($r->resolveEndpoint(), 'proj-shared'));
    Saloon\Laravel\Facades\Saloon::assertNotSent(fn ($r) => $r instanceof App\Http\Integrations\Zitadel\Requests\GetProjectRequest && str_contains($r->resolveEndpoint(), 'proj-shared'));
    expect($fake->secretValue($zitadelNs, 'widget-sso-widget-example-com', 'project-id'))->toBe('proj-widget')
        ->and($fake->secretValue($zitadelNs, 'widget-sso-widget-example-com', 'client-id'))->toBe('cid-2');
});

test('sso:grant and sso:revoke act on an installed app\'s own project', function (): void {
    lifecycleInstallGatedWidget();
    lifecycleGatedZitadelFakes();

    $this->artisan('sso:grant local --tool=widget --role=widget-user --email=ops@example.com --no-interaction')
        ->assertExitCode(0)
        ->expectsOutputToContain("Granted 'widget-user' to ops@example.com");
    Saloon\Laravel\Facades\Saloon::assertSent(fn ($r) => $r instanceof App\Http\Integrations\Zitadel\Requests\SearchProjectsRequest
        && str_contains(json_encode($r->body()->all()) ?: '', 'widget-widget-example-com'));

    $this->artisan('sso:revoke local --role=widget-user --email=ops@example.com --force --no-interaction')
        ->assertExitCode(0)
        ->expectsOutputToContain('Revoked [widget-user]');
});

test('sso:grant refuses an app role the package does not define', function (): void {
    lifecycleInstallGatedWidget();
    lifecycleGatedZitadelFakes();

    $this->artisan('sso:grant local --tool=widget --role=widget-admin --email=ops@example.com --no-interaction')
        ->assertExitCode(1)
        ->expectsOutputToContain("'widget-admin' isn't a role Widget defines");
});

test('hard requires.app refuses install before Namespace creation when no provider is installed', function (): void {
    lifecycleCommonsFake();
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();
    $appDir = makeLifecycleApp([
        'appRequires' => "    - provides: oidc_provider\n      hard: true",
    ]);

    $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --input=workspace_title=Acme --allow-undigested --no-interaction")
        ->assertExitCode(1)
        ->expectsOutputToContain('needs single sign-on (OIDC); install Zitadel first');

    expect($fake->has(new ResourceRef('Namespace', 'larakube-widget', '')))->toBeFalse();
});

test('hard requires.app succeeds when Zitadel, a providing data app, or external OIDC is present', function (): void {
    lifecycleCommonsFake();
    ssoRegistered();
    $fake = FakeKubectl::install();
    $zitadelNs = App\Enums\ClusterTool::ZITADEL->namespace();
    $fake->with(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'zitadel-sso-example-com', 'namespace' => $zitadelNs]])
        ->with(['apiVersion' => 'v1', 'kind' => 'Secret', 'metadata' => ['name' => 'zitadel-secrets-sso-example-com', 'namespace' => $zitadelNs], 'data' => ['machine-pat' => base64_encode('zitadel-pat')]]);
    Saloon\Laravel\Facades\Saloon::fake([
        App\Http\Integrations\Zitadel\Requests\SearchProjectsRequest::class => Saloon\Http\Faking\MockResponse::make(['result' => []]),
        App\Http\Integrations\Zitadel\Requests\CreateProjectRequest::class => Saloon\Http\Faking\MockResponse::make(['id' => 'proj-1']),
        App\Http\Integrations\Zitadel\Requests\SearchProjectAppsRequest::class => Saloon\Http\Faking\MockResponse::make(['result' => []]),
        App\Http\Integrations\Zitadel\Requests\CreateOidcAppRequest::class => Saloon\Http\Faking\MockResponse::make(['appId' => 'app-1', 'clientId' => 'cid-1', 'clientSecret' => 'csec-1']),
    ]);
    $appDir = makeLifecycleApp([
        'appRequires' => "    - provides: oidc_provider\n      hard: true",
    ]);

    $zitadelFile = tempnam(sys_get_temp_dir(), 'zitadel-');
    file_put_contents($zitadelFile, json_encode([
        'inputs' => ['workspace_title' => 'Acme'],
        'oidc' => ['provider' => 'zitadel'],
    ]));
    try {
        $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --inputs-file={$zitadelFile} --allow-undigested --no-interaction")
            ->assertExitCode(0);
    } finally {
        @unlink($zitadelFile);
    }

    // Also accepts external OIDC credentials without Zitadel in the registry.
    FakeToolRegistry::install();
    Illuminate\Support\Facades\Http::fake([
        'https://idp.example.com/.well-known/openid-configuration' => Illuminate\Support\Facades\Http::response([
            'authorization_endpoint' => 'https://idp.example.com/auth',
            'token_endpoint' => 'https://idp.example.com/token',
            'userinfo_endpoint' => 'https://idp.example.com/userinfo',
        ]),
    ]);
    $inputsFile = tempnam(sys_get_temp_dir(), 'oidc-');
    file_put_contents($inputsFile, json_encode([
        'inputs' => ['workspace_title' => 'Acme'],
        'oidc' => ['provider' => 'external', 'issuer_url' => 'https://idp.example.com', 'client_id' => 'ext-id', 'client_secret' => 'ext-sec'],
    ]));
    try {
        $this->artisan("app:install local --path={$appDir} --domain=widget-ext.example.com --inputs-file={$inputsFile} --allow-undigested --no-interaction")
            ->assertExitCode(0);
    } finally {
        @unlink($inputsFile);
    }

    // And accepts an installed data app that declares `provides.oidc_provider`.
    $idpDir = TemporaryDirectory::make()->deleteWhenDestroyed()->path();
    mkdir("{$idpDir}/manifests", 0755, true);
    $idpYaml = <<<'YAML'
schema: 1
name: Custom IdP
slug: custom-idp
version: 1.0.0
category: security
description: Test OIDC provider
images:
  app:
    repository: example/idp
    tag: 1.0.0
provides:
  oidc_provider: {}
components:
  - name: custom-idp
    resources:
      requests:
        cpu: 50m
        memory: 128Mi
manifests:
  - file: manifests/shared.yaml
YAML;
    file_put_contents("{$idpDir}/app.yaml", $idpYaml);
    file_put_contents("{$idpDir}/manifests/shared.yaml", "apiVersion: v1\nkind: ConfigMap\nmetadata:\n  name: idp\n  namespace: \${namespace}\ndata:\n  ok: \"1\"\n");
    $this->artisan("app:install local --path={$idpDir} --domain=idp.example.com --allow-undigested --no-interaction")
        ->assertExitCode(0);

    expect(app(App\Apps\InstalledDataApps::class)->hasCapability('kubectl', 'oidc_provider'))->toBeTrue();
});

test('soft requires.app allows install when missing and emits a note', function (): void {
    lifecycleCommonsFake();
    FakeKubectl::install();
    FakeToolRegistry::install();
    $appDir = makeLifecycleApp([
        'appRequires' => "    - provides: jmap\n      hard: false",
    ]);

    $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --input=workspace_title=Acme --allow-undigested --no-interaction")
        ->assertExitCode(0)
        ->expectsOutputToContain('works with mail (JMAP); install Stalwart to enable it');
});

test('app:install enforces cluster-type flag when ports exist on non-local env and preserves topology on update', function (): void {
    lifecycleCommonsFake();
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();

    $tempDir = TemporaryDirectory::make()->deleteWhenDestroyed();
    $dir = $tempDir->path();
    mkdir("{$dir}/manifests", 0755, true);
    file_put_contents("{$dir}/app.yaml", <<<'YAML'
schema: 1
name: Voice
slug: voice
version: 1.0.0
category: communication
description: Voice test app
images:
  app:
    repository: example/voice
    tag: 1.0.0
components:
  - name: voice
    resources:
      requests:
        cpu: 50m
        memory: 64Mi
ports:
  - name: media
    protocol: udp
    port: 7882
    component: voice
manifests:
  - file: manifests/app.yaml
YAML);
    file_put_contents("{$dir}/manifests/app.yaml", <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
  labels:
    ${labels_yaml}
spec:
  replicas: 1
  selector:
    matchLabels:
      app: ${name}
  template:
    metadata:
      labels:
        app: ${name}
    spec:
      containers:
        - name: voice
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
YAML);

    $origCwd = getcwd();
    $emptyTemp = TemporaryDirectory::make()->deleteWhenDestroyed();
    $emptyCwd = $emptyTemp->path();
    chdir($emptyCwd);
    try {
        expect(fn () => $this->artisan("app:install production --path={$dir} --domain=voice.example.com --context=kiri --allow-undigested --no-interaction"))
            ->toThrow(MissingFlagException::class);
    } finally {
        if (is_string($origCwd)) {
            chdir($origCwd);
        }
    }

    $this->artisan("app:install production --path={$dir} --domain=voice.example.com --context=kiri --cluster-type=managed --cloud-provider=eks --skip-firewall --allow-undigested --no-interaction")
        ->assertExitCode(0);

    $specCm = json_decode((string) ($fake->object(new ResourceRef('ConfigMap', 'voice-app-spec-voice-example-com', 'larakube-voice'))['data']['meta.json'] ?? '{}'), true);
    expect($specCm['clusterType'] ?? null)->toBe('managed')
        ->and($specCm['cloudProvider'] ?? null)->toBe('eks');

    $this->artisan("app:update production --app=voice --path={$dir} --domain=voice.example.com --context=kiri --allow-undigested --no-interaction")
        ->assertExitCode(0);

    $svc = $fake->object(new ResourceRef('Service', 'voice-ports-voice-example-com', 'larakube-voice'));
    expect($svc['spec']['type'] ?? null)->toBe('LoadBalancer')
        ->and($svc['metadata']['annotations']['service.beta.kubernetes.io/aws-load-balancer-type'] ?? null)->toBe('nlb');
});

test('app:install recreates and waits for setup Job, and fails with pod logs if a step fails', function (): void {
    lifecycleCommonsFake();
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();

    $temp = TemporaryDirectory::make()->deleteWhenDestroyed();
    $dir = $temp->path();
    mkdir("{$dir}/manifests", 0755, true);
    file_put_contents("{$dir}/app.yaml", <<<'YAML'
schema: 1
name: Mailer
slug: mailer
version: 1.0.0
category: communication
description: Setup job test app
images:
  app:
    repository: example/mailer
    tag: 1.0.0
secrets:
  - name: api-key
    kind: hex
components:
  - name: mailer
    resources:
      requests:
        cpu: 50m
        memory: 64Mi
setup:
  - name: seed-domain
    method: POST
    path: /api/domains
    auth:
      scheme: bearer
      secret_key: api-key
    body:
      name: ${host}
    skip_when:
      method: GET
      path: /api/domains/${host}
      status: 200
manifests:
  - file: manifests/app.yaml
YAML);
    file_put_contents("{$dir}/manifests/app.yaml", <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
  labels:
    ${labels_yaml}
spec:
  replicas: 1
  selector:
    matchLabels:
      app: ${name}
  template:
    metadata:
      labels:
        app: ${name}
    spec:
      containers:
        - name: mailer
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
YAML);

    $this->artisan("app:install local --path={$dir} --domain=mail.example.com --allow-undigested --no-interaction")
        ->assertExitCode(0)
        ->expectsOutputToContain('Installed Mailer');

    $deleteCalls = array_filter(
        $fake->calls(),
        fn (array $args): bool => ($args[0] ?? '') === 'delete' && in_array('job/mailer-setup-mail-example-com', $args, true),
    );
    expect($deleteCalls)->not->toBeEmpty()
        ->and($fake->object(new ResourceRef('Job', 'mailer-setup-mail-example-com', 'larakube-mailer')))->not->toBeNull();

    $fake->failJob('larakube-mailer', 'mailer-setup-mail-example-com', '[fail] seed-domain (HTTP 500): internal error');
    $this->artisan("app:install local --path={$dir} --domain=mail.example.com --allow-undigested --no-interaction")
        ->assertExitCode(1)
        ->expectsOutputToContain('[fail] seed-domain (HTTP 500): internal error');
});

function makePlatformApp(string $version = '1.0.0', bool $sharedClusterRole = false): string
{
    $temp = TemporaryDirectory::make()->deleteWhenDestroyed();
    $dir = $temp->path();
    mkdir("{$dir}/manifests", 0755, true);

    $rbacYaml = $sharedClusterRole
        ? <<<'YAML'
apiVersion: rbac.authorization.k8s.io/v1
kind: ClusterRole
metadata:
  name: shared-plat
rules: []
---
apiVersion: rbac.authorization.k8s.io/v1
kind: ClusterRoleBinding
metadata:
  name: ${name}
roleRef:
  apiGroup: rbac.authorization.k8s.io
  kind: ClusterRole
  name: shared-plat
subjects:
  - kind: ServiceAccount
    name: ${name}
    namespace: ${namespace}
---
YAML
        : '';

    $exceptions = $sharedClusterRole
        ? "exceptions:\n  - kind: ClusterRole\n    reason: Shared role.\n  - kind: ClusterRoleBinding\n    reason: Instance binding.\n"
        : '';

    file_put_contents("{$dir}/app.yaml", <<<YAML
schema: 1
name: Plat
slug: plat
version: {$version}
category: infrastructure
description: Critical platform test app
namespace: larakube-shared
images:
  app:
    repository: example/plat
    tag: {$version}
provides:
  dns: {}
{$exceptions}components:
  - name: plat
    resources:
      requests:
        cpu: 10m
        memory: 32Mi
hosts: []
manifests:
  - file: manifests/app.yaml
YAML);

    file_put_contents("{$dir}/manifests/app.yaml", <<<YAML
{$rbacYaml}
apiVersion: apps/v1
kind: Deployment
metadata:
  name: \${name}
  namespace: \${namespace}
  labels:
    \${labels_yaml}
spec:
  replicas: 1
  selector:
    matchLabels:
      app: \${name}
  template:
    metadata:
      labels:
        app: \${name}
    spec:
      containers:
        - name: plat
          image: \${image:app}
          envFrom:
            - configMapRef:
                name: \${custom_env_configmap}
            - secretRef:
                name: \${custom_env_secret}
YAML);

    static $pool = [];
    $pool[] = $temp;

    return $dir;
}

test('app:install supports headless packages with hosts: [] and custom --instance', function (): void {
    $fake = FakeKubectl::install();
    $registry = FakeToolRegistry::install();
    $dir = makePlatformApp('1.0.0');

    $this->artisan("app:install production --path={$dir} --instance=my-group --context=kiri --allow-undigested --no-interaction")
        ->assertExitCode(0)
        ->expectsOutputToContain('Installed Plat v1.0.0 (larakube-shared).')
        ->doesntExpectOutputToContain('at https://');

    expect($registry->entryBySlug('plat', 'my-group'))->not->toBeNull()
        ->and($fake->has(new ResourceRef('Deployment', 'plat-my-group', 'larakube-shared')))->toBeTrue();
});

test('app:update refuses critical platform packages without --approve-critical even when --force is passed', function (): void {
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();
    $v1 = makePlatformApp('1.0.0');
    $v2 = makePlatformApp('1.1.0');

    $this->artisan("app:install production --path={$v1} --instance=main --context=kiri --allow-undigested --no-interaction")
        ->assertExitCode(0);

    $this->artisan("app:update production --path={$v2} --domain=main --context=kiri --force --allow-undigested --no-interaction")
        ->assertExitCode(1)
        ->expectsOutputToContain('--approve-critical');

    $specCm = json_decode((string) ($fake->object(new ResourceRef('ConfigMap', 'plat-app-spec-main', 'larakube-shared'))['data']['meta.json'] ?? '{}'), true);
    expect($specCm['version'] ?? null)->toBe('1.0.0');

    $this->artisan("app:update production --path={$v2} --domain=main --context=kiri --approve-critical --allow-undigested --no-interaction")
        ->assertExitCode(0);

    $updatedCm = json_decode((string) ($fake->object(new ResourceRef('ConfigMap', 'plat-app-spec-main', 'larakube-shared'))['data']['meta.json'] ?? '{}'), true);
    expect($updatedCm['version'] ?? null)->toBe('1.1.0');
});

test('app:update aborts critical platform update when existing workload is unhealthy before apply', function (): void {
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();
    $v1 = makePlatformApp('1.0.0');
    $v2 = makePlatformApp('1.1.0');

    $this->artisan("app:install production --path={$v1} --instance=main --context=kiri --allow-undigested --no-interaction")
        ->assertExitCode(0);

    $deploy = $fake->object(new ResourceRef('Deployment', 'plat-main', 'larakube-shared'));
    $deploy['status'] = ['replicas' => 1, 'readyReplicas' => 0];
    $fake->with($deploy);

    $this->artisan("app:update production --path={$v2} --domain=main --context=kiri --approve-critical --allow-undigested --no-interaction")
        ->assertExitCode(1)
        ->expectsOutputToContain('is unhealthy (0/1 ready)');

    $specCm = json_decode((string) ($fake->object(new ResourceRef('ConfigMap', 'plat-app-spec-main', 'larakube-shared'))['data']['meta.json'] ?? '{}'), true);
    expect($specCm['version'] ?? null)->toBe('1.0.0');
});

test('app:update fails critical platform update when rollout health check fails without advancing recorded version', function (): void {
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();
    $v1 = makePlatformApp('1.0.0');
    $v2 = makePlatformApp('1.1.0');

    $this->artisan("app:install production --path={$v1} --instance=main --context=kiri --allow-undigested --no-interaction")
        ->assertExitCode(0);

    $fake->failRollout('larakube-shared', 'Deployment', 'plat-main', 'deadline exceeded');

    $this->artisan("app:update production --path={$v2} --domain=main --context=kiri --approve-critical --allow-undigested --no-interaction")
        ->assertExitCode(1)
        ->expectsOutputToContain('failed health check');

    $specCm = json_decode((string) ($fake->object(new ResourceRef('ConfigMap', 'plat-app-spec-main', 'larakube-shared'))['data']['meta.json'] ?? '{}'), true);
    expect($specCm['version'] ?? null)->toBe('1.0.0');
});

test('AppLifecycleManager::remove preserves shared ClusterRole while sibling instances remain and deletes it on last instance', function (): void {
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();
    $dir = makePlatformApp('1.0.0', sharedClusterRole: true);

    $this->artisan("app:install production --path={$dir} --instance=group-a --context=kiri --allow-undigested --no-interaction")
        ->assertExitCode(0);
    $this->artisan("app:install production --path={$dir} --instance=group-b --context=kiri --allow-undigested --no-interaction")
        ->assertExitCode(0);

    $manager = app(AppLifecycleManager::class);
    $cluster = Kubectl::forContext('kiri');

    $manager->remove($cluster, 'plat', 'group-a', 'larakube-shared', 'plat-app-spec-group-a');
    expect($fake->has(new ResourceRef('Deployment', 'plat-group-a', 'larakube-shared')))->toBeFalse()
        ->and($fake->has(new ResourceRef('ClusterRoleBinding', 'plat-group-a', 'larakube-shared')))->toBeFalse()
        ->and($fake->has(new ResourceRef('ClusterRole', 'shared-plat', 'larakube-shared')))->toBeTrue();

    $manager->remove($cluster, 'plat', 'group-b', 'larakube-shared', 'plat-app-spec-group-b');
    expect($fake->has(new ResourceRef('ClusterRole', 'shared-plat', 'larakube-shared')))->toBeFalse();
});

test('an input that names an env key becomes the app\'s custom env, never a saved input', function (): void {
    lifecycleCommonsFake();
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();
    $appDir = makeLifecycleApp(['envInputRequired' => true]);

    $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --input=workspace_title=Acme --input=stripe_secret=sk_live_x --input=support_email=help@example.com --allow-undigested --no-interaction")
        ->assertExitCode(0);

    $meta = $fake->object(new ResourceRef('ConfigMap', 'widget-app-spec-widget-example-com', 'larakube-widget'))['data']['meta.json'];
    $custom = $fake->object(new ResourceRef('ConfigMap', 'widget-custom-widget-example-com', 'larakube-widget'));

    expect($fake->secretValue('larakube-widget', 'widget-custom-widget-example-com', 'STRIPE_SECRET'))->toBe('sk_live_x')
        ->and($custom['data']['SUPPORT_EMAIL'])->toBe('help@example.com')
        ->and($meta)->not->toContain('sk_live_x')
        ->and($meta)->not->toContain('stripe_secret')
        ->and($meta)->not->toContain('help@example.com');

    // Reinstalling finds the secret on the cluster, so it isn't asked for again.
    $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --input=workspace_title=Acme --allow-undigested --no-interaction")
        ->assertExitCode(0);
    expect($fake->secretValue('larakube-widget', 'widget-custom-widget-example-com', 'STRIPE_SECRET'))->toBe('sk_live_x');
});

test('a required env input missing from the run and the cluster stops the install', function (): void {
    lifecycleCommonsFake();
    FakeKubectl::install();
    FakeToolRegistry::install();
    $appDir = makeLifecycleApp(['envInputRequired' => true]);

    expect(fn () => $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --input=workspace_title=Acme --allow-undigested --no-interaction"))
        ->toThrow(MissingFlagException::class, 'stripe_secret');
});

test('app:update finds the install by its own record when the shared registry is out of reach', function (): void {
    // A deploy-only credential (cluster:grant --deployer) can't read larakube-tools-registry.
    lifecycleCommonsFake();
    $fake = FakeKubectl::install();
    $registry = FakeToolRegistry::install();
    $appDir = makeLifecycleApp();

    $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --input=workspace_title=Acme --allow-undigested --no-interaction")
        ->assertExitCode(0);

    $registry->stored = [];

    $this->artisan("app:update local --path={$appDir} --domain=widget.example.com --allow-undigested --force --no-interaction")
        ->assertExitCode(0);

    expect($fake->has(new ResourceRef('Deployment', 'widget-widget-example-com', 'larakube-widget')))->toBeTrue()
        ->and($registry->stored)->toBeEmpty();
});

test('without a host, an install the registry does not list is still refused', function (): void {
    lifecycleCommonsFake();
    FakeKubectl::install();
    FakeToolRegistry::install();
    $appDir = makeLifecycleApp();

    $this->artisan("app:update local --path={$appDir} --allow-undigested --force --no-interaction")
        ->expectsOutputToContain("App 'widget' is not registered on this cluster.")
        ->assertExitCode(1);
});
