<?php

use App\Apps\AppSecretGenerator;
use App\Apps\Commons\CommonsRequest;
use App\Apps\Commons\DatabaseHandler;
use App\Apps\ManifestRenderer;
use App\Apps\RenderContext;
use App\Data\ToolInstance;
use App\Enums\ClusterTool;
use App\Services\Kubectl;
use App\Services\PlexService;
use App\Traits\InteractsWithSso;
use Illuminate\Support\Facades\Process;
use LaraKube\AppSchema\AppSpec;
use Symfony\Component\Yaml\Yaml;

test('AppSecretGenerator generates complex passwords when complex is true and regenerates non-complex stored ones', function (): void {
    Process::preventStrayProcesses();
    Process::fake([
        '*get secret/zitadel-credentials-auth*' => Process::result(output: json_encode([
            'apiVersion' => 'v1',
            'kind' => 'Secret',
            'data' => [
                'admin-password' => base64_encode('alphanumericOnly123'),
            ],
        ])),
        '*apply*' => Process::result(),
    ]);

    $spec = AppSpec::fromYaml(Yaml::dump([
        'schema' => 1,
        'name' => 'Zitadel',
        'slug' => 'zitadel',
        'version' => '4.21.0',
        'category' => 'security',
        'namespace' => 'larakube-sso',
        'images' => ['zitadel' => ['repository' => 'ghcr.io/zitadel/zitadel', 'tag' => 'v4.21.0']],
        'secrets' => [
            ['name' => 'admin-password', 'kind' => 'password', 'length' => 20, 'complex' => true],
        ],
        'hosts' => [['prefix' => 'auth', 'port' => 8080]],
        'manifests' => [['file' => 'manifests/zitadel.yaml']],
    ]));

    $resolved = app(AppSecretGenerator::class)->sync(
        kubectl: Kubectl::forContext('test-ctx'),
        namespace: 'larakube-sso',
        spec: $spec,
        instance: 'auth',
    );

    expect($resolved['admin-password'])->not->toBe('alphanumericOnly123')
        ->and(AppSecretGenerator::isComplexPassword($resolved['admin-password']))->toBeTrue();
});

test('DatabaseHandler grants CREATEDB when requires.postgres.createdb is true', function (): void {
    Process::preventStrayProcesses();
    Process::fake([
        '*get configmap plex-registry*' => Process::result(exitCode: 1),
        '*create configmap plex-registry*' => Process::result(),
        '*apply*' => Process::result(),
        '*exec*' => Process::result(),
    ]);

    $spec = AppSpec::fromYaml(Yaml::dump([
        'schema' => 1,
        'name' => 'Zitadel',
        'slug' => 'zitadel',
        'version' => '4.21.0',
        'category' => 'security',
        'namespace' => 'larakube-sso',
        'images' => ['zitadel' => ['repository' => 'ghcr.io/zitadel/zitadel', 'tag' => 'v4.21.0']],
        'requires' => ['postgres' => ['source' => 'commons', 'createdb' => true]],
        'hosts' => [['prefix' => 'auth', 'port' => 8080]],
        'manifests' => [['file' => 'manifests/zitadel.yaml']],
    ]));

    $plex = new PlexService('kubectl --context test-ctx');

    $handler = new DatabaseHandler(static fn (): App\Services\Databases\LoginResult => App\Services\Databases\LoginResult::ok(App\Services\Databases\LoginOwner::CLUSTER));

    $handler->allocate(new CommonsRequest(
        key: 'postgres',
        service: 'postgres',
        spec: $spec,
        instance: 'auth',
        namespace: 'larakube-sso',
        plex: $plex,
        localCluster: false,
    ));

    Process::assertRan(function ($process): bool {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return str_contains($cmd, 'exec') && str_contains((string) $process->input, 'ALTER ROLE "zitadel_auth" CREATEDB;');
    });
});

test('Cloud zitadel data package renders cleanly with ManifestRenderer', function (): void {
    $dir = dirname(__DIR__, 3).'/cloud/database/data/apps/zitadel';
    if (! is_dir($dir)) {
        $this->markTestSkipped('cloud/database/data/apps/zitadel is not present.');
    }

    $spec = AppSpec::fromYaml(
        (string) file_get_contents("{$dir}/app.yaml"),
        $dir,
    );

    $rendered = app(ManifestRenderer::class)->render($spec, new RenderContext(
        host: 'auth.example.com',
        instance: 'auth',
        environment: 'production',
        inputs: ['admin_email' => 'admin@example.com', 'vpn_only' => false, 'proxied' => false],
        bindings: ['postgres' => [
            'host' => 'postgres.larakube-shared.svc.cluster.local',
            'port' => '5432',
            'database' => 'zitadel_auth',
            'user' => 'zitadel_auth',
            'ssl_mode' => 'disable',
            'password_secret_name' => 'zitadel-auth-credentials',
            'password_secret_key' => 'db-password',
        ]],
    ));

    expect($rendered->yaml)
        ->toContain('zitadel-init')
        ->toContain('pat-reader')
        ->toContain('ZITADEL_FIRSTINSTANCE_PATPATH')
        ->toContain('admin@example.com')
        ->toContain('zitadel-auth-credentials');
});

test('InteractsWithSso::readSsoSecret falls back to data-app credentials Secret', function (): void {
    Process::preventStrayProcesses();
    Process::fake([
        '*get secret*zitadel-secrets-auth*' => Process::result(exitCode: 1),
        '*get secret*zitadel-credentials-auth*' => Process::result(output: base64_encode('pat-from-data-app')),
    ]);

    $probe = new class
    {
        use InteractsWithSso;

        public function read(string $kubectl, string $ns, string $key): ?string
        {
            $this->ssoNamesOverride = ToolInstance::forInstance(ClusterTool::ZITADEL, 'auth');

            return $this->readSsoSecret($kubectl, $ns, $key);
        }
    };

    expect($probe->read('kubectl --context test-ctx', 'larakube-sso', 'machine-pat'))->toBe('pat-from-data-app');
});
