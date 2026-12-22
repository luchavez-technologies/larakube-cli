<?php

use App\Apps\AppLifecycleManager;
use App\Apps\ManifestRenderer;
use App\Apps\RenderContext;
use App\Data\ToolInstance;
use App\Enums\ClusterTool;
use App\Services\Kubectl;
use App\Traits\InteractsWithSecrets;
use Illuminate\Support\Facades\Process;
use LaraKube\AppSchema\AppSpec;

test('Cloud openbao data package renders cleanly with ManifestRenderer', function (): void {
    $dir = dirname(__DIR__, 3).'/cloud/database/data/apps/openbao';
    if (! is_dir($dir)) {
        $this->markTestSkipped('cloud/database/data/apps/openbao is not present.');
    }

    $spec = AppSpec::fromYaml(
        (string) file_get_contents("{$dir}/app.yaml"),
        $dir,
    );

    $rendered = app(ManifestRenderer::class)->render($spec, new RenderContext(
        host: 'secrets.example.com',
        instance: 'secrets',
        environment: 'production',
        inputs: ['vpn_only' => false, 'proxied' => false],
    ));

    expect($rendered->yaml)
        ->toContain('kind: ServiceAccount')
        ->toContain('system:auth-delegator')
        ->toContain('kind: PersistentVolumeClaim')
        ->toContain('bao.hcl')
        ->toContain('bao operator unseal')
        // The unseal key comes from the Secret OpenBao installed before the package already has.
        ->toContain('secretName: openbao-secrets-secrets')
        ->not->toContain('openbao-credentials-secrets');
});

test('AppLifecycleManager applies platform packages with --server-side', function (): void {
    Process::preventStrayProcesses();
    Process::fake([
        '*get configmap larakube-registry*' => Process::result(exitCode: 1),
        '*larakube-tools-registry*' => Process::result(),
        '*get configmap/openbao-app-spec-secrets*' => Process::result(exitCode: 1),
        '*get configmap/openbao-custom-secrets*' => Process::result(exitCode: 1),
        '*get secret/openbao-custom-secrets*' => Process::result(exitCode: 1),
        '*get ingress --all-namespaces*' => Process::result(output: json_encode(['items' => []])),
        '*patch configmap*' => Process::result(),
        '*get secret/openbao-secrets-secrets*' => Process::result(output: json_encode([
            'apiVersion' => 'v1',
            'kind' => 'Secret',
            'data' => [
                'root-token' => base64_encode('s.root'),
                'unseal-key' => base64_encode('unseal-1'),
            ],
        ])),
        '*rollout status*' => Process::result(),
        '*apply*--server-side*' => Process::result(),
        '*apply*' => Process::result(),
    ]);

    $dir = dirname(__DIR__, 3).'/cloud/database/data/apps/openbao';
    if (! is_dir($dir)) {
        $this->markTestSkipped('cloud/database/data/apps/openbao is not present.');
    }

    $spec = AppSpec::fromYaml(
        (string) file_get_contents("{$dir}/app.yaml"),
        $dir,
    );

    app(AppLifecycleManager::class)->install(
        kubectl: Kubectl::forContext('test-ctx'),
        spec: $spec,
        context: new RenderContext(
            host: 'secrets.example.com',
            instance: 'secrets',
            environment: 'production',
            inputs: ['vpn_only' => false, 'proxied' => false],
        ),
    );

    Process::assertRan(function ($process): bool {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return str_contains($cmd, 'apply') && str_contains($cmd, '--server-side');
    });
});

test('InteractsWithSecrets falls back to openbao-credentials-<instance> when legacy secret is absent', function (): void {
    Process::preventStrayProcesses();
    Process::fake([
        '*get secret/openbao-secrets-secrets*' => Process::result(exitCode: 1),
        '*get secret/openbao-credentials-secrets*' => Process::result(output: json_encode(['apiVersion' => 'v1', 'kind' => 'Secret'])),
        '*get secret*openbao-credentials-secrets*' => Process::result(output: base64_encode('s.data-app-root')),
    ]);

    $probe = new class
    {
        use InteractsWithSecrets;

        public function readToken(string $kubectl, string $ns): ?string
        {
            $this->secretsNamesOverride = ToolInstance::forInstance(ClusterTool::OPENBAO, 'secrets');

            return $this->readOpenBaoBootstrapSecret($kubectl, $ns, 'root-token');
        }
    };

    expect($probe->readToken('kubectl --context test-ctx', 'larakube-secrets'))->toBe('s.data-app-root');
});
