<?php

/**
 * cloud:repo:create: a new app made by its official installer, the same command `larakube new` and
 * `larakube statamic:new` run, then pushed to an empty GitHub repo for LaraKube Cloud.
 */

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Console\Output\BufferedOutput;

/** @return array{code: int, result: array<string, mixed>, commands: list<string>, environments: list<array<string, mixed>>} */
function cloudRepoCreateRun(array $options, bool $makesApp = true, int $pushExit = 0, array $appFiles = []): array
{
    $directory = TemporaryDirectory::make();
    $tokenFile = $directory->path('token.txt');
    file_put_contents($tokenFile, "ghs_fake-token\n");
    $commands = [];
    $environments = [];

    Process::preventStrayProcesses();
    Process::fake(function ($process) use (&$commands, &$environments, $makesApp, $pushExit, $appFiles) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;
        $commands[] = $command;
        $environments[] = $process->environment;

        if ((str_starts_with($command, 'laravel new') || str_starts_with($command, 'statamic new')) && $makesApp) {
            mkdir($process->path.'/'.explode(' ', $command)[2], 0700, true);
            foreach ($appFiles as $file) {
                touch($process->path.'/'.explode(' ', $command)[2].'/'.$file);
            }
        }

        return match (true) {
            str_contains($command, ' push ') => Process::result(errorOutput: $pushExit === 0 ? '' : 'remote: Permission denied for ghs_fake-token', exitCode: $pushExit),
            str_contains($command, 'rev-parse') => Process::result(output: "abc1234\n"),
            default => Process::result(output: ''),
        };
    });

    $output = new BufferedOutput;
    $code = Artisan::call('cloud:repo:create', [
        '--framework' => 'laravel', '--name' => 'shop', '--repo' => 'acme/shop', '--token-file' => $tokenFile,
        '--author-name' => 'Sam Example', '--author-email' => 'sam@example.com', '--json' => true, ...$options,
    ], $output);
    $lines = preg_split('/\R/', trim($output->fetch())) ?: [];
    $directory->delete();

    return ['code' => $code, 'result' => (array) json_decode((string) end($lines), true), 'commands' => $commands, 'environments' => $environments];
}

test('a new Laravel app is made by the Laravel CLI, which installs its browser packages, and is pushed', function (): void {
    $run = cloudRepoCreateRun(['--kit' => 'react']);

    expect($run['code'])->toBe(0)
        ->and($run['result'])->toBe(['success' => true, 'repository' => 'acme/shop', 'branch' => 'main', 'commit' => 'abc1234', 'framework' => 'laravel'])
        ->and($run['commands'])->toContain('laravel new shop --php --react --no-boost --npm --database=sqlite')
        ->and(implode("\n", $run['commands']))->toContain('init -q -b main')->toContain('push -q https://github.com/acme/shop.git HEAD:refs/heads/main');
});

test('the token reaches git through its environment and never a command line', function (): void {
    $run = cloudRepoCreateRun([]);
    $push = array_search(true, array_map(fn (string $command): bool => str_contains($command, ' push '), $run['commands']), true);

    expect(implode("\n", $run['commands']))->not->toContain('ghs_fake-token')
        ->and($run['environments'][$push]['GIT_CONFIG_KEY_0'])->toBe('http.https://github.com/.extraheader')
        ->and($run['environments'][$push]['GIT_CONFIG_VALUE_0'])->toBe('AUTHORIZATION: basic '.base64_encode('x-access-token:ghs_fake-token'))
        ->and($run['environments'][$push]['GIT_AUTHOR_NAME'])->toBe('Sam Example');
});

test('each framework runs its own official installer', function (array $options, string $installer): void {
    expect(cloudRepoCreateRun($options)['commands'])->toContain($installer);
})->with([
    'Laravel Go' => [['--framework' => 'laravel-go'], 'laravel new shop --go'],
    'Laravel Rust' => [['--framework' => 'laravel-rust'], 'laravel new shop --rust'],
    'Statamic' => [['--framework' => 'statamic'], 'statamic new shop --no-interaction --no-ascii-art'],
    'Statamic with a kit' => [['--framework' => 'statamic', '--kit' => 'statamic/starter-kit-cool-writings'], 'statamic new shop statamic/starter-kit-cool-writings --no-interaction --no-ascii-art'],
]);

test('what cannot be made is refused before anything runs', function (array $options, string $message): void {
    $run = cloudRepoCreateRun($options);

    expect($run['code'])->toBe(1)
        ->and($run['result']['success'])->toBeFalse()
        ->and((string) $run['result']['error'])->toContain($message)
        ->and($run['commands'])->toBeEmpty();
})->with([
    'a framework with no installer here' => [['--framework' => 'nextjs'], '--framework'],
    'a name the Laravel CLI refuses' => [['--name' => '9lives; rm -rf /'], 'starts with a letter'],
    'a kit that is not one' => [['--kit' => 'angular'], 'react, vue, svelte, livewire'],
    'a kit for Laravel Go' => [['--framework' => 'laravel-go', '--kit' => 'react'], 'has no starter kits'],
    'a Statamic kit that is not a package' => [['--framework' => 'statamic', '--kit' => '--pro'], 'vendor/package'],
    'a repo that is not owner/name' => [['--repo' => 'https://github.com/acme/shop'], '--repo='],
    'a branch git would refuse' => [['--branch' => 'main --force'], 'not a branch name'],
    'no author' => [['--author-email' => ''], '--author-email'],
    'no token' => [['--token-file' => '/nowhere/token'], '--token-file'],
]);

