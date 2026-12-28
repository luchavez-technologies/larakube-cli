<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use LaravelZero\Framework\Commands\Command;
use Spatie\TemporaryDirectory\TemporaryDirectory;

function cloudDnsKubeconfig(TemporaryDirectory $directory): string
{
    $path = $directory->path('installer.kubeconfig');
    file_put_contents($path, "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");

    return $path;
}

/** @return array<string, mixed> */
function cloudDnsResult(string $output): array
{
    $lines = preg_split('/\R/', trim($output)) ?: [];

    return (array) json_decode((string) end($lines), true);
}

test('cloud:dns:connect requires a kubeconfig', function (): void {
    Process::fake();

    expect(Artisan::call('cloud:dns:connect', ['--json' => true]))->toBe(1)
        ->and(cloudDnsResult(Artisan::output())['error'])->toContain('kubeconfig');

    Process::assertNothingRan();
});

test('cloud:dns:connect rejects missing or invalid payload files', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);

    expect(Artisan::call('cloud:dns:connect', [
        '--kubeconfig' => cloudDnsKubeconfig($directory),
        '--json' => true,
    ]))->toBe(1)
        ->and(cloudDnsResult(Artisan::output())['error'])->toContain('payload file');
});

test('cloud:dns:connect runs dns:init without tls, captures zones, and restores env', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
        '*get deployments -n larakube-shared*' => Process::result(output: json_encode([
            'items' => [[
                'metadata' => [
                    'annotations' => ['luchtech.dev/dns-domain' => 'example.com,example.org'],
                    'labels' => ['luchtech.dev/dns-zone' => 'primary'],
                ],
                'status' => ['readyReplicas' => 1],
            ]],
        ])),
    ]);

    $seenToken = null;
    $seenArgs = [];
    app(Kernel::class)->registerCommand(new class($seenToken, $seenArgs) extends Command
    {
        protected $signature = 'dns:init {environment?} {--context=} {--provider=} {--group=} {--release=} {--force}';

        /** @param array<string, mixed> $seenArgs */
        public function __construct(private ?string &$seenToken, private array &$seenArgs)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $this->seenToken = getenv('LARAKUBE_CLOUDFLARE_TOKEN') ?: null;
            $this->seenArgs = [
                'environment' => $this->argument('environment'),
                'context' => $this->option('context'),
                'provider' => $this->option('provider'),
                'group' => $this->option('group'),
                'release' => $this->option('release'),
                'force' => $this->option('force'),
            ];

            return 0;
        }
    });

    $payloadPath = $directory->path('dns.json');
    file_put_contents($payloadPath, json_encode([
        'provider' => 'cloudflare',
        'group' => 'primary',
        'token' => 'cf-secret-token-123',
        'enable_tls' => false,
    ]));

    $exit = Artisan::call('cloud:dns:connect', [
        '--kubeconfig' => cloudDnsKubeconfig($directory),
        '--payload-file' => $payloadPath,
        '--release' => '0.24.0',
        '--json' => true,
    ]);

    $result = cloudDnsResult(Artisan::output());
    expect($exit)->toBe(0)
        ->and($seenToken)->toBe('cf-secret-token-123')
        ->and(getenv('LARAKUBE_CLOUDFLARE_TOKEN'))->toBeFalse()
        ->and($seenArgs)->toBe([
            'environment' => 'production',
            'context' => 'larakube-cloud-installer',
            'provider' => 'cloudflare',
            'group' => 'primary',
            'release' => '0.24.0',
            'force' => true,
        ])
        ->and($result['success'])->toBeTrue()
        ->and($result['records_ready'])->toBeTrue()
        ->and($result['tls_ready'])->toBeNull()
        ->and($result['zones'])->toBe(['example.com', 'example.org']);
});

