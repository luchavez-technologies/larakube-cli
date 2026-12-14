<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use LaravelZero\Framework\Commands\Command;
use Spatie\TemporaryDirectory\TemporaryDirectory;

/** @return array<string, mixed> */
function cloudAppsRemoveResult(string $output): array
{
    $lines = preg_split('/\R/', trim($output)) ?: [];

    return (array) json_decode((string) end($lines), true);
}

test('only valid non-platform slugs can be removed, and Plex Commons and ExternalDNS are refused', function (string $app, string $message): void {
    expect(Artisan::call('cloud:apps:remove', ['app' => $app, '--json' => true]))->toBe(1)
        ->and(cloudAppsRemoveResult(Artisan::output())['error'])->toContain($message);
})->with([
    'plex' => ['plex', 'cannot remove plex'],
    'external-dns' => ['external-dns', 'cannot remove external-dns'],
    'invalid slug' => ['../bad', 'not a valid app slug'],
]);

test('a kubeconfig is required, and nothing runs without one', function (): void {
    Process::fake();

    expect(Artisan::call('cloud:apps:remove', ['app' => 'grafana', '--json' => true]))->toBe(1)
        ->and(cloudAppsRemoveResult(Artisan::output())['error'])->toContain('kubeconfig');
    Process::assertNothingRan();
});

test('a bad host is refused before anything is removed', function (): void {
    $directory = TemporaryDirectory::make();
    expect(home_path())->not->toBe((string) (posix_getpwuid(posix_getuid())['dir'] ?? ''));
    $kubeconfig = $directory->path('installer.kubeconfig');
    file_put_contents($kubeconfig, "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);

    expect(Artisan::call('cloud:apps:remove', ['app' => 'outline', '--domain' => 'not a host', '--kubeconfig' => $kubeconfig, '--json' => true]))->toBe(1)
        ->and(cloudAppsRemoveResult(Artisan::output())['error'])->toContain('not a valid host');
    Process::assertDidntRun(fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : (string) $process->command, 'delete'));
});

test('all Cloud app removals delegate to app:remove with --keep-data by default and purge when requested', function (string $app, bool $purge): void {
    $directory = TemporaryDirectory::make();
    expect(home_path())->not->toBe((string) (posix_getpwuid(posix_getuid())['dir'] ?? ''));
    $kubeconfig = $directory->path('installer.kubeconfig');
    file_put_contents($kubeconfig, "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");

    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);

    $calls = [];
    app(Kernel::class)->registerCommand(new class($calls) extends Command
    {
        protected $signature = 'app:remove {environment=local} {--app=} {--domain=} {--context=} {--keep-data} {--skip-firewall} {--force} {--json}';

        /** @param  list<array<string, mixed>>  $calls */
        public function __construct(private array &$calls)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $this->calls[] = [
                'app' => $this->option('app'),
                'domain' => $this->option('domain'),
                'keep-data' => (bool) $this->option('keep-data'),
            ];

            return 0;
        }
    });

    $argv = [
        'app' => $app,
        '--domain' => 'app.example.com',
        '--kubeconfig' => $kubeconfig,
        '--json' => true,
    ];
    if ($purge) {
        $argv['--purge'] = true;
    }

    expect(Artisan::call('cloud:apps:remove', $argv))->toBe(0)
        ->and($calls)->toBe([[
            'app' => $app,
            'domain' => 'app.example.com',
            'keep-data' => ! $purge,
        ]]);
})->with([
    'zitadel keep data' => ['zitadel', false],
    'openbao keep data' => ['openbao', false],
    'photon purge' => ['photon', true],
]);
