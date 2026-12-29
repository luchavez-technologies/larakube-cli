<?php

use App\Exceptions\MissingFlagException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use LaravelZero\Framework\Commands\Command;

test('cloud:attach requires flags when run non-interactively', function (): void {
    expect(fn () => Artisan::call('cloud:attach', ['--no-interaction' => true]))
        ->toThrow(MissingFlagException::class);
});

test('cloud:attach exchanges token, connects read-only SA, configures OIDC over SSH, and completes registration without sending admin kubeconfig', function (): void {
    Process::preventStrayProcesses();
    Process::fake([
        '*--minify*' => Process::result(output: 'https://203.0.113.50:6443'),
        '*ssh*' => Process::result(output: 'ok'),
        '*--raw=/readyz*' => Process::result(output: 'ok'),
        '*apply*' => Process::result(output: 'clusterrolebinding.rbac.authorization.k8s.io/larakube-cloud-installers created'),
        '*get nodes*' => Process::result(output: json_encode([
            'items' => [['status' => ['nodeInfo' => ['kubeletVersion' => 'v1.31.2+k3s1']]]],
        ])),
        '*get deployments,statefulsets*' => Process::result(output: json_encode([
            'items' => [['metadata' => ['namespace' => 'larakube-sso', 'name' => 'zitadel-sso-luctech-dev', 'labels' => ['app.kubernetes.io/component' => 'zitadel']]]],
        ])),
        '*get ingresses*' => Process::result(output: json_encode([
            'items' => [[
                'metadata' => ['namespace' => 'larakube-sso', 'name' => 'zitadel-sso-luctech-dev', 'labels' => ['app.kubernetes.io/component' => 'zitadel']],
                'spec' => ['rules' => [['host' => 'sso.luctech.dev']]],
            ]],
        ])),
    ]);

    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'cloud:access:connect {--context=} {--json}';

        public function handle(): int
        {
            $this->line((string) json_encode([
                'success' => true,
                'kubeconfig' => "apiVersion: v1\nkind: Config\nreadOnly: true\n",
                'metrics' => true,
            ]));

            return 0;
        }
    });

    Http::fake([
        'https://cloud.test/api/v1/servers/attach/exchange' => Http::response([
            'server_id' => '01abc',
            'name' => 'luctech-vps',
            'read_only' => false,
            'installer' => [
                'issuer' => 'https://accounts.google.com',
                'audience' => 'larakube-cloud:01abc',
                'subject' => '109876543210987654321',
            ],
        ], 200),
        'https://cloud.test/api/v1/servers/attach/complete' => Http::response([
            'connected' => true,
            'server_url' => 'https://cloud.test/servers/01abc',
        ], 200),
    ]);

    $exit = Artisan::call('cloud:attach', [
        '--token' => 'lkc_attach_test_123',
        '--cloud-url' => 'https://cloud.test',
        '--context' => 'luctech-vps',
        '--ssh-host' => '203.0.113.50',
        '--ssh-user' => 'root',
        '--insecure' => true,
        '--json' => true,
        '--no-interaction' => true,
    ]);

    $raw = trim(Artisan::output());
    $lines = preg_split('/\R/', $raw) ?: [];
    $result = (array) json_decode((string) end($lines), true);

    expect($result['success'] ?? null)->toBeTrue($raw)
        ->and($exit)->toBe(0)
        ->and($result['installer_configured'])->toBeTrue()
        ->and($result['installed_apps'])->toBe([['app' => 'zitadel', 'host' => 'sso.luctech.dev']]);

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/api/v1/servers/attach/complete')
        && $request->data()['installer_configured'] === true
        && str_contains((string) $request->data()['kubeconfig'], 'readOnly: true'));
});

