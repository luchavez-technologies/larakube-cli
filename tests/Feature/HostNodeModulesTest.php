<?php

use App\Data\ConfigData;
use App\Enums\FrontendStack;
use App\Enums\LaravelFeature;
use App\Enums\PackageManager;
use App\Support\HostNodeModules;
use App\Traits\EnsuresHostDependencies;
use App\Traits\InteractsWithArchitecturalEngine;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;

/** A React project; $systems are the systems its installed packages are for, null when nothing is installed. */
function nodeProject(?array $systems, bool $ssr = false): ConfigData
{
    static $keep = [];
    $keep[] = $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    $path = $dir->path();
    mkdir("{$path}/vendor");
    file_put_contents("{$path}/package-lock.json", '{}');
    if ($systems !== null) {
        mkdir("{$path}/node_modules");
        file_put_contents("{$path}/node_modules/.package-lock.json", json_encode(['packages' => [
            'node_modules/react' => ['version' => '19.0.0'],
            'node_modules/binding' => ['os' => $systems],
        ]]));
    }

    $config = new ConfigData(name: 'shop');
    $config->setPath($path);
    $config->setFrontend(FrontendStack::REACT);
    $config->setPackageManager(PackageManager::NPM);
    if ($ssr) {
        $config->addFeature(LaravelFeature::SSR);
    }

    return $config;
}

/** Runs one step with npm on this computer or not, and returns what ran here and in containers. */
function nodeStep(ConfigData $config, bool $npmHere, string $step, int $installExit = 0): object
{
    Process::fake(fn (PendingProcess $p) => str_starts_with((string) $p->command, 'command -v npm')
        ? Process::result(exitCode: $npmHere ? 0 : 1)
        : Process::result(output: 'image-id'));

    $host = new class
    {
        use EnsuresHostDependencies, InteractsWithArchitecturalEngine;

        /** @var list<string> */
        public array $here = [];

        /** @var list<array{string, string}> */
        public array $containers = [];

        public array $warnings = [];

        public int $installExit = 0;

        public function up(ConfigData $config): void
        {
            $this->ensureHostDependencies($config, 'local');
        }

        public function addPackage(ConfigData $config): void
        {
            $this->runJsInContainer($config, $config->getPath(), 'npm install --save-dev pusher-js && npm run build');
        }

        protected function runInContainer(string $command, string $path, string $type = 'php', string $envs = '', ?string $image = null): void
        {
            $this->containers[] = [$command, $envs];
        }

        protected function runStreaming(string $command, int $timeoutSeconds = 0, array $env = []): int
        {
            $this->here[] = preg_replace('/^cd .* && /', '', $command);

            return $this->installExit;
        }

        protected function laraKubeInfo(string $message): void {}

        protected function laraKubeWarn(string $message): void
        {
            $this->warnings[] = $message;
        }
    };
    $host->installExit = $installExit;
    $host->{$step}($config);

    return $host;
}

function otherSystem(): string
{
    return HostNodeModules::thisSystem() === 'darwin' ? 'linux' : 'darwin';
}

test('up makes node_modules work on this computer when npm is here', function (?array $systems, array $expected): void {
    $host = nodeStep(nodeProject($systems), true, 'up');

    expect($host->here)->toBe($expected)->and($host->containers)->toBe([]);
})->with([
    'nothing installed' => [null, ['npm install']],
    'installed for another system' => fn () => [[otherSystem()], ['npm ci']],
    'installed for this system' => fn () => [[HostNodeModules::thisSystem(), 'other'], []],
]);

test('an empty folder left by a container counts as missing', function (): void {
    $config = nodeProject(null);
    mkdir($config->getPath().'/node_modules');

    expect(HostNodeModules::isMissing($config->getPath()))->toBeTrue()
        ->and(nodeStep($config, true, 'up')->here)->toBe(['npm install']);
});

test('without npm here, a container fills the folder and an existing one is left alone', function (): void {
    expect(nodeStep(nodeProject(null), false, 'up')->containers)->toBe([['npm install', '']])
        ->and(nodeStep(nodeProject([otherSystem()]), false, 'up'))->here->toBe([])->containers->toBe([]);
});

test('a failed install here only warns', function (): void {
    $host = nodeStep(nodeProject(null), true, 'up', installExit: 1);

    expect($host->warnings)->toHaveCount(1)->and($host->warnings[0])->toContain('not affected');
});

test('the SSR bundle is built with the container\'s own packages', function (): void {
    expect(nodeStep(nodeProject([HostNodeModules::thisSystem()], ssr: true), true, 'up')->containers)
        ->toBe([['npm install && npm run build:ssr', HostNodeModules::OWN_COPY]])
        ->and(nodeStep(nodeProject(['darwin'], ssr: true), false, 'up')->containers)
        ->toBe([['npm install && npm run build:ssr', HostNodeModules::OWN_COPY]])
        ->and(nodeStep(nodeProject(['linux'], ssr: true), false, 'up')->containers)
        ->toBe([['npm run build:ssr', '']]);
});

test('adding a JavaScript package builds in a container and updates this computer\'s folder', function (): void {
    $host = nodeStep(nodeProject([HostNodeModules::thisSystem()]), true, 'addPackage');
    expect($host->containers)->toBe([['npm install && npm install --save-dev pusher-js && npm run build', HostNodeModules::OWN_COPY]])
        ->and($host->here)->toBe(['npm install']);

    $without = nodeStep(nodeProject(['linux']), false, 'addPackage');
    expect($without->containers)->toBe([['npm install --save-dev pusher-js && npm run build', '']])
        ->and($without->here)->toBe([]);
});

test('a package that excludes a system is not for it', function (): void {
    $config = nodeProject(['!win32']);

    expect(HostNodeModules::isFor($config->getPath(), 'win32'))->toBeFalse()
        ->and(HostNodeModules::isFor($config->getPath(), 'darwin'))->toBeTrue();
});
