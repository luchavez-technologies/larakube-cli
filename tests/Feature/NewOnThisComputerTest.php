<?php

use App\Commands\NewCommand;
use App\Data\ConfigData;
use App\Enums\AppFramework;
use App\Services\Scaffolding\HostLaravelCli;
use Illuminate\Console\OutputStyle;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;

/** Runs the scaffolding step of `larakube new` and returns every command it ran. */
function scaffoldCommands(AppFramework $framework, string $laravelHelp, int $toolchainExit = 0, array $options = []): array
{
    $commands = [];
    Process::fake(function (PendingProcess $process) use (&$commands, $laravelHelp, $toolchainExit) {
        $commands[] = (string) $process->command;

        return str_contains((string) $process->command, 'laravel new --help')
            ? Process::result(output: $laravelHelp, exitCode: $toolchainExit)
            : Process::result(output: '');
    });

    $command = new class extends NewCommand
    {
        public function scaffold(ConfigData $config): void
        {
            $this->runLaravelNew('demo', $config);
        }
    };
    $command->setLaravel(app());
    $command->getDefinition()->addOption(new InputOption('no-interaction', 'n', InputOption::VALUE_NONE));
    $input = new ArrayInput(['name' => 'demo', ...array_fill_keys($options, true)], $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, new BufferedOutput));

    $config = new ConfigData(name: 'demo', framework: $framework);
    $config->setPath('/tmp/my projects/demo');

    $argv = $_SERVER['argv'];
    $_SERVER['argv'] = ['larakube', 'new', 'demo', ...$options];
    try {
        $command->scaffold($config);
    } finally {
        $_SERVER['argv'] = $argv;
    }

    return $commands;
}

const LARAVEL_CLI_HELP = "Options:\n  --php\n  --rust\n  --go\n";

test('a Go or Rust app is created with this computer\'s own tools, without a container', function (AppFramework $framework, string $flag, string $compiler): void {
    $commands = implode("\n", scaffoldCommands($framework, LARAVEL_CLI_HELP));

    expect($commands)->toContain("command -v {$compiler} ")
        ->toContain("cd '/tmp/my projects' && laravel new 'demo' '{$flag}'")
        ->not->toContain('larakube-builder');
})->with([
    'Go' => [AppFramework::LARAVEL_GO, '--go', 'go'],
    'Rust' => [AppFramework::LARAVEL_RUST, '--rust', 'cargo'],
]);

test('the builder container is used when a tool is missing, or `laravel` is the PHP-only installer', function (string $help, int $exit): void {
    $commands = implode("\n", scaffoldCommands(AppFramework::LARAVEL_RUST, $help, $exit));

    expect($commands)->toContain('larakube-builder/rust:1.100')
        ->not->toContain("&& laravel new 'demo'");
})->with([
    'missing tool' => ['', 127],
    'PHP-only installer' => ["Options:\n  --react\n", 0],
]);

test('--container skips the check and is not passed on to the Laravel CLI', function (): void {
    expect(implode("\n", scaffoldCommands(AppFramework::LARAVEL_RUST, LARAVEL_CLI_HELP, options: ['--container'])))
        ->toContain('larakube-builder/rust:1.100')
        ->not->toContain('--help')
        ->not->toContain('--container');
});

test('a PHP app always uses the builder container', function (): void {
    expect(implode("\n", scaffoldCommands(AppFramework::LARAVEL, LARAVEL_CLI_HELP)))
        ->toContain('larakube-builder/php:')
        ->not->toContain('--help');
});

test('flags for the Laravel CLI are quoted', function (): void {
    expect(HostLaravelCli::command('/tmp/x', 'demo', 'rust', ['--using=a b']))->toBe("cd '/tmp/x' && laravel new 'demo' '--rust' '--using=a b'");
});