test('cloud:attach detects existing k3s --oidc-* flags and falls back to scoped installer ServiceAccount without restarting k3s', function (): void {
    Process::preventStrayProcesses();
    Process::fake([
        '*--minify*' => Process::result(output: 'https://203.0.113.50:6443'),
        '*--raw=/readyz*' => Process::result(output: 'ok'),
        '*ssh*' => Process::result(output: "LARAKUBE_OIDC_CONFLICT\n"),
        '*apply*' => Process::result(output: 'serviceaccount/larakube-cloud-installer configured'),
        '*get secret larakube-cloud-installer-token*' => Process::result(output: base64_encode('installer-jwt-token-123')),
        '*--raw=/version*' => Process::result(output: '{"major":"1","minor":"31"}'),
        '*get nodes*' => Process::result(output: json_encode([
            'items' => [['status' => ['nodeInfo' => ['kubeletVersion' => 'v1.36.2+k3s1']]]],
        ])),
        '*get deployments,statefulsets*' => Process::result(output: json_encode(['items' => []])),
        '*get ingresses*' => Process::result(output: json_encode(['items' => []])),
    ]);

    $readKubeconfig = <<<'YAML'
apiVersion: v1
kind: Config
clusters:
  - name: read
    cluster:
      server: https://203.0.113.50:6443
      certificate-authority-data: Y2VydGlmaWNhdGUtYXV0aG9yaXR5
users:
  - name: read
    user:
      token: read-only-token
YAML;

    app(Kernel::class)->registerCommand(new class($readKubeconfig) extends Command
    {
        protected $signature = 'cloud:access:connect {--context=} {--json}';

        public function __construct(private readonly string $kc)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $this->line((string) json_encode([
                'success' => true,
                'kubeconfig' => $this->kc,
                'metrics' => true,
            ]));

            return 0;
        }
    });

    Http::fake([
        'https://cloud.test/api/v1/servers/attach/exchange' => Http::response([
            'server_id' => '01sa',
            'name' => 'luctech-vps',
            'read_only' => false,
            'installer' => [
                'issuer' => 'https://accounts.google.com',
                'audience' => 'larakube-cloud:01sa',
                'subject' => '109876543210987654321',
            ],
        ], 200),
        'https://cloud.test/api/v1/servers/attach/complete' => Http::response([
            'status' => 'ready',
            'installer_ready' => true,
            'server_url' => 'https://cloud.test/servers/01sa',
        ], 200),
    ]);

    $exit = Artisan::call('cloud:attach', [
        '--token' => 'lkc_attach_test_sa',
        '--cloud-url' => 'https://cloud.test',
        '--context' => 'luctech-vps',
        '--ssh-host' => '203.0.113.50',
        '--ssh-user' => 'larakube',
        '--insecure' => true,
        '--json' => true,
        '--no-interaction' => true,
    ]);

    $raw = trim(Artisan::output());
    $lines = preg_split('/\R/', $raw) ?: [];
    $result = (array) json_decode((string) end($lines), true);

    expect($exit)->toBe(0)
        ->and($result['success'] ?? null)->toBeTrue($raw)
        ->and($result['installer_configured'])->toBeFalse()
        ->and($result['installer_driver'])->toBe('service_account');

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/api/v1/servers/attach/complete')
        && $request->data()['installer_configured'] === false
        && str_contains((string) ($request->data()['installer_kubeconfig'] ?? ''), 'installer-jwt-token-123'));

    // Never wrote OIDC config or called apply on ClusterRoleBinding `larakube-cloud-installers`.
    Process::assertDidntRun(fn ($process): bool => is_string($process->command) && str_contains($process->command, 'larakube-cloud-installers'));
});

