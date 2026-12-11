<?php

use App\Apps\AppLifecycleManager;
use App\Apps\AppSpec;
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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeKubectl;
use Tests\Support\FakeToolRegistry;

function makeLifecycleApp(array $opts = []): string
{
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    $base = $dir->path();
    mkdir("{$base}/manifests", 0755, true);

    $version = $opts['version'] ?? '1.0.0';
    $breaking = ($opts['breaking'] ?? false) ? "breaking: true\nupgrade_notes: Back up before upgrading to 2.0.\n" : '';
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
components:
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
  smtp:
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
    $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --input=workspace_title=Acme --allow-undigested --no-interaction")
        ->assertExitCode(0);

    expect($fake->secretValue('larakube-widget', 'widget-credentials-widget-example-com', 'app-secret'))->toBe($firstAppSecret);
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

test('app:wire configures external Okta OIDC via discovery and displays Redirect URI, and wires SMTP', function (): void {
    lifecycleCommonsFake();
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();
    Http::fake([
        'https://corp.okta.com/.well-known/openid-configuration' => Http::response([
            'issuer' => 'https://corp.okta.com',
            'authorization_endpoint' => 'https://corp.okta.com/oauth2/v1/authorize',
            'token_endpoint' => 'https://corp.okta.com/oauth2/v1/token',
            'userinfo_endpoint' => 'https://corp.okta.com/oauth2/v1/userinfo',
        ], 200),
    ]);

    $appDir = makeLifecycleApp();
    $this->artisan("app:install local --path={$appDir} --domain=widget.example.com --input=workspace_title=Acme --allow-undigested --no-interaction")
        ->assertExitCode(0);

    $tmp = TemporaryDirectory::make()->deleteWhenDestroyed();
    $oidcFile = $tmp->path().'/oidc.json';
    file_put_contents($oidcFile, json_encode([
        'issuer_url' => 'https://corp.okta.com',
        'client_id' => 'okta-client-1',
        'client_secret' => 'okta-secret-1',
    ]));

    $smtpFile = $tmp->path().'/smtp.json';
    file_put_contents($smtpFile, json_encode([
        'host' => 'smtp.example.com',
        'port' => '465',
        'user' => 'bot@example.com',
        'password' => 'smtp-pw',
        'from' => 'Widget <noreply@example.com>',
    ]));

    $this->artisan("app:wire local --app=widget --capability=oidc --provider=external --inputs-file={$oidcFile} --json")
        ->assertExitCode(0)
        ->expectsOutputToContain('"redirectUri":"https://widget.example.com/auth/callback"');

    expect($fake->secretValue('larakube-widget', 'widget-oidc-widget-example-com', 'OIDC_AUTH_URL'))
        ->toBe('https://corp.okta.com/oauth2/v1/authorize');

    $this->artisan("app:wire local --app=widget --capability=smtp --inputs-file={$smtpFile} --json")
        ->assertExitCode(0);

    expect($fake->secretValue('larakube-widget', 'widget-smtp-widget-example-com', 'SMTP_HOST'))
        ->toBe('smtp.example.com');
});

test('app:export scaffolds starter app.yaml for built-in pilot tools', function (): void {
    $out = TemporaryDirectory::make()->deleteWhenDestroyed()->path().'/exported';

    $this->artisan("app:export n8n --output={$out}")->assertExitCode(0);

    expect("{$out}/app.yaml")->toBeFile()
        ->and("{$out}/manifests/shared.yaml")->toBeFile()
        ->and(file_get_contents("{$out}/app.yaml"))->toContain('slug: n8n')
        ->and(file_get_contents("{$out}/app.yaml"))->toContain('N8N_UNVERIFIED_PACKAGES_ENABLED');
});

test('SMTP static values are written whether a package puts them beside vars or, as published n8n and Kutt do, inside it', function (string $slug, array $static): void {
    FakeKubectl::install();
    $appsRoot = dirname(base_path()).'/cloud/database/data/apps';
    if (! is_dir("{$appsRoot}/{$slug}")) {
        $this->markTestSkipped('Cloud app packages directory not present.');
    }

    $wired = app(AppLifecycleManager::class)->wireSmtp(
        Kubectl::forContext('larakube-test'),
        AppSpec::fromDirectory("{$appsRoot}/{$slug}"),
        'mail-example-com',
        'larakube-shared',
        ['host' => 'smtp.example.com', 'port' => '465', 'user' => 'mailer', 'password' => 'pw'],
        restart: false,
    );

    expect($wired['data'])->toMatchArray($static);
})->with([
    'inside vars (n8n 2.47.7)' => ['n8n', ['N8N_EMAIL_MODE' => 'smtp', 'N8N_SMTP_SSL' => 'true', 'N8N_SMTP_STARTTLS' => 'false']],
    'inside vars (Kutt 3.2.6)' => ['kutt', ['MAIL_SECURE' => 'true']],
    'beside vars (Planka)' => ['planka', ['SMTP_SECURE' => 'true']],
]);
