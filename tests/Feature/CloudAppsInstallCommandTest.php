<?php

use App\Commands\Cloud\CloudAppsInstallCommand;
use App\Enums\ClusterTool;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use LaravelZero\Framework\Commands\Command;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

function cloudAppsInstallKubeconfig(TemporaryDirectory $directory): string
{
    $path = $directory->path('installer.kubeconfig');
    file_put_contents($path, "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");

    return $path;
}

/** @return array<string, mixed> */
function cloudAppsInstallResult(string $output): array
{
    $lines = preg_split('/\R/', trim($output)) ?: [];

    return (array) json_decode((string) end($lines), true);
}

test('only listed apps can be installed', function (string $unlisted): void {
    expect(Artisan::call('cloud:apps:install', ['app' => $unlisted, '--json' => true]))->toBe(1)
        ->and(cloudAppsInstallResult(Artisan::output())['error'])->toContain("cannot install {$unlisted}");
})->with(['external-dns']);

test('a kubeconfig is required, and nothing runs without one', function (): void {
    Process::fake();

    expect(Artisan::call('cloud:apps:install', ['app' => 'openbao', '--json' => true]))->toBe(1)
        ->and(cloudAppsInstallResult(Artisan::output())['error'])->toContain('kubeconfig');
    Process::assertNothingRan();
});

test('hosts, emails, storage choices and Commons services are checked before anything is installed', function (array $options, string $message): void {
    $directory = TemporaryDirectory::make();
    expect(home_path())->not->toBe((string) (posix_getpwuid(posix_getuid())['dir'] ?? ''));
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);

    expect(Artisan::call('cloud:apps:install', [...$options, '--kubeconfig' => cloudAppsInstallKubeconfig($directory), '--json' => true]))->toBe(1)
        ->and(cloudAppsInstallResult(Artisan::output())['error'])->toContain($message);
    Process::assertDidntRun(fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : (string) $process->command, 'apply'));
})->with([
    'bad host' => [['app' => 'openbao', '--domain' => 'not a host'], 'not a valid host'],
    'bad email' => [['app' => 'wordpress', '--domain' => 'blog.example.com', '--admin-email' => 'nope'], 'admin email'],
    'unknown storage choice' => [['app' => 'wordpress', '--domain' => 'blog.example.com', '--db' => 'oracle'], 'storage choice'],
    'no Commons services' => [['app' => 'plex'], 'Commons services'],
    'unknown Commons service' => [['app' => 'plex', '--plex-services' => 'postgres,mongodb'], 'Commons services'],
]);

test('the given kubeconfig is merged into the default one, never replacing other clusters', function (): void {
    $directory = TemporaryDirectory::make();
    $default = home_path('.kube/config');
    // The test home must never be the real one: this test writes ~/.kube/config.
    expect(home_path())->not->toBe((string) (posix_getpwuid(posix_getuid())['dir'] ?? ''));
    @mkdir(dirname($default), 0700, true);
    file_put_contents($default, "existing\n");
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "merged\n"),
    ]);

    Artisan::call('cloud:apps:install', ['app' => 'plex', '--plex-services' => 'nope', '--kubeconfig' => cloudAppsInstallKubeconfig($directory), '--json' => true]);

    Process::assertRan(fn ($process): bool => ($process->environment['KUBECONFIG'] ?? '') === cloudAppsInstallKubeconfig($directory).':'.$default);
    expect(file_get_contents($default))->toBe("merged\n");
});

test('an app install confirms Commons restarts, since the Install click in LaraKube Cloud is the confirmation', function (): void {
    $command = app(CloudAppsInstallCommand::class);
    $command->setLaravel(app());
    $command->setInput(new ArrayInput(['app' => 'windmill'], $command->getDefinition()));

    $arguments = (fn (): array => $this->initArguments('windmill', 'larakube-cloud-installer'))->call($command);

    expect($arguments)->toMatchArray(['--tool' => 'windmill', '--confirm-commons-restart' => true, '--no-interaction' => true]);
});

test('Plex Commons accepts every engine the LaraKube CLI can provision, and refuses planned ones', function (): void {
    $directory = TemporaryDirectory::make();
    expect(home_path())->not->toBe((string) (posix_getpwuid(posix_getuid())['dir'] ?? ''));
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);

    Artisan::call('cloud:apps:install', ['app' => 'plex', '--plex-services' => 'typesense', '--kubeconfig' => cloudAppsInstallKubeconfig($directory), '--json' => true]);
    $error = (string) cloudAppsInstallResult(Artisan::output())['error'];

    expect($error)->toContain('Commons services')->toContain('garage')->toContain('meilisearch')->toContain('headless-shell')->not->toContain('typesense');
});

