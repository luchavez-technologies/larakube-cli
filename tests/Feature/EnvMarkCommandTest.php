<?php

use App\Data\ConfigData;
use App\Enums\AppFramework;
use App\Exceptions\MissingFlagException;
use Illuminate\Support\Facades\Artisan;
use Laravel\Prompts\Prompt;
use Spatie\TemporaryDirectory\TemporaryDirectory;

beforeEach(function (): void {
    Prompt::interactive(false);

    $this->temporaryDirectory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $this->tempDir = $this->temporaryDirectory->path();
    $this->originalDir = getcwd();
    chdir($this->tempDir);
});

afterEach(function (): void {
    chdir($this->originalDir);
    $this->temporaryDirectory->delete();
});

function envMarkSaveConfig(string $dir, array $overrides = []): ConfigData
{
    $config = ConfigData::from(array_merge([
        'name' => 'env-mark-test',
        'framework' => AppFramework::LARAVEL->value,
        'environments' => [
            'local' => [],
            'production' => [],
        ],
    ], $overrides));
    $config->setPath($dir);
    $config->saveToFile($dir);

    return $config;
}

test('env:mark errors outside a LaraKube project', function (): void {
    $this->artisan('env:mark', ['key' => 'MY_KEY', '--secret' => true])
        ->assertExitCode(1)
        ->expectsOutputToContain('inside a LaraKube project');
});

test('env:mark throws MissingFlagException non-interactively when key or flag is missing', function (): void {
    envMarkSaveConfig($this->tempDir);

    expect(fn () => $this->artisan('env:mark', ['--secret' => true]))
        ->toThrow(MissingFlagException::class, 'Missing required --key')
        ->and(fn () => $this->artisan('env:mark', ['key' => 'MY_KEY']))
        ->toThrow(MissingFlagException::class, 'Missing required --secret');
});

test('env:mark rejects invalid key names and conflicting flag combinations', function (): void {
    envMarkSaveConfig($this->tempDir);

    $this->artisan('env:mark', ['key' => '1BAD_KEY', '--secret' => true])
        ->assertExitCode(1)
        ->expectsOutputToContain('Invalid environment key');

    $this->artisan('env:mark', ['key' => 'MY_KEY', '--secret' => true, '--setting' => true])
        ->assertExitCode(1)
        ->expectsOutputToContain('Cannot combine --secret and --setting');

    $this->artisan('env:mark', ['key' => 'MY_KEY', '--build' => true, '--runtime' => true])
        ->assertExitCode(1)
        ->expectsOutputToContain('Cannot combine --build and --runtime');

    $this->artisan('env:mark', ['key' => 'MY_KEY', '--secret' => true, '--build' => true])
        ->assertExitCode(1)
        ->expectsOutputToContain('secret key cannot be marked build-time');

    $this->artisan('env:mark', ['key' => 'MY_KEY', '--reset' => true, '--secret' => true])
        ->assertExitCode(1)
        ->expectsOutputToContain('Cannot combine --reset');
});

test('env:mark refuses --build alone on a secret-classified key unless --setting is also passed', function (): void {
    envMarkSaveConfig($this->tempDir);

    $this->artisan('env:mark', ['key' => 'ALGOLIA_API_KEY', '--build' => true])
        ->assertExitCode(1)
        ->expectsOutputToContain('Pass --setting --build');

    $this->artisan('env:mark', ['key' => 'ALGOLIA_API_KEY', '--setting' => true, '--build' => true])
        ->assertExitCode(0);

    $reloaded = ConfigData::loadFromFile($this->tempDir);
    expect($reloaded->getEnvKeys()['ALGOLIA_API_KEY'] ?? null)
        ->toBe(['secret' => false, 'build' => true]);
});

test('env:mark persists overrides idempotently and resets cleanly', function (): void {
    envMarkSaveConfig($this->tempDir);

    $this->artisan('env:mark', ['key' => 'SIGNING_ENDPOINT', '--secret' => true])->assertExitCode(0);
    $this->artisan('env:mark', ['key' => 'SIGNING_ENDPOINT', '--secret' => true])->assertExitCode(0);
    $this->artisan('env:mark', ['key' => 'CUSTOM_BUILD_VAR', '--build' => true])->assertExitCode(0);
    $this->artisan('env:mark', ['key' => 'VITE_RUNTIME_ONLY', '--runtime' => true])->assertExitCode(0);

    $reloaded = ConfigData::loadFromFile($this->tempDir);
    expect($reloaded->getEnvKeys())->toBe([
        'CUSTOM_BUILD_VAR' => ['build' => true],
        'SIGNING_ENDPOINT' => ['secret' => true],
        'VITE_RUNTIME_ONLY' => ['build' => false],
    ]);

    foreach (['CUSTOM_BUILD_VAR', 'SIGNING_ENDPOINT', 'VITE_RUNTIME_ONLY'] as $key) {
        $this->artisan('env:mark', ['key' => $key, '--reset' => true])->assertExitCode(0);
    }

    // Idempotent when already reset, and empty envKeys is omitted from .larakube.json.
    $this->artisan('env:mark', ['key' => 'SIGNING_ENDPOINT', '--reset' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('No override was set');

    $raw = json_decode((string) file_get_contents($this->tempDir.'/.larakube.json'), true);
    expect($raw)->not->toHaveKey('envKeys');
});

test('env:mark --json emits structured override and classification details', function (): void {
    envMarkSaveConfig($this->tempDir);

    Artisan::call('env:mark', [
        'key' => 'ALGOLIA_API_KEY',
        '--setting' => true,
        '--build' => true,
        '--json' => true,
    ]);

    $payload = json_decode(Artisan::output(), true);

    expect($payload['success'] ?? null)->toBeTrue()
        ->and($payload['key'] ?? null)->toBe('ALGOLIA_API_KEY')
        ->and($payload['override'] ?? null)->toBe(['secret' => false, 'build' => true])
        ->and($payload['classification'] ?? null)->toBe([
            'managed' => false,
            'secret' => false,
            'build' => true,
            'reason' => 'override',
        ]);
});
