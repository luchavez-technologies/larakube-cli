<?php

use App\Apps\AppLifecycleManager;
use App\Apps\ManifestRenderer;
use App\Apps\RenderContext;
use App\Services\Kubectl;
use App\Services\PlexService;
use Illuminate\Support\Facades\Process;
use LaraKube\AppSchema\AppSpec;

function loadPlexPackageSpec(object $test): AppSpec
{
    $dir = dirname(__DIR__, 3).'/cloud/database/data/apps/plex';
    if (! is_dir($dir)) {
        $test->markTestSkipped('cloud/database/data/apps/plex is not present.');
    }

    return AppSpec::fromYaml(
        (string) file_get_contents("{$dir}/app.yaml"),
        $dir,
    );
}

test('Cloud plex data package renders pooler, monitoring exporters, and unescaped bash scripts', function (): void {
    $spec = loadPlexPackageSpec($this);

    $rendered = app(ManifestRenderer::class)->render($spec, new RenderContext(
        host: '',
        instance: 'plex',
        environment: 'production',
        inputs: [
            'postgres' => true,
            'postgres_pooler' => true,
            'postgres_pooler_mode' => 'transaction',
            'postgres_pooler_pool_size' => '20',
            'postgres_pooler_max_clients' => '400',
            'redis' => true,
            'seaweedfs' => true,
            'seaweedfs_host' => 's3.example.com',
            'with_monitoring' => true,
        ],
    ));

    expect($rendered->yaml)
        ->toContain('name: pgbouncer')
        ->toContain('name: postgres-primary')
        ->toContain('targetPort: 6432')
        ->toContain('name: postgres-exporter')
        ->toContain('name: redis-exporter')
        ->toContain('${ADMIN_PASSWORD:-}')
        ->toContain('${S3_ACCESS_KEY}')
        ->toContain('host: s3.example.com')
        ->not->toContain('$${');
});

test('AppLifecycleManager installs fresh Plex Commons, creates plex-admin and plex-registry, and writes plex-commons', function (): void {
    Process::preventStrayProcesses();
    $appliedYaml = '';
    Process::fake([
        '*get configmap larakube-registry*' => Process::result(exitCode: 1),
        '*larakube-tools-registry*' => Process::result(),
        '*get configmap plex-commons*' => Process::result(exitCode: 1),
        '*get configmap/postgres-app-spec-plex*' => Process::result(exitCode: 1),
        '*get configmap/postgres-custom-plex*' => Process::result(exitCode: 1),
        '*get secret/postgres-custom-plex*' => Process::result(exitCode: 1),
        '*get secret/plex-admin*' => Process::result(exitCode: 1),
        '*get configmap/plex-registry*' => Process::result(exitCode: 1),
        '*get ingress --all-namespaces*' => Process::result(output: json_encode(['items' => []])),
        '*rollout status*' => Process::result(),
        '*apply*' => function ($process) use (&$appliedYaml) {
            $stdin = (string) ($process->input ?? '');
            if (str_contains($stdin, 'kind: Deployment')) {
                $appliedYaml = $stdin;
            }

            return Process::result();
        },
    ]);

    $spec = loadPlexPackageSpec($this);

    $summary = app(AppLifecycleManager::class)->install(
        kubectl: Kubectl::forContext('test-ctx'),
        spec: $spec,
        context: new RenderContext(
            host: '',
            instance: 'plex',
            environment: 'production',
            inputs: ['plex_services' => 'postgres,redis'],
        ),
    );

    expect($summary['namespace'])->toBe(PlexService::NAMESPACE)
        ->and($appliedYaml)->toContain('name: postgres')
        ->and($appliedYaml)->toContain('name: redis')
        ->and($appliedYaml)->toContain('${ADMIN_PASSWORD:-}');

    Process::assertRan(function ($process): bool {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;
        $stdin = (string) ($process->input ?? '');

        return str_contains($cmd, 'apply') && str_contains($stdin, '"name":"plex-admin"');
    });
    Process::assertRan(function ($process): bool {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;
        $stdin = (string) ($process->input ?? '');

        return str_contains($cmd, 'apply') && str_contains($stdin, '"name":"plex-registry"');
    });
    Process::assertRan(function ($process): bool {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;
        $stdin = (string) ($process->input ?? '');

        return str_contains($cmd, 'apply') && str_contains($stdin, '"name":"plex-commons"') && str_contains($stdin, 'commons.json');
    });
});