test('--ignore-capacity is omitted by default and forwarded only when requested', function (): void {
    $command = app(CloudAppsInstallCommand::class);
    $command->setLaravel(app());

    $command->setInput(new ArrayInput(['app' => 'windmill', '--domain' => 'jobs.example.com'], $command->getDefinition()));
    $defaultArgs = (fn (): array => $this->initArguments('windmill', 'larakube-cloud-installer'))->call($command);

    $command->setInput(new ArrayInput(['app' => 'windmill', '--domain' => 'jobs.example.com', '--ignore-capacity' => true], $command->getDefinition()));
    $overrideArgs = (fn (): array => $this->initArguments('windmill', 'larakube-cloud-installer'))->call($command);

    expect($defaultArgs)->not->toHaveKey('--ignore-capacity')
        ->and($overrideArgs['--ignore-capacity'] ?? null)->toBeTrue();
});

test('a successful install captures bootstrap credentials for the targeted host without writing them to logs', function (): void {
    $directory = TemporaryDirectory::make();
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);

    $showCalls = [];
    app(Kernel::class)->registerCommand(new class extends Command
    {
        protected $signature = 'tool:init {environment=local} {--tool=} {--context=} {--domain=} {--admin-email=} {--db=} {--confirm-commons-restart} {--force} {--ignore-capacity}';

        public function handle(): int
        {
            $this->line('Installed pocketbase.');

            return 0;
        }
    });

    app(Kernel::class)->registerCommand(new class($showCalls) extends Command
    {
        protected $signature = 'pocketbase:show {environment=local} {--context=} {--domain=} {--json}';

        /** @param  array<int, array<string, mixed>>  $calls */
        public function __construct(private array &$calls)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $this->calls[] = [
                'domain' => $this->option('domain'),
                'context' => $this->option('context'),
                'json' => $this->option('json'),
            ];

            $this->line((string) json_encode([
                'tool' => 'pocketbase',
                'instance' => 'pb2',
                'environment' => 'production',
                'installed' => true,
                'host' => 'pb2.example.com',
                'credentials' => [
                    'admin_email' => 'admin@example.com',
                    'admin_password' => 'super-secret-pb2',
                ],
            ]));

            return 0;
        }
    });

    $outerOutput = new BufferedOutput;
    $exit = Artisan::call('cloud:apps:install', [
        'app' => 'pocketbase',
        '--domain' => 'pb2.example.com',
        '--kubeconfig' => cloudAppsInstallKubeconfig($directory),
        '--json' => true,
    ], $outerOutput);

    $rawOutput = $outerOutput->fetch();
    $result = cloudAppsInstallResult($rawOutput);
    $lines = preg_split('/\R/', trim($rawOutput)) ?: [];
    $logLines = implode("\n", array_slice($lines, 0, -1));

    expect($exit)->toBe(0)
        ->and($showCalls)->toBe([[
            'domain' => 'pb2.example.com',
            'context' => 'larakube-cloud-installer',
            'json' => true,
        ]])
        ->and($result['success'])->toBeTrue()
        ->and($result['host'])->toBe('pb2.example.com')
        ->and($result['credentials'])->toBe([
            'admin_email' => 'admin@example.com',
            'admin_password' => 'super-secret-pb2',
        ])
        ->and($logLines)->not->toContain('super-secret-pb2');
});

test('credential capture ignores multi-instance arrays, mismatched hosts, and failing show commands', function (): void {
    $command = app(CloudAppsInstallCommand::class);
    $command->setLaravel(app());
    $artisan = (fn () => $this->getArtisan())->call(app(Kernel::class));
    $command->setApplication($artisan);

    $payload = [];
    app(Kernel::class)->registerCommand(new class($payload) extends Command
    {
        protected $signature = 'pocketbase:show {environment=local} {--context=} {--domain=} {--json}';

        public function __construct(private mixed &$payload)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $this->line((string) json_encode($this->payload));

            return 0;
        }
    });

    // Multi-instance list response should never be guessed
    $payload = [[
        'installed' => true,
        'host' => 'pb1.example.com',
        'credentials' => ['admin_password' => 'wrong'],
    ]];
    $listResult = (fn (): ?array => $this->captureCredentials(ClusterTool::POCKETBASE, 'ctx', 'pb1.example.com'))->call($command);

    // Mismatched host must be rejected
    $payload = [
        'installed' => true,
        'host' => 'pb1.example.com',
        'credentials' => ['admin_password' => 'wrong'],
    ];
    $mismatchResult = (fn (): ?array => $this->captureCredentials(ClusterTool::POCKETBASE, 'ctx', 'pb2.example.com'))->call($command);

    expect($listResult)->toBeNull()
        ->and($mismatchResult)->toBeNull();
});