test('an installer that made no app, or a push GitHub refuses, fails without showing the token', function (): void {
    $noApp = cloudRepoCreateRun([], makesApp: false);
    expect($noApp['code'])->toBe(1)
        ->and((string) $noApp['result']['error'])->toStartWith('The installer did not make the app.')
        ->and(implode("\n", $noApp['commands']))->not->toContain(' push ');

    $refused = cloudRepoCreateRun([], pushExit: 1);
    expect($refused['code'])->toBe(1)
        ->and((string) $refused['result']['error'])->toContain('could not be pushed to acme/shop')->toContain('***')->not->toContain('ghs_fake-token');
});

test('browser packages are installed only when the installer left a package.json with no lock file', function (array $files, bool $installs): void {
    $commands = cloudRepoCreateRun(['--framework' => 'statamic'], appFiles: $files)['commands'];

    expect(in_array('npm install', $commands, true))->toBe($installs);
})->with([
    'no lock file' => [['package.json'], true],
    'npm lock file' => [['package.json', 'package-lock.json'], false],
    'another manager\'s lock file' => [['package.json', 'pnpm-lock.yaml'], false],
    'no browser packages at all' => [[], false],
]);

test('the starter kits `larakube new` offers are the ones the framework\'s definition lists', function (): void {
    $kits = array_values(array_filter(array_map(
        fn (App\Enums\FrontendStack $stack): string => ltrim($stack->getOptionFlag(), '-'),
        App\Enums\FrontendStack::cases(),
    )));

    expect(array_keys(App\Enums\AppFramework::LARAVEL->definition()->kits))->toEqualCanonicalizing($kits);
});

test('the new app never inherits this command\'s own Laravel settings', function (): void {
    $run = cloudRepoCreateRun([]);
    $installer = array_search('laravel new shop --php --no-boost --npm --database=sqlite', $run['commands'], true);

    expect($run['environments'][$installer])->toMatchArray(['APP_ENV' => false, 'APP_PACKAGES_CACHE' => false, 'LARAVEL_STORAGE_PATH' => false, 'CI' => '1']);
});

test('chosen features are added after the installer, the way larakube new adds them', function (): void {
    $run = cloudRepoCreateRun(['--kit' => 'react', '--features' => 'horizon, reverb,scout'], appFiles: ['package.json', 'package-lock.json']);
    $commands = $run['commands'];
    $at = fn (string $start): int => (int) array_key_first(array_filter($commands, fn (string $command): bool => str_starts_with($command, $start)));

    expect($run['code'])->toBe(0)
        ->and($commands)->toContain("composer require 'laravel/horizon' 'laravel/reverb' 'laravel/scout' --with-all-dependencies --ignore-platform-reqs --no-interaction")
        ->toContain('php artisan horizon:install --no-interaction', 'php artisan install:broadcasting --reverb --without-node --no-interaction')
        ->toContain('npm install --save-dev laravel-echo pusher-js --ignore-scripts')
        ->and($at('laravel new'))->toBeLessThan($at('composer require'))
        ->and($at('composer require'))->toBeLessThan($at('php artisan horizon:install'))
        ->and($at('npm install --save-dev'))->toBeLessThan($at('git -c safe.directory=* -c') ?: $at('git'))
        // The new app's commands never look for a database or cache server, nor read this command's settings.
        ->and($run['environments'][$at('php artisan horizon:install')])->toMatchArray(['REDIS_CLIENT' => 'null', 'DB_CONNECTION' => 'sqlite', 'BROADCAST_CONNECTION' => 'log', 'APP_ENV' => false]);
});

test('a feature the framework does not offer a new app is refused before anything runs', function (string $framework, string $features, string $message): void {
    $run = cloudRepoCreateRun(['--framework' => $framework, '--features' => $features]);

    expect($run['code'])->toBe(1)
        ->and($run['result']['error'])->toContain($message)
        ->and($run['commands'])->toBeEmpty();
})->with([
    'not a feature' => ['laravel', 'horizon,telescope', 'telescope is not a feature a new laravel app can start with'],
    'a real feature the definition leaves out' => ['laravel', 'octane', 'octane is not a feature'],
    'a framework with none' => ['laravel-go', 'horizon', 'A new laravel-go app has no features to start with.'],
]);

test('a feature that fails to install stops the job and nothing is pushed', function (): void {
    $directory = TemporaryDirectory::make();
    file_put_contents($directory->path('token.txt'), 'ghs_fake-token');
    $commands = [];
    Process::preventStrayProcesses();
    Process::fake(function ($process) use (&$commands) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;
        $commands[] = $command;
        if (str_starts_with($command, 'laravel new')) {
            mkdir($process->path.'/shop', 0700, true);
        }

        return str_starts_with($command, 'composer require') ? Process::result(errorOutput: 'Your requirements could not be resolved.', exitCode: 2) : Process::result(output: '');
    });

    $output = new BufferedOutput;
    $code = Artisan::call('cloud:repo:create', [
        '--framework' => 'laravel', '--name' => 'shop', '--repo' => 'acme/shop', '--token-file' => $directory->path('token.txt'),
        '--author-name' => 'Sam Example', '--author-email' => 'sam@example.com', '--features' => 'horizon', '--json' => true,
    ], $output);
    $directory->delete();

    expect($code)->toBe(1)
        ->and($output->fetch())->toContain('A feature could not be added.', 'could not be resolved')
        ->and(implode("\n", $commands))->not->toContain(' push ');
});