test('AppLifecycleManager adds SeaweedFS to an existing Commons without pruning Postgres or rotating POSTGRES_PASSWORD', function (): void {
    Process::preventStrayProcesses();
    $existingSpec = (new PlexService('test-ctx'))->defaultCommonsSpec();
    $appliedYaml = '';

    Process::fake([
        '*get configmap larakube-registry*' => Process::result(exitCode: 1),
        '*larakube-tools-registry*' => Process::result(),
        '*get configmap plex-commons*' => Process::result(output: json_encode($existingSpec)),
        '*get configmap/postgres-app-spec-plex*' => Process::result(exitCode: 1),
        '*get configmap/postgres-custom-plex*' => Process::result(exitCode: 1),
        '*get secret/postgres-custom-plex*' => Process::result(exitCode: 1),
        '*get secret/plex-admin*' => Process::result(output: json_encode([
            'apiVersion' => 'v1',
            'kind' => 'Secret',
            'data' => [
                'POSTGRES_PASSWORD' => base64_encode('keep-existing-pg'),
                'MYSQL_ROOT_PASSWORD' => base64_encode('keep-mysql'),
                'MEILI_MASTER_KEY' => base64_encode('keep-meili'),
                'GARAGE_RPC_SECRET' => base64_encode('keep-garage'),
            ],
        ])),
        '*patch secret plex-admin*' => Process::result(),
        '*get configmap/plex-registry*' => Process::result(output: json_encode(['apiVersion' => 'v1', 'kind' => 'ConfigMap'])),
        '*get ingress --all-namespaces*' => Process::result(output: json_encode(['items' => []])),
        '*rollout status*' => Process::result(),
        '*apply*' => function ($process) use (&$appliedYaml) {
            $stdin = (string) ($process->input ?? '');
            if (str_contains($stdin, 'kind: Deployment')) {
                $appliedYaml = $stdin;
            }

            return Process::result();
        },
    ]);

    $spec = loadPlexPackageSpec($this);

    app(AppLifecycleManager::class)->install(
        kubectl: Kubectl::forContext('test-ctx'),
        spec: $spec,
        context: new RenderContext(
            host: '',
            instance: 'plex',
            environment: 'production',
            inputs: ['plex_services' => 'seaweedfs'],
        ),
    );

    expect($appliedYaml)
        ->toContain('name: postgres')
        ->toContain('name: redis')
        ->toContain('name: seaweedfs')
        ->toContain('${S3_ACCESS_KEY}');

    Process::assertRan(function ($process): bool {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;
        $stdin = (string) ($process->input ?? '');

        return str_contains($cmd, 'patch secret plex-admin')
            && str_contains($stdin, 'S3_ACCESS_KEY')
            && ! str_contains($stdin, 'POSTGRES_PASSWORD');
    });
});