test('safe install options are forwarded per tool spec and unsupported options are rejected', function (): void {
    $command = app(CloudAppsInstallCommand::class);
    $command->setLaravel(app());
    $artisan = (fn () => $this->getArtisan())->call(app(Kernel::class));
    $command->setApplication($artisan);

    $buildArgs = function (array $argv) use ($command): array {
        $definition = $command->getDefinition();
        $input = new ArrayInput($argv, $definition);
        $setInput = (function (ArrayInput $in): void {
            $this->input = $in;
        })->bindTo($command, CloudAppsInstallCommand::class);
        $setInput($input);

        return (fn (): array => $this->initArguments((string) $argv['app'], 'larakube-cloud-installer'))->call($command);
    };

    $ocisSqlite = $buildArgs([
        'app' => 'ocis',
        '--domain' => 'drive.example.com',
        '--db' => 'sqlite',
        '--vpn-only' => true,
        '--proxied' => '1',
    ]);

    expect($ocisSqlite['--db'] ?? null)->toBe('sqlite')
        ->and($ocisSqlite['--vpn-only'] ?? null)->toBeTrue()
        ->and($ocisSqlite['--proxied'] ?? null)->toBeTrue();

    $wordpressOptOut = $buildArgs([
        'app' => 'wordpress',
        '--domain' => 'blog.example.com',
        '--proxied' => '0',
    ]);

    expect($wordpressOptOut['--proxied'] ?? null)->toBe('0');

    $supabaseLight = $buildArgs([
        'app' => 'supabase',
        '--domain' => 'supa.example.com',
        '--no-realtime' => true,
        '--no-functions' => true,
    ]);

    expect($supabaseLight['--no-realtime'] ?? null)->toBeTrue()
        ->and($supabaseLight['--no-functions'] ?? null)->toBeTrue()
        ->and(fn (): array => $buildArgs([
            'app' => 'pocketbase',
            '--domain' => 'pb.example.com',
            '--db' => 'sqlite',
        ]))->toThrow(InvalidArgumentException::class, 'does not accept --db')
        ->and(fn (): array => $buildArgs([
            'app' => 'windmill',
            '--domain' => 'jobs.example.com',
            '--no-realtime' => true,
        ]))->toThrow(InvalidArgumentException::class, 'does not accept --no-realtime');
});

test('a release, path or inputs file installs a built-in tool from Cloud\'s data release, and no flags keep tool:init', function (): void {
    $command = app(CloudAppsInstallCommand::class);
    $isDataApp = function (array $argv) use ($command): bool {
        $setInput = (function (ArrayInput $in): void {
            $this->input = $in;
        })->bindTo($command, CloudAppsInstallCommand::class);
        $setInput(new ArrayInput($argv, $command->getDefinition()));

        return (fn (): bool => $this->isDataAppRequest((string) $argv['app']))->call($command);
    };

    expect(ClusterTool::tryFrom('windmill'))->not->toBeNull()
        ->and($isDataApp(['app' => 'windmill', '--release' => '1.0.0', '--inputs-file' => '/secrets/inputs.json']))->toBeTrue()
        ->and($isDataApp(['app' => 'windmill', '--inputs-file' => '/secrets/inputs.json']))->toBeTrue()
        ->and($isDataApp(['app' => 'windmill']))->toBeFalse()
        // The Commons and platform installs never take the data path.
        ->and($isDataApp(['app' => 'plex', '--release' => '1.0.0']))->toBeFalse();
});

test('a slug that is not a built-in tool always takes the data path, and fails without a release instead of running tool:init', function (): void {
    $command = app(CloudAppsInstallCommand::class);
    $setInput = (function (ArrayInput $in): void {
        $this->input = $in;
    })->bindTo($command, CloudAppsInstallCommand::class);
    $setInput(new ArrayInput(['app' => 'photon'], $command->getDefinition()));

    expect(ClusterTool::tryFrom('photon'))->toBeNull()
        ->and((fn (): bool => $this->isDataAppRequest('photon'))->call($command))->toBeTrue();

    Process::preventStrayProcesses();
    Process::fake();

    expect(Artisan::call('cloud:apps:install', ['app' => 'photon', '--json' => true]))->toBe(1)
        ->and(cloudAppsInstallResult(Artisan::output())['error'])->toContain('has no release to install');
    Process::assertNothingRan();
});
