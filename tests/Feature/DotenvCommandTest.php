<?php

/**
 * `dotenv` diffs a local .env.<env> against the ConfigMap + Secret in the
 * cluster. Every kubectl call is faked via Process::fake(); patterns match on
 * the object names (`laravel-config`/`laravel-secrets`) and on `auth can-i`,
 * which is unambiguous and survives escapeshellarg() quoting the `get <kind>`.
 *
 * Secret VALUES are masked unless --reveal AND the caller's context may read
 * Secrets (`auth can-i get secrets` → yes). We assert one substring per
 * artisan() call — Illuminate's expectsOutputToContain() only credits the first
 * registered expectation when two substrings can land on the same doWrite().
 */

use App\Data\ConfigData;
use App\Enums\DatabaseDriver;
use Illuminate\Support\Facades\Process;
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

function saveDotenvConfig(string $dir): void
{
    $config = ConfigData::from([
        'name' => 'dotenv-test',
        'serverVariation' => 'fpm-nginx',
        'phpVersion' => '8.5',
        'database' => 'postgres',
        'environments' => [
            'local' => [],
            'production' => [],
        ],
    ]);
    $config->setDatabase(DatabaseDriver::POSTGRESQL);
    $config->setCloud('production', ['context' => 'fake-ctx']);
    $config->setPath($dir);
    $config->saveToFile($dir);
}

/** @param  array<string, string>  $lines */
function writeDotenv(string $dir, array $lines): void
{
    $body = '';
    foreach ($lines as $key => $value) {
        $body .= "{$key}={$value}\n";
    }
    file_put_contents($dir.'/.env.production', $body);
}

/**
 * ConfigMap `.data` is plaintext; Secret `.data` is base64. `auth can-i` prints
 * yes/no. Patterns are checked in order, so `auth can-i` is listed first.
 *
 * @param  array<string, string>  $secret
 * @param  array<string, string>  $config
 */
function fakeKubectl(string $canI, array $secret, array $config): void
{
    Process::fake([
        '*auth can-i*' => $canI."\n",
        '*laravel-secrets*' => json_encode(['data' => array_map('base64_encode', $secret)]),
        '*laravel-config*' => json_encode(['data' => $config]),
        '*' => '',
    ]);
}

test('dotenv flags a drifted config value', function (): void {
    saveDotenvConfig($this->tempDir);
    writeDotenv($this->tempDir, ['APP_URL' => 'https://local.test']);
    fakeKubectl('yes', [], ['APP_URL' => 'https://prod.example']);

    $this->artisan('dotenv', ['environment' => 'production'])
        ->assertExitCode(0)
        ->expectsOutputToContain('drift');
});

test('dotenv reports in-sync when local and cluster match', function (): void {
    saveDotenvConfig($this->tempDir);
    writeDotenv($this->tempDir, ['APP_URL' => 'https://same.example']);
    fakeKubectl('yes', [], ['APP_URL' => 'https://same.example']);

    $this->artisan('dotenv', ['environment' => 'production'])
        ->assertExitCode(0)
        ->expectsOutputToContain('in sync');
});

test('dotenv masks secret values by default', function (): void {
    saveDotenvConfig($this->tempDir);
    writeDotenv($this->tempDir, ['AIRTABLE_API_KEY' => 'key_live_123']);
    fakeKubectl('yes', ['AIRTABLE_API_KEY' => 'key_live_123'], []);

    $this->artisan('dotenv', ['environment' => 'production'])
        ->assertExitCode(0)
        ->doesntExpectOutputToContain('key_live_123');
});

