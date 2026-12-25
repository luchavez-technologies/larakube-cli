<?php

use App\Commands\Cloud\CloudAppsInstallCommand;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Console\Input\ArrayInput;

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

test('only valid non-platform slugs can be installed, and CloudAppsInstallCommand::APPS is retired', function (string $unlisted): void {
    expect(defined(CloudAppsInstallCommand::class.'::APPS'))->toBeFalse()
        ->and(Artisan::call('cloud:apps:install', ['app' => $unlisted, '--json' => true]))->toBe(1)
        ->and(cloudAppsInstallResult(Artisan::output())['error'])->toContain("cannot install {$unlisted}");
})->with(['external-dns', '../bad']);

test('every app requires a data release source and refuses to run without one', function (string $app): void {
    Process::preventStrayProcesses();
    Process::fake();

    expect(Artisan::call('cloud:apps:install', ['app' => $app, '--json' => true]))->toBe(1)
        ->and(cloudAppsInstallResult(Artisan::output())['error'])->toContain('has no release to install');
    Process::assertNothingRan();
})->with(['openbao', 'plex', 'zitadel', 'photon']);

test('a kubeconfig is required even when a release is given, and nothing runs without one', function (): void {
    Process::preventStrayProcesses();
    Process::fake();

    expect(Artisan::call('cloud:apps:install', ['app' => 'openbao', '--release' => '2.6.1', '--json' => true]))->toBe(1)
        ->and(cloudAppsInstallResult(Artisan::output())['error'])->toContain('kubeconfig');
    Process::assertNothingRan();
});

test('hosts are validated before app:install runs', function (): void {
    $directory = TemporaryDirectory::make();
    expect(home_path())->not->toBe((string) (posix_getpwuid(posix_getuid())['dir'] ?? ''));
    Process::preventStrayProcesses();
    Process::fake([
        '*jsonpath={.current-context}*' => Process::result(output: 'larakube-cloud-installer'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
    ]);

    expect(Artisan::call('cloud:apps:install', [
        'app' => 'openbao',
        '--release' => '2.6.1',
        '--domain' => 'not a host',
        '--kubeconfig' => cloudAppsInstallKubeconfig($directory),
        '--json' => true,
    ]))->toBe(1)
        ->and(cloudAppsInstallResult(Artisan::output())['error'])->toContain('not a valid host');
    Process::assertDidntRun(fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : (string) $process->command, 'apply'));
});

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

    Artisan::call('cloud:apps:install', [
        'app' => 'openbao',
        '--release' => '2.6.1',
        '--domain' => 'not a host',
        '--kubeconfig' => cloudAppsInstallKubeconfig($directory),
        '--json' => true,
    ]);

    Process::assertRan(fn ($process): bool => ($process->environment['KUBECONFIG'] ?? '') === cloudAppsInstallKubeconfig($directory).':'.$default);
    expect(file_get_contents($default))->toBe("merged\n");
});

test('dataInstallArguments forwards release, inputs-file, cluster topology, domain, vpn, proxied, and guest flags', function (string $app): void {
    $command = app(CloudAppsInstallCommand::class);
    $command->setLaravel(app());
    $setInput = (function (ArrayInput $in): void {
        $this->input = $in;
    })->bindTo($command, CloudAppsInstallCommand::class);

    $setInput(new ArrayInput([
        'app' => $app,
        '--release' => '1.0.0',
        '--inputs-file' => '/secrets/inputs.json',
        '--domain' => 'App.Example.com',
        '--vpn-only' => true,
        '--proxied' => '1',
        '--cluster-type' => 'vps',
        '--cloud-provider' => 'do',
    ], $command->getDefinition()));

    $args = (fn (): array => $this->dataInstallArguments($app, 'larakube-cloud-installer', null))->call($command);

    expect($args)->toBe([
        'environment' => 'production',
        '--app' => $app,
        '--context' => 'larakube-cloud-installer',
        '--no-interaction' => true,
        '--release' => '1.0.0',
        '--inputs-file' => '/secrets/inputs.json',
        '--cluster-type' => 'vps',
        '--cloud-provider' => 'do',
        '--skip-firewall' => true,
        '--domain' => 'app.example.com',
        '--vpn-only' => true,
        '--proxied' => true,
    ]);
})->with(['plex', 'openbao', 'zitadel', 'photon']);

test('a guest install hands app:install only options it has, and sets the space\'s limits itself', function (): void {
    Process::fake(['*' => Process::result(output: "configured\n")]);
    $command = app(CloudAppsInstallCommand::class);
    $command->setLaravel(app());
    $setInput = (function (ArrayInput $in): void {
        $this->input = $in;
    })->bindTo($command, CloudAppsInstallCommand::class);
    $setInput(new ArrayInput([
        'app' => 'photon',
        '--release' => '1.0.0',
        '--guest' => 'team1234ab',
        '--guest-memory' => '768Mi',
        '--guest-cpu' => '500m',
        '--guest-storage' => '3Gi',
        '--guest-pods' => '12',
        '--registry-login-file' => '/secrets/registry.json',
    ], $command->getDefinition()));

    $args = (fn (): array => $this->dataInstallArguments('photon', 'larakube-cloud-installer', 'team1234ab'))->call($command);
    $accepted = Artisan::all()['app:install']->getDefinition();
    $options = array_filter(array_keys($args), fn (string $key): bool => str_starts_with($key, '--'));

    expect($args['--guest'])->toBe('team1234ab')
        ->and(array_filter($options, fn (string $option): bool => $option !== '--no-interaction' && ! $accepted->hasOption(substr($option, 2))))->toBeEmpty();

    (fn () => $this->ensureGuestSpace('larakube-cloud-installer', 'team1234ab'))->call($command);

    Process::assertRan(fn ($process): bool => str_contains((string) ($process->input ?? ''), 'larakube-guest-team1234ab') && str_contains((string) $process->input, '768Mi'));
});

test('dataInstallArguments omits --proxied when opted out', function (): void {
    $command = app(CloudAppsInstallCommand::class);
    $command->setLaravel(app());
    $setInput = (function (ArrayInput $in): void {
        $this->input = $in;
    })->bindTo($command, CloudAppsInstallCommand::class);

    $setInput(new ArrayInput([
        'app' => 'zitadel',
        '--release' => '4.21.0',
        '--domain' => 'auth.example.com',
        '--proxied' => '0',
    ], $command->getDefinition()));

    $args = (fn (): array => $this->dataInstallArguments('zitadel', 'larakube-cloud-installer', null))->call($command);

    expect($args)->not->toHaveKey('--proxied');
});