test('cloud:attach stops when the cluster already gives install access to another server in LaraKube Cloud', function (): void {
    Process::preventStrayProcesses();
    Process::fake([
        '*--minify*' => Process::result(output: 'https://203.0.113.50:6443'),
        '*--raw=/readyz*' => Process::result(output: 'ok'),
        '*ssh*' => Process::result(output: "LARAKUBE_TRUST_HELD\n"),
        '*apply*' => Process::result(output: 'serviceaccount/larakube-cloud-installer configured'),
        '*get secret larakube-cloud-installer-token*' => Process::result(output: base64_encode('installer-jwt-token-123')),
        '*--raw=/version*' => Process::result(output: '{"major":"1","minor":"31"}'),
        '*get nodes*' => Process::result(output: json_encode([
            'items' => [['status' => ['nodeInfo' => ['kubeletVersion' => 'v1.36.2+k3s1']]]],
        ])),
        '*get deployments,statefulsets*' => Process::result(output: json_encode(['items' => []])),
        '*get ingresses*' => Process::result(output: json_encode(['items' => []])),
    ]);

    $readKubeconfig = <<<'YAML'
apiVersion: v1
kind: Config
clusters:
  - name: read
    cluster:
      server: https://203.0.113.50:6443
      certificate-authority-data: Y2VydGlmaWNhdGUtYXV0aG9yaXR5
users:
  - name: read
    user:
      token: read-only-token
YAML;

    app(Kernel::class)->registerCommand(new class($readKubeconfig) extends Command
    {
        protected $signature = 'cloud:access:connect {--context=} {--json}';

        public function __construct(private readonly string $kc)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $this->line((string) json_encode([
                'success' => true,
                'kubeconfig' => $this->kc,
                'metrics' => true,
            ]));

            return 0;
        }
    });

    Http::fake([
        'https://cloud.test/api/v1/servers/attach/exchange' => Http::response([
            'server_id' => '01sa',
            'name' => 'luctech-vps',
            'read_only' => false,
            'installer' => [
                'issuer' => 'https://accounts.google.com',
                'audience' => 'larakube-cloud:01sa',
                'subject' => '109876543210987654321',
            ],
        ], 200),
        'https://cloud.test/api/v1/servers/attach/complete' => Http::response([
            'status' => 'ready',
            'installer_ready' => true,
            'server_url' => 'https://cloud.test/servers/01sa',
        ], 200),
    ]);

    $exit = Artisan::call('cloud:attach', [
        '--token' => 'lkc_attach_test_sa',
        '--cloud-url' => 'https://cloud.test',
        '--context' => 'luctech-vps',
        '--ssh-host' => '203.0.113.50',
        '--ssh-user' => 'larakube',
        '--insecure' => true,
        '--json' => true,
        '--no-interaction' => true,
    ]);

    expect($exit)->not->toBe(0)
        ->and(Artisan::output())->toContain('--force to take it over');

    // The check names this server's own audience, and nothing was reported back as attached.
    Process::assertRan(fn ($process): bool => str_contains((string) $process->input, 'grep -qF -- "- larakube-cloud:01sa"')
        && str_contains((string) $process->input, '[ "0" != "1" ]'));
    Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/api/v1/servers/attach/complete'));
    Process::assertDidntRun(fn ($process): bool => is_string($process->command) && str_contains($process->command, 'larakube-cloud-installers'));
});

test('cloud:attach rolls back k3s OIDC drop-in if k3s fails to come back ready after restart', function (): void {
    Illuminate\Support\Sleep::fake();
    Process::preventStrayProcesses();

    $readyCalls = 0;
    Process::fake(function ($process) use (&$readyCalls) {
        $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;
        if (str_contains($cmd, '--minify')) {
            return Process::result(output: 'https://203.0.113.50:6443');
        }
        if (str_contains($cmd, '--raw=/readyz')) {
            $readyCalls++;

            // Pre-flight succeeds (call 1), post-restart /readyz fails all retries.
            return $readyCalls === 1
                ? Process::result(output: 'ok')
                : Process::result(exitCode: 1, errorOutput: 'connection refused');
        }

        return Process::result(output: 'ok');
    });

    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'cloud:access:connect {--context=} {--json}';

        public function handle(): int
        {
            $this->line((string) json_encode([
                'success' => true,
                'kubeconfig' => "apiVersion: v1\nkind: Config\n",
                'metrics' => true,
            ]));

            return 0;
        }
    });

    Http::fake([
        'https://cloud.test/api/v1/servers/attach/exchange' => Http::response([
            'server_id' => '01rb',
            'name' => 'luctech-vps',
            'read_only' => false,
            'installer' => [
                'issuer' => 'https://accounts.google.com',
                'audience' => 'larakube-cloud:01rb',
                'subject' => '109876543210987654321',
            ],
        ], 200),
    ]);

    $exit = Artisan::call('cloud:attach', [
        '--token' => 'lkc_attach_rollback',
        '--cloud-url' => 'https://cloud.test',
        '--context' => 'luctech-vps',
        '--ssh-host' => '203.0.113.50',
        '--ssh-user' => 'larakube',
        '--insecure' => true,
        '--json' => true,
        '--no-interaction' => true,
    ]);

    expect($exit)->toBe(1);

    Process::assertRan(fn ($process): bool => is_string($process->input) && str_contains($process->input, 'rm -f /etc/rancher/k3s/config.yaml.d/50-larakube-cloud.yaml'));
});

test('cloud:attach reads the one-time code from LARAKUBE_ATTACH_TOKEN, so it stays out of process lists', function (): void {
    Process::fake(['*' => Process::result(output: '', exitCode: 1)]);
    putenv('LARAKUBE_ATTACH_TOKEN=lkc_attach_fromenvironment');

    try {
        $exit = Artisan::call('cloud:attach', ['--context' => 'plain-vps', '--no-interaction' => true, '--json' => true]);
    } finally {
        putenv('LARAKUBE_ATTACH_TOKEN');
    }

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain("context 'plain-vps'")->not->toContain('lkc_attach_fromenvironment');
});