test('cloud:dns:connect runs tls:init when enable_tls is true and reports partial success if tls fails', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
        '*get deployments -n larakube-shared*' => Process::result(output: json_encode(['items' => []])),
    ]);

    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'dns:init {environment?} {--context=} {--provider=} {--group=} {--release=} {--force}';

        public function handle(): int
        {
            return 0;
        }
    });

    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'tls:init {environment?} {--context=} {--provider=} {--group=} {--force}';

        public function handle(): int
        {
            $this->line('Acme challenge could not write TXT record.');

            return 1;
        }
    });

    $payloadPath = $directory->path('dns.json');
    file_put_contents($payloadPath, json_encode([
        'provider' => 'cloudflare',
        'group' => 'primary',
        'token' => 'cf-secret-token-123',
        'enable_tls' => true,
    ]));

    $exit = Artisan::call('cloud:dns:connect', [
        '--kubeconfig' => cloudDnsKubeconfig($directory),
        '--payload-file' => $payloadPath,
        '--json' => true,
    ]);

    $result = cloudDnsResult(Artisan::output());
    expect($exit)->toBe(1)
        ->and($result['success'])->toBeFalse()
        ->and($result['records_ready'])->toBeTrue()
        ->and($result['tls_ready'])->toBeFalse()
        ->and($result['tls_error'])->toContain('Acme challenge could not write TXT record')
        ->and(getenv('LARAKUBE_CLOUDFLARE_TOKEN'))->toBeFalse();
});

test('cloud:dns:connect reports failure when dns:init fails and skips tls:init', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);

    $tlsRan = false;
    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'dns:init {environment?} {--context=} {--provider=} {--group=} {--release=} {--force}';

        public function handle(): int
        {
            $this->line('Invalid Cloudflare token.');

            return 1;
        }
    });
    app(Kernel::class)->registerCommand(new class($tlsRan) extends Command
    {
        protected $signature = 'tls:init {environment?} {--context=} {--provider=} {--group=} {--force}';

        public function __construct(private bool &$tlsRan)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $this->tlsRan = true;

            return 0;
        }
    });

    $payloadPath = $directory->path('dns.json');
    file_put_contents($payloadPath, json_encode([
        'provider' => 'cloudflare',
        'group' => 'primary',
        'token' => 'bad-token',
        'enable_tls' => true,
    ]));

    $exit = Artisan::call('cloud:dns:connect', [
        '--kubeconfig' => cloudDnsKubeconfig($directory),
        '--payload-file' => $payloadPath,
        '--json' => true,
    ]);

    $result = cloudDnsResult(Artisan::output());
    expect($exit)->toBe(1)
        ->and($tlsRan)->toBeFalse()
        ->and($result['records_ready'])->toBeFalse()
        ->and($result['tls_ready'])->toBeNull()
        ->and($result['error'])->toContain('Invalid Cloudflare token');
});

test('cloud:dns:disconnect validates group, removes existing group, and is idempotent when absent', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();

    expect(Artisan::call('cloud:dns:disconnect', ['--json' => true]))->toBe(1)
        ->and(cloudDnsResult(Artisan::output())['error'])->toContain('--group=');

    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
        '*get deployments -n larakube-shared*' => Process::result(output: json_encode(['items' => []])),
    ]);

    $exitAbsent = Artisan::call('cloud:dns:disconnect', [
        '--kubeconfig' => cloudDnsKubeconfig($directory),
        '--group' => 'primary',
        '--json' => true,
    ]);
    $resultAbsent = cloudDnsResult(Artisan::output());
    expect($exitAbsent)->toBe(0)
        ->and($resultAbsent['success'])->toBeTrue()
        ->and($resultAbsent['removed'])->toBeFalse();

    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
        '*get deployments -n larakube-shared*' => Process::result(output: json_encode([
            'items' => [[
                'metadata' => [
                    'annotations' => ['luchtech.dev/dns-domain' => 'example.com'],
                    'labels' => ['luchtech.dev/dns-zone' => 'primary'],
                ],
                'status' => ['readyReplicas' => 1],
            ]],
        ])),
    ]);

    $removedGroup = null;
    app(Kernel::class)->registerCommand(new class($removedGroup) extends Command
    {
        protected $signature = 'dns:remove {environment?} {--context=} {--group=} {--force}';

        public function __construct(private ?string &$removedGroup)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $this->removedGroup = (string) $this->option('group');

            return 0;
        }
    });

    $exitRemoved = Artisan::call('cloud:dns:disconnect', [
        '--kubeconfig' => cloudDnsKubeconfig($directory),
        '--group' => 'primary',
        '--json' => true,
    ]);
    $resultRemoved = cloudDnsResult(Artisan::output());
    expect($exitRemoved)->toBe(0)
        ->and($removedGroup)->toBe('primary')
        ->and($resultRemoved['success'])->toBeTrue()
        ->and($resultRemoved['removed'])->toBeTrue();
});