test('dotenv --reveal prints secret values when the context may read secrets', function (): void {
    saveDotenvConfig($this->tempDir);
    writeDotenv($this->tempDir, ['AIRTABLE_API_KEY' => 'key_live_123']);
    fakeKubectl('yes', ['AIRTABLE_API_KEY' => 'key_live_123'], []);

    $this->artisan('dotenv', ['environment' => 'production', '--reveal' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('key_live_123');
});

test('dotenv --reveal is refused when the context cannot read secrets', function (): void {
    saveDotenvConfig($this->tempDir);
    writeDotenv($this->tempDir, ['AIRTABLE_API_KEY' => 'key_live_123']);
    fakeKubectl('no', ['AIRTABLE_API_KEY' => 'key_live_123'], []);

    $this->artisan('dotenv', ['environment' => 'production', '--reveal' => true])
        ->assertExitCode(0)
        ->doesntExpectOutputToContain('key_live_123');
});

test('dotenv still compares config values without secret access', function (): void {
    saveDotenvConfig($this->tempDir);
    writeDotenv($this->tempDir, ['APP_URL' => 'https://prod.example', 'AIRTABLE_API_KEY' => 'key_live_123']);
    fakeKubectl('no', [], ['APP_URL' => 'https://prod.example']);

    $this->artisan('dotenv', ['environment' => 'production'])
        ->assertExitCode(0)
        ->expectsOutputToContain('APP_URL');
});

test('dotenv notes that secrets are hidden without access', function (): void {
    saveDotenvConfig($this->tempDir);
    writeDotenv($this->tempDir, ['AIRTABLE_API_KEY' => 'key_live_123']);
    fakeKubectl('no', [], []);

    $this->artisan('dotenv', ['environment' => 'production'])
        ->assertExitCode(0)
        ->expectsOutputToContain('hidden');
});

test('dotenv warns when the env file is missing', function (): void {
    saveDotenvConfig($this->tempDir);
    fakeKubectl('yes', [], []);

    $this->artisan('dotenv', ['environment' => 'production'])
        ->assertExitCode(0)
        ->expectsOutputToContain('nothing to compare');
});

test('dotenv must be run inside a project', function (): void {
    // No .larakube.json in this tempDir — getProjectConfig() returns null.
    $this->artisan('dotenv')
        ->assertExitCode(1)
        ->expectsOutputToContain('inside a LaraKube project');
});

test('dotenv --strict exits 1 on real drift', function (): void {
    saveDotenvConfig($this->tempDir);
    writeDotenv($this->tempDir, ['APP_URL' => 'https://local.test']);
    fakeKubectl('yes', [], ['APP_URL' => 'https://prod.example']);

    $this->artisan('dotenv', ['environment' => 'production', '--strict' => true])
        ->assertExitCode(1)
        ->expectsOutputToContain('drift');
});

test('dotenv --strict exits 0 when everything is in sync', function (): void {
    saveDotenvConfig($this->tempDir);
    writeDotenv($this->tempDir, ['APP_URL' => 'https://same.example']);
    fakeKubectl('yes', [], ['APP_URL' => 'https://same.example']);

    $this->artisan('dotenv', ['environment' => 'production', '--strict' => true])
        ->assertExitCode(0);
});

test('dotenv --strict never fails on a Plex/OpenBao-rotated key even when it differs', function (): void {
    $config = ConfigData::from([
        'name' => 'dotenv-test',
        'serverVariation' => 'fpm-nginx',
        'phpVersion' => '8.5',
        'database' => 'postgres',
        'environments' => [
            'local' => [],
            'production' => ['plex' => ['postgres']],
        ],
    ]);
    $config->setDatabase(DatabaseDriver::POSTGRESQL);
    $config->setCloud('production', ['context' => 'fake-ctx']);
    $config->setPath($this->tempDir);
    $config->saveToFile($this->tempDir);

    // Local file has a stale password; the cluster has the rotated one —
    // exactly what OpenBao's static-role rotation produces over time.
    writeDotenv($this->tempDir, ['DB_PASSWORD' => 'stale-local-password']);
    fakeKubectl('yes', ['DB_PASSWORD' => 'rotated-cluster-password'], []);

    $this->artisan('dotenv', ['environment' => 'production', '--strict' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('excluded from drift');
});

test('dotenv --json outputs structured drift data', function (): void {
    saveDotenvConfig($this->tempDir);
    writeDotenv($this->tempDir, ['APP_URL' => 'https://local.example', 'APP_KEY' => 'base64:local']);
    fakeKubectl('yes', ['APP_KEY' => 'base64:cluster'], ['APP_URL' => 'https://local.example']);

    $this->artisan('dotenv', ['environment' => 'production', '--json' => true])
        ->assertExitCode(0);
});

test('dotenv --json marks keys that are present but empty, even when masked', function (): void {
    saveDotenvConfig($this->tempDir);
    writeDotenv($this->tempDir, ['APP_URL' => 'https://local.example', 'PAYMONGO_SECRET_KEY' => '', 'APP_KEY' => 'base64:local']);
    fakeKubectl('yes', [], []);

    Illuminate\Support\Facades\Artisan::call('dotenv', ['environment' => 'production', '--json' => true]);
    $items = collect(json_decode(Illuminate\Support\Facades\Artisan::output(), true)['items'] ?? [])->keyBy('key');

    expect($items['PAYMONGO_SECRET_KEY']['isBlank'] ?? null)->toBeTrue()
        ->and($items['APP_KEY']['isBlank'] ?? null)->toBeFalse();
});

test('dotenv treats values with embedded credentials, PEM blocks, or service-account private keys as secret', function (): void {
    saveDotenvConfig($this->tempDir);
    writeDotenv($this->tempDir, [
        'DATABASE_URL' => 'postgres://app:hunter2@db:5432/app',
        'TLS_CERT' => '-----BEGIN PRIVATE KEY-----abc',
        'SIGNER' => '{"type":"service_account","private_key":"secret"}',
        'REDIS_URL' => 'redis://redis:6379',
    ]);
    fakeKubectl('yes', [], [
        'DATABASE_URL' => 'postgres://app:hunter2@db:5432/app',
        'TLS_CERT' => '-----BEGIN PRIVATE KEY-----abc',
        'SIGNER' => '{"type":"service_account","private_key":"secret"}',
        'REDIS_URL' => 'redis://redis:6379',
    ]);

    Illuminate\Support\Facades\Artisan::call('dotenv', ['environment' => 'production', '--json' => true]);
    $items = collect(json_decode(Illuminate\Support\Facades\Artisan::output(), true)['items'] ?? [])->keyBy('key');

    expect($items['DATABASE_URL']['isSecret'] ?? null)->toBeTrue()
        ->and($items['DATABASE_URL']['local'] ?? null)->toBe('••••••')
        ->and($items['TLS_CERT']['isSecret'] ?? null)->toBeTrue()
        ->and($items['TLS_CERT']['local'] ?? null)->toBe('••••••')
        ->and($items['SIGNER']['isSecret'] ?? null)->toBeTrue()
        ->and($items['SIGNER']['local'] ?? null)->toBe('••••••')
        ->and($items['REDIS_URL']['isSecret'] ?? null)->toBeFalse()
        ->and($items['REDIS_URL']['local'] ?? null)->toBe('redis://redis:6379');
});

test('dotenv --json includes owner, secret, build, and reason on every row', function (): void {
    saveDotenvConfig($this->tempDir);
    writeDotenv($this->tempDir, [
        'APP_URL' => 'https://prod.example',
        'DB_PASSWORD' => 'db-pass',
        'APP_KEY' => 'base64:local',
        'APP_NAME' => 'My App',
        'VITE_APP_NAME' => '${APP_NAME}',
        'CUSTOM_FLAG' => 'enabled',
    ]);
    fakeKubectl('yes', ['DB_PASSWORD' => 'db-pass', 'APP_KEY' => 'base64:local'], ['APP_URL' => 'https://prod.example']);

    Illuminate\Support\Facades\Artisan::call('dotenv', ['environment' => 'production', '--json' => true]);
    $items = collect(json_decode(Illuminate\Support\Facades\Artisan::output(), true)['items'] ?? [])->keyBy('key');

    expect($items['APP_URL'])->toMatchArray(['owner' => 'managed', 'secret' => false, 'build' => false, 'reason' => 'component-public'])
        ->and($items['DB_PASSWORD'])->toMatchArray(['owner' => 'managed', 'secret' => true, 'build' => false, 'reason' => 'component-secret'])
        ->and($items['APP_KEY'])->toMatchArray(['owner' => 'app', 'secret' => true, 'build' => false, 'reason' => 'name:KEY'])
        ->and($items['VITE_APP_NAME'])->toMatchArray(['owner' => 'app', 'secret' => false, 'build' => true, 'reason' => 'framework-prefix:VITE_'])
        ->and($items['APP_NAME'])->toMatchArray(['owner' => 'app', 'secret' => false, 'build' => true, 'reason' => 'reference-of:VITE_APP_NAME'])
        ->and($items['CUSTOM_FLAG'])->toMatchArray(['owner' => 'app', 'secret' => false, 'build' => false, 'reason' => 'default']);
});

test('dotenv --classify classifies a single key without contacting the cluster', function (): void {
    saveDotenvConfig($this->tempDir);
    $config = ConfigData::loadFromFile($this->tempDir);
    $config->setEnvKeyOverride('CUSTOM_WEBHOOK', secret: true);
    $config->saveToFile($this->tempDir);

    Process::fake();

    Illuminate\Support\Facades\Artisan::call('dotenv', [
        'environment' => 'production',
        '--classify' => 'STRIPE_TOKEN',
        '--json' => true,
    ]);
    $token = json_decode(Illuminate\Support\Facades\Artisan::output(), true);

    Illuminate\Support\Facades\Artisan::call('dotenv', [
        'environment' => 'production',
        '--classify' => 'VITE_API_URL',
        '--json' => true,
    ]);
    $vite = json_decode(Illuminate\Support\Facades\Artisan::output(), true);

    Illuminate\Support\Facades\Artisan::call('dotenv', [
        'environment' => 'production',
        '--classify' => 'DATABASE_URL',
        '--value' => 'postgres://u:p@h/db',
        '--json' => true,
    ]);
    $url = json_decode(Illuminate\Support\Facades\Artisan::output(), true);

    Illuminate\Support\Facades\Artisan::call('dotenv', [
        'environment' => 'production',
        '--classify' => 'CUSTOM_WEBHOOK',
        '--json' => true,
    ]);
    $override = json_decode(Illuminate\Support\Facades\Artisan::output(), true);

    expect($token)->toMatchArray(['success' => true, 'key' => 'STRIPE_TOKEN', 'owner' => 'app', 'managed' => false, 'secret' => true, 'build' => false, 'reason' => 'name:TOKEN'])
        ->and($vite)->toMatchArray(['success' => true, 'key' => 'VITE_API_URL', 'owner' => 'app', 'managed' => false, 'secret' => false, 'build' => true, 'reason' => 'framework-prefix:VITE_'])
        ->and($url)->toMatchArray(['success' => true, 'key' => 'DATABASE_URL', 'owner' => 'app', 'secret' => true, 'build' => false, 'reason' => 'value:url-credentials'])
        ->and($override)->toMatchArray(['success' => true, 'key' => 'CUSTOM_WEBHOOK', 'owner' => 'app', 'secret' => true, 'build' => false, 'reason' => 'override']);

    Process::assertNothingRan();
});