test('AppLifecycleManager bootstraps Garage layout and commons-admin key when garage is enabled', function (): void {
    Process::preventStrayProcesses();
    Process::fake([
        '*get configmap larakube-registry*' => Process::result(exitCode: 1),
        '*larakube-tools-registry*' => Process::result(),
        '*get configmap plex-commons*' => Process::result(exitCode: 1),
        '*get configmap/postgres-app-spec-plex*' => Process::result(exitCode: 1),
        '*get configmap/postgres-custom-plex*' => Process::result(exitCode: 1),
        '*get secret/postgres-custom-plex*' => Process::result(exitCode: 1),
        '*get secret/plex-admin*' => Process::result(exitCode: 1),
        '*get configmap/plex-registry*' => Process::result(exitCode: 1),
        '*get ingress --all-namespaces*' => Process::result(output: json_encode(['items' => []])),
        '*rollout status*' => Process::result(),
        '*exec*deploy/garage*/garage bucket list*' => Process::result(exitCode: 1, errorOutput: 'layout not ready'),
        '*exec*deploy/garage*/garage status*' => Process::result(output: "==== HEALTHY NODES ====\nabcdef0123456789  garage-0\n"),
        '*exec*deploy/garage*/garage layout assign*' => Process::result(output: 'assigned'),
        '*exec*deploy/garage*/garage layout apply*' => Process::result(output: 'applied'),
        '*exec*deploy/garage*/garage key list*' => Process::result(output: ''),
        '*exec*deploy/garage*/garage key create commons-admin*' => Process::result(output: "Key ID: GK123456\nSecret key: sec987654\n"),
        '*get secret plex-admin*' => Process::result(output: ''),
        '*patch secret plex-admin*' => Process::result(),
        '*apply*' => Process::result(),
    ]);

    $spec = loadPlexPackageSpec($this);

    app(AppLifecycleManager::class)->install(
        kubectl: Kubectl::forContext('test-ctx'),
        spec: $spec,
        context: new RenderContext(
            host: '',
            instance: 'plex',
            environment: 'production',
            inputs: ['plex_services' => 'garage'],
        ),
    );

    Process::assertRan(fn ($process): bool => str_contains(implode(' ', (array) $process->command), 'layout apply'));
    Process::assertRan(fn ($process): bool => str_contains(implode(' ', (array) $process->command), 'key create commons-admin'));
    Process::assertRan(fn ($process): bool => str_contains(implode(' ', (array) $process->command), 'patch secret plex-admin') && str_contains((string) ($process->input ?? ''), base64_encode('GK123456')));
});

test('AppLifecycleManager rejects unknown Plex Commons service names', function (): void {
    Process::preventStrayProcesses();
    Process::fake([
        '*apply*' => Process::result(),
        '*get configmap plex-commons*' => Process::result(exitCode: 1),
        '*get configmap/postgres-app-spec-plex*' => Process::result(exitCode: 1),
        '*get ingress --all-namespaces*' => Process::result(output: json_encode(['items' => []])),
    ]);

    $spec = loadPlexPackageSpec($this);

    expect(fn () => app(AppLifecycleManager::class)->install(
        kubectl: Kubectl::forContext('test-ctx'),
        spec: $spec,
        context: new RenderContext(
            host: '',
            instance: 'plex',
            environment: 'production',
            inputs: ['plex_services' => 'postgres,mongodb'],
        ),
    ))->toThrow(InvalidArgumentException::class, 'Unknown Plex Commons service');
});

test('AppLifecycleManager blocks Plex Commons update when an existing Commons workload is unhealthy', function (): void {
    Process::preventStrayProcesses();
    $dir = dirname(__DIR__, 3).'/cloud/database/data/apps/plex';
    $spec = loadPlexPackageSpec($this);
    $priorMetaPayload = json_encode([
        'appliedResources' => [
            ['kind' => 'Deployment', 'name' => 'postgres', 'namespace' => PlexService::NAMESPACE],
        ],
    ]);

    Process::fake([
        '*get configmap/postgres-app-spec-plex*' => Process::result(output: json_encode([
            'apiVersion' => 'v1',
            'kind' => 'ConfigMap',
            'data' => [
                'spec.yaml' => (string) file_get_contents("{$dir}/app.yaml"),
                'meta.json' => $priorMetaPayload,
            ],
        ])),
        '*get deployment/postgres*' => Process::result(output: json_encode([
            'apiVersion' => 'apps/v1',
            'kind' => 'Deployment',
            'spec' => ['replicas' => 1],
            'status' => ['readyReplicas' => 0],
        ])),
        '*get ingress --all-namespaces*' => Process::result(output: json_encode(['items' => []])),
    ]);

    expect(fn () => app(AppLifecycleManager::class)->install(
        kubectl: Kubectl::forContext('test-ctx'),
        spec: $spec,
        context: new RenderContext(
            host: '',
            instance: 'plex',
            environment: 'production',
            inputs: ['plex_services' => 'postgres,redis'],
        ),
    ))->toThrow(RuntimeException::class, 'Deployment/postgres is unhealthy');
});