test('cloud:dns:tls configures tls:init with optional payload token and restores env', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);

    $seenToken = null;
    $seenGroup = null;
    app(Kernel::class)->registerCommand(new class($seenToken, $seenGroup) extends Command
    {
        protected $signature = 'tls:init {environment?} {--context=} {--provider=} {--group=} {--force}';

        public function __construct(private ?string &$seenToken, private ?string &$seenGroup)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $this->seenToken = getenv('LARAKUBE_CLOUDFLARE_TOKEN') ?: null;
            $this->seenGroup = (string) $this->option('group');

            return 0;
        }
    });

    $payloadPath = $directory->path('tls.json');
    file_put_contents($payloadPath, json_encode([
        'provider' => 'cloudflare',
        'token' => 'cf-tls-token-456',
    ]));

    $exit = Artisan::call('cloud:dns:tls', [
        '--kubeconfig' => cloudDnsKubeconfig($directory),
        '--group' => 'primary',
        '--payload-file' => $payloadPath,
        '--json' => true,
    ]);

    $result = cloudDnsResult(Artisan::output());
    expect($exit)->toBe(0)
        ->and($seenToken)->toBe('cf-tls-token-456')
        ->and($seenGroup)->toBe('primary')
        ->and(getenv('LARAKUBE_CLOUDFLARE_TOKEN'))->toBeFalse()
        ->and($result['success'])->toBeTrue()
        ->and($result['tls_ready'])->toBeTrue();
});

test('cloud:dns:connect narrows dns:init to the zones the payload names, and refuses anything that is not a domain', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
        '*get deployments -n larakube-shared*' => Process::result(output: json_encode(['items' => []])),
    ]);

    $seenZones = null;
    app(Kernel::class)->registerCommand(new class($seenZones) extends Command
    {
        protected $signature = 'dns:init {environment?} {--context=} {--provider=} {--group=} {--zone=*} {--release=} {--force}';

        /** @param list<string>|null $seenZones */
        public function __construct(private ?array &$seenZones)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $this->seenZones = (array) $this->option('zone');

            return 0;
        }
    });

    $payloadPath = $directory->path('dns.json');
    $payload = ['provider' => 'cloudflare', 'group' => 'primary', 'token' => 'cf-secret-token-123', 'enable_tls' => false];

    file_put_contents($payloadPath, json_encode([...$payload, 'zones' => ['Example.com.', 'example.org', 'example.com']]));
    $exit = Artisan::call('cloud:dns:connect', ['--kubeconfig' => cloudDnsKubeconfig($directory), '--payload-file' => $payloadPath, '--json' => true]);

    expect($exit)->toBe(0)
        ->and($seenZones)->toBe(['example.com', 'example.org']);

    $seenZones = null;
    file_put_contents($payloadPath, json_encode([...$payload, 'zones' => ['example.com --force']]));
    $exit = Artisan::call('cloud:dns:connect', ['--kubeconfig' => cloudDnsKubeconfig($directory), '--payload-file' => $payloadPath, '--json' => true]);

    expect($exit)->toBe(1)
        ->and($seenZones)->toBeNull()
        ->and(cloudDnsResult(Artisan::output())['error'])->toContain('list of domain names');
});
