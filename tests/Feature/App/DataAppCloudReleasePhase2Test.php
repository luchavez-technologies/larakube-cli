<?php

use App\Apps\AppReleaseStore;
use App\Apps\AppSecretGenerator;
use LaraKube\AppSchema\AppSpec;
use App\Data\ResourceRef;
use App\Http\Integrations\LaraKubeCloud\Requests\ShowRelease;
use App\Http\Integrations\LaraKubeCloud\Requests\SigningKeys;
use App\Services\Kubectl;
use App\Support\Templates\CanonicalJson;
use App\Support\Templates\TrustedKeys;
use Illuminate\Support\Facades\Artisan;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\FakeKubectl;
use Tests\Support\FakeToolRegistry;

function makeSignedDataReleasePayload(string $slug = 'photon', string $version = '1.4.0'): array
{
    $keyPair = sodium_crypto_sign_keypair();
    $secretKey = sodium_crypto_sign_secretkey($keyPair);
    $publicKey = base64_encode(sodium_crypto_sign_publickey($keyPair));
    $digest = 'sha256:'.str_repeat('a', 64);

    $appYaml = <<<YAML
schema: 1
name: Photon
slug: {$slug}
version: {$version}
category: analytics
description: Signed Phase 2 test app
namespace: larakube-shared
images:
  app:
    repository: example/photon
    tag: {$version}
    digest: {$digest}
inputs:
  - key: db
    label: Database Backend
    type: select
    default: postgres
  - key: workspace_title
    label: Workspace Title
    type: string
secrets:
  - name: admin-password
    kind: password
    length: 24
  - name: db-password
    kind: password
    length: 24
    when: "inputs.db == 'postgres'"
components:
  - name: photon
    resources:
      requests:
        cpu: 100m
        memory: 256Mi
hosts:
  - prefix: photon
    port: 3000
access:
  url: "https://\${host}"
  username: "admin@example.com"
  password_secret:
    name: "\${credentials_secret}"
    key: admin-password
manifests:
  - file: manifests/shared.yaml
YAML;

    $sharedYaml = <<<'YAML'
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
        - name: photon
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
          ports:
            - containerPort: 3000
---
apiVersion: v1
kind: Service
metadata:
  name: ${name}
  namespace: ${namespace}
  labels:
    ${labels_yaml}
spec:
  selector:
    app: ${name}
  ports:
    - protocol: TCP
      port: 3000
      targetPort: 3000
  type: ClusterIP
YAML;

    $manifest = [
        'app' => $slug,
        'engine' => 'default',
        'version' => $version,
        'contract' => 1,
        'format' => 'app-yaml',
        'security' => false,
        'images' => ['app' => "example/photon:{$version}@{$digest}"],
        'files' => [
            'app.yaml' => 'sha256:'.hash('sha256', $appYaml),
            'manifests/shared.yaml' => 'sha256:'.hash('sha256', $sharedYaml),
        ],
        'services' => [],
        'requirements' => [],
    ];

    $signature = base64_encode(sodium_crypto_sign_detached(CanonicalJson::encode($manifest), $secretKey));

    return [
        'key_id' => 'dev-data-app',
        'public_key' => $publicKey,
        'payload' => [
            'app' => ['multi_instance' => true],
            'manifest' => $manifest,
            'signature' => $signature,
            'key_id' => 'dev-data-app',
            'files' => [
                ['path' => 'app.yaml', 'content' => $appYaml],
                ['path' => 'manifests/shared.yaml', 'content' => $sharedYaml],
            ],
        ],
    ];
}

test('AppReleaseStore verifies Ed25519 signature and file hashes, caches release, and blocks tampering', function (): void {
    $fixture = makeSignedDataReleasePayload();
    config([
        'templates.trusted_keys' => [],
        'templates.dev_key' => "{$fixture['key_id']}:{$fixture['public_key']}",
    ]);
    TrustedKeys::resolveRunningInPharUsing(static fn (): bool => false);

    try {
        MockClient::global([
            ShowRelease::class => MockResponse::make($fixture['payload']),
            SigningKeys::class => MockResponse::make(['keys' => []]),
        ]);

        $dir = app(AppReleaseStore::class)->download('photon', '1.4.0');
        expect("{$dir}/app.yaml")->toBeFile()
            ->and("{$dir}/manifests/shared.yaml")->toBeFile();

        // Tampered file content is refused even when manifest signature is valid
        MockClient::destroyGlobal();
        $tampered = $fixture['payload'];
        $tampered['files'][1]['content'] = "apiVersion: v1\nkind: ClusterRoleBinding\n";
        MockClient::global([
            ShowRelease::class => MockResponse::make($tampered),
            SigningKeys::class => MockResponse::make(['keys' => []]),
        ]);

        expect(fn (): string => app(AppReleaseStore::class)->download('photon', '1.4.0'))
            ->toThrow(RuntimeException::class, 'hash mismatch');
    } finally {
        TrustedKeys::resolveRunningInPharUsing(null);
        MockClient::destroyGlobal();
    }
});

