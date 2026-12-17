<?php

use App\Data\ConfigData;
use App\Data\EnvironmentData;
use App\Exceptions\ReservedEnvironmentException;
use App\Listeners\RefusePublishEnvironment;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

function publishProject(): ConfigData
{
    $config = new ConfigData(name: 'shop');
    $config->setEnvironments(['local', 'staging', 'publish']);

    return $config;
}

test('publish is never one of the environments the app runs in', function (): void {
    $config = publishProject();

    expect($config->getEnvironments())->toBe(['local', 'staging'])
        ->and($config->getCloudEnvironments())->toBe(['staging'])
        ->and($config->getTunableEnvironments())->toBe(['local', 'staging', 'publish']);
});

test('saving drops everything from publish that an install has its own of', function (): void {
    $folder = TemporaryDirectory::make()->deleteWhenDestroyed();
    $config = publishProject();
    $config->environments['publish'] = new EnvironmentData(plex: ['postgres'], hosts: ['web' => 'shop.example.com'], namespace: 'shop', replicas: ['web' => 2]);
    $config->saveToFile($folder->path());

    expect(json_decode((string) file_get_contents($folder->path('.larakube.json')), true)['environments']['publish'])
        ->toBe(['excludeFeatures' => [], 'registry' => null, 'resources' => [], 'replicas' => ['web' => 2]])
        ->and(ConfigData::loadFromFile($folder->path())->getReplicas('publish', 'web'))->toBe(2);
});

/** @param  array<string, mixed>  $arguments */
function startCommand(string $command, array $arguments): void
{
    $input = new ArrayInput($arguments);
    $input->bind(app(Kernel::class)->all()[$command]->getDefinition());
    (new RefusePublishEnvironment)->handle(new CommandStarting($command, $input, new NullOutput));
}

test('commands refuse publish as an environment', function (string $command, array $arguments): void {
    expect(fn () => startCommand($command, $arguments))->toThrow(ReservedEnvironmentException::class, 'reserved');
})->with([
    ['env', ['name' => 'publish']],
    ['cloud:deploy', ['environment' => 'publish']],
    ['cloud:configure', ['environment' => 'Publish']],
    ['env:destroy', ['environment' => 'publish']],
    ['autoscale', ['environment' => 'publish']],
]);

test('resources and replicas accept publish, and other names are left alone', function (): void {
    startCommand('resources', ['environment' => 'publish']);
    startCommand('replicas', ['environment' => 'publish']);
    startCommand('cloud:deploy', ['environment' => 'staging']);
})->throwsNoExceptions();

test('larakube resources edits the publish environment', function (): void {
    $folder = TemporaryDirectory::make()->deleteWhenDestroyed();
    publishProject()->saveToFile($folder->path());
    $before = getcwd();
    chdir($folder->path());

    try {
        $exit = Artisan::call('resources', ['environment' => 'publish', '--component' => 'web', '--limits-memory' => '1Gi', '--json' => true]);
    } finally {
        chdir((string) $before);
    }

    expect($exit)->toBe(0)
        ->and(ConfigData::loadFromFile($folder->path())->getResources('publish', 'web')['limits']['memory'])->toBe('1Gi');
});
