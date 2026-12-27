<?php

use App\Commands\RestartCommand;
use App\Data\ConfigData;
use App\Enums\DatabaseDriver;
use App\Enums\ServerVariation;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;

/** @return array<string, mixed> */
function restartCommandDeployments(): array
{
    $deployment = fn (string $name, string $image, array $labels = []): array => [
        'metadata' => ['name' => $name, 'labels' => $labels],
        'spec' => ['template' => ['spec' => ['containers' => [['name' => 'php', 'image' => $image]]]]],
    ];

    return ['items' => [
        $deployment('horizon', 'registry.example.com/shop@sha256:'.str_repeat('a', 64)),
        $deployment('postgres', 'postgres:18'),
        $deployment('web', 'registry.example.com/shop:abc123'),
        $deployment('reverb', 'registry.example.com/shop:abc123'),
        $deployment('web-preview', 'registry.example.com/shop:abc123', ['luchtech.dev/preview' => 'true']),
        $deployment('redis', 'valkey/valkey:8'),
    ]];
}

test('only the Deployments running the app image are restarted, web first, never databases or previews', function (): void {
    expect(RestartCommand::appDeployments(restartCommandDeployments(), 'web'))->toBe(['web', 'horizon', 'reverb'])
        ->and(RestartCommand::appDeployments(['items' => []], 'web'))->toBeEmpty();
});

test('restart rolls each app Deployment and waits until it is ready', function (): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $config = new ConfigData(name: 'shop');
    $config->setServerVariation(ServerVariation::FRANKENPHP);
    $config->setDatabase(DatabaseDriver::POSTGRESQL);
    $config->saveToFile($directory->path());

    Process::fake([
        '*get deployments*' => Process::result(output: (string) json_encode(restartCommandDeployments())),
        '*rollout restart*' => Process::result(output: 'restarted'),
        '*rollout status*' => Process::result(output: 'successfully rolled out'),
        '*' => Process::result(),
    ]);

    $original = getcwd();
    chdir($directory->path());

    try {
        $this->artisan('restart', ['environment' => 'local', '--json' => true])
            ->expectsOutputToContain('"restarted":["web","horizon","reverb"]')
            ->assertExitCode(0);
    } finally {
        chdir($original);
    }

    Process::assertDidntRun(fn ($process): bool => str_contains((string) $process->command, 'deployment/postgres'));
    Process::assertRan(fn ($process): bool => str_contains((string) $process->command, "rollout status deployment/'web'"));
});

test('restart stops and says which Deployment never became ready', function (): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $config = new ConfigData(name: 'shop');
    $config->setServerVariation(ServerVariation::FRANKENPHP);
    $config->saveToFile($directory->path());

    Process::fake([
        '*get deployments*' => Process::result(output: (string) json_encode(restartCommandDeployments())),
        '*rollout restart*' => Process::result(output: 'restarted'),
        "*rollout status deployment/'horizon'*" => Process::result(errorOutput: 'timed out', exitCode: 1),
        '*rollout status*' => Process::result(output: 'successfully rolled out'),
        '*' => Process::result(),
    ]);

    $original = getcwd();
    chdir($directory->path());

    try {
        $this->artisan('restart', ['environment' => 'local', '--json' => true])
            ->expectsOutputToContain('horizon restarted but never became ready')
            ->assertExitCode(1);
    } finally {
        chdir($original);
    }
});

test('restart without an environment fails clearly when it cannot ask', function (): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    (new ConfigData(name: 'shop'))->saveToFile($directory->path());
    $original = getcwd();
    chdir($directory->path());

    try {
        $this->artisan('restart', ['--no-interaction' => true])->assertExitCode(1);
    } finally {
        chdir($original);
    }
});

test('restart finds the Deployment of a project that is not PHP', function (): void {
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $config = new ConfigData(name: 'shop', framework: App\Enums\AppFramework::LARAVEL_RUST);
    $config->setDatabase(DatabaseDriver::POSTGRESQL);
    $config->saveToFile($directory->path());

    Process::fake([
        '*get deployments*' => Process::result(output: (string) json_encode(['items' => [[
            'metadata' => ['name' => 'shop-laravel-rust', 'labels' => []],
            'spec' => ['template' => ['spec' => ['containers' => [['name' => 'laravel-rust', 'image' => 'registry.example.com/shop:abc123'], ['name' => 'vite', 'image' => 'node:24-alpine']]]]],
        ]]])),
        '*' => Process::result(output: 'ok'),
    ]);

    $original = getcwd();
    chdir($directory->path());

    try {
        $this->artisan('restart', ['environment' => 'local', '--json' => true])
            ->expectsOutputToContain('"restarted":["shop-laravel-rust"]')
            ->assertExitCode(0);
    } finally {
        chdir($original);
    }
});