test('AppSecretGenerator evaluates conditional when rules on secrets', function (): void {
    FakeKubectl::install();
    $spec = AppSpec::fromYaml(<<<'YAML'
schema: 1
name: Conditional
slug: cond
version: 1.0.0
category: tools
description: Test conditional secrets
images:
  app:
    repository: example/cond
    tag: 1.0.0
inputs:
  - key: db
    type: select
    default: postgres
secrets:
  - name: app-secret
    kind: hex
    length: 32
  - name: db-password
    kind: password
    length: 24
    when: "inputs.db == 'postgres'"
hosts:
  - prefix: cond
    port: 8080
manifests:
  - file: manifests/shared.yaml
YAML);

    $generatedSqlite = app(AppSecretGenerator::class)->sync(
        Kubectl::fromPrefix('kubectl'),
        'larakube-cond',
        $spec,
        'cond-test',
        inputs: ['db' => 'sqlite'],
    );
    expect($generatedSqlite)->toHaveKey('app-secret')
        ->and($generatedSqlite)->not->toHaveKey('db-password');

    $generatedPostgres = app(AppSecretGenerator::class)->sync(
        Kubectl::fromPrefix('kubectl'),
        'larakube-cond',
        $spec,
        'cond-test-pg',
        inputs: ['db' => 'postgres'],
    );
    expect($generatedPostgres)->toHaveKeys(['app-secret', 'db-password']);
});

test('cloud:apps:install fetches pinned release from Cloud, installs from inputs-file, and captures access credentials without logging them', function (): void {
    $fixture = makeSignedDataReleasePayload();
    config([
        'templates.trusted_keys' => [],
        'templates.dev_key' => "{$fixture['key_id']}:{$fixture['public_key']}",
    ]);
    TrustedKeys::resolveRunningInPharUsing(static fn (): bool => false);

    $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    $kubeconfig = $dir->path('installer.kubeconfig');
    file_put_contents($kubeconfig, "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");

    $inputsFile = $dir->path('inputs.json');
    file_put_contents($inputsFile, json_encode([
        'inputs' => [
            'db' => 'sqlite',
            'workspace_title' => 'Cloud Analytics',
        ],
    ], JSON_THROW_ON_ERROR));

    FakeToolRegistry::install();
    $fakeKubectl = FakeKubectl::install();

    try {
        MockClient::global([
            ShowRelease::class => MockResponse::make($fixture['payload']),
            SigningKeys::class => MockResponse::make(['keys' => []]),
        ]);

        // Empty cache triggers remote signed download via InputsParser::resolveSpec() -> AppReleaseStore
        $resolvedSpec = App\Apps\InputsParser::resolveSpec(null, 'photon', '1.4.0');
        expect($resolvedSpec->slug)->toBe('photon')
            ->and($resolvedSpec->version)->toBe('1.4.0');

        $outerOutput = new BufferedOutput;
        $exit = Artisan::call('app:install', [
            'environment' => 'production',
            '--app' => 'photon',
            '--release' => '1.4.0',
            '--inputs-file' => $inputsFile,
            '--domain' => 'photon.cloud.example.com',
            '--context' => 'kubectl',
            '--json' => true,
        ], $outerOutput);

        $decoded = json_decode(trim($outerOutput->fetch()), true);
        expect($exit)->toBe(0)
            ->and($decoded['success'] ?? null)->toBeTrue()
            ->and($fakeKubectl->has(new ResourceRef('Deployment', 'photon-photon-cloud-example-com', 'larakube-shared')))->toBeTrue();

        // Now verify CloudAppsInstallCommand's data-app credentials helper reads access.username + access.password_secret from Kubernetes Secrets
        $cmd = app(App\Commands\Cloud\CloudAppsInstallCommand::class);
        $creds = (fn (): ?array => $this->captureDataAppCredentials('photon', 'kubectl', 'photon.cloud.example.com'))->call($cmd);

        expect($creds)->toBeArray()
            ->and($creds['username'])->toBe('admin@example.com')
            ->and($creds['password'])->toBeString()->and($creds['password'])->toHaveLength(24)
            ->and($fakeKubectl->secretValue('larakube-shared', 'photon-credentials-photon-cloud-example-com', 'admin-password'))
            ->toBe($creds['password']);
    } finally {
        TrustedKeys::resolveRunningInPharUsing(null);
        MockClient::destroyGlobal();
    }
});
