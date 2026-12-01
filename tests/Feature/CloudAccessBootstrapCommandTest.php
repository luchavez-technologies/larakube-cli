<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use LaravelZero\Framework\Commands\Command;
use Spatie\TemporaryDirectory\TemporaryDirectory;

test('cloud:access:bootstrap creates read-only access, optional Tier 3 installer SA, and discovers installed apps', function (): void {
    $directory = TemporaryDirectory::make();
    $caCert = "-----BEGIN CERTIFICATE-----\nTESTCA\n-----END CERTIFICATE-----\n";
    $kubeconfigPath = $directory->path('doks.kubeconfig');
    file_put_contents($kubeconfigPath, json_encode([
        'apiVersion' => 'v1',
        'kind' => 'Config',
        'current-context' => 'do-sgp1-cluster',
        'clusters' => [[
            'name' => 'do-sgp1-cluster',
            'cluster' => [
                'server' => 'https://abc123.k8s.ondigitalocean.com',
                'certificate-authority-data' => base64_encode($caCert),
            ],
        ]],
        'users' => [['name' => 'do-user', 'user' => ['token' => 'ephemeral-admin-token']]],
        'contexts' => [['name' => 'do-sgp1-cluster', 'context' => ['cluster' => 'do-sgp1-cluster', 'user' => 'do-user']]],
    ]));

    Process::preventStrayProcesses();
    Process::fake([
        '*current-context*' => Process::result(output: 'do-sgp1-cluster'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
        '*apply*' => Process::result(output: 'created'),
        '*Secret*' => Process::result(output: base64_encode('installer-sa-jwt')),
        '*jsonpath=*' => Process::result(output: base64_encode('installer-sa-jwt')),
        '*--raw=/version*' => Process::result(output: '{"gitVersion":"v1.31.1"}'),
        '*get nodes*' => Process::result(output: json_encode([
            'items' => [[
                'status' => [
                    'nodeInfo' => ['kubeletVersion' => 'v1.31.1'],
                    'addresses' => [['type' => 'ExternalIP', 'address' => '198.51.100.42']],
                ],
            ]],
        ])),
        '*get deployments,statefulsets*' => Process::result(output: json_encode([
            'items' => [
                ['metadata' => ['namespace' => 'larakube-shared', 'name' => 'mail-stalwart', 'labels' => ['app.kubernetes.io/component' => 'stalwart']]],
                ['metadata' => ['namespace' => 'larakube-secrets', 'name' => 'openbao', 'labels' => []]],
                ['metadata' => ['namespace' => 'larakube-plex', 'name' => 'postgres', 'labels' => []]],
            ],
        ])),
        '*get ingresses*' => Process::result(output: json_encode([
            'items' => [
                [
                    'metadata' => ['namespace' => 'larakube-shared', 'name' => 'mail-stalwart', 'labels' => ['app.kubernetes.io/component' => 'stalwart']],
                    'spec' => ['rules' => [['host' => 'mail.example.com']]],
                ],
                [
                    'metadata' => ['namespace' => 'larakube-secrets', 'name' => 'openbao', 'labels' => []],
                    'spec' => ['rules' => [['host' => 'secrets.example.com']]],
                ],
            ],
        ])),
    ]);

    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'cloud:access:connect {--context=} {--json}';

        public function handle(): int
        {
            $this->line((string) json_encode([
                'success' => true,
                'kubeconfig' => "apiVersion: v1\nkind: Config\n# read-only\n",
                'metrics' => true,
                'can' => ['list nodes'],
                'cannot' => ['get secrets'],
            ]));

            return 0;
        }
    });

    $exit = Artisan::call('cloud:access:bootstrap', [
        '--kubeconfig' => $kubeconfigPath,
        '--with-installer' => true,
        '--json' => true,
        '--no-interaction' => true,
    ]);

    $raw = trim(Artisan::output());
    $lines = preg_split('/\R/', $raw) ?: [];
    $result = (array) json_decode((string) end($lines), true);

    expect($result['success'] ?? null)->toBeTrue($raw)
        ->and($exit)->toBe(0)
        ->and($result['access']['metrics'])->toBeTrue()
        ->and($result['installerAccess']['subject'])->toBe('system:serviceaccount:larakube-access:larakube-cloud-installer')
        ->and($result['installerAccess']['kubeconfig'])->toContain('installer-sa-jwt')
        ->and($result['cluster']['api_host'])->toBe('abc123.k8s.ondigitalocean.com')
        ->and($result['cluster']['ip'])->toBe('198.51.100.42')
        ->and($result['installed_apps'])->toContain(['app' => 'stalwart', 'host' => 'mail.example.com'])
        ->and($result['installed_apps'])->toContain(['app' => 'openbao', 'host' => 'secrets.example.com'])
        ->and($result['installed_apps'])->toContain(['app' => 'plex', 'host' => null]);
});
