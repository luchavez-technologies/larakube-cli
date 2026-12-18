<?php

use App\Data\ConfigData;
use App\Enums\AppFramework;
use App\Enums\DatabaseDriver;
use App\Http\Integrations\OpenBao\Requests\DynamicNoBodyRequest;
use App\Http\Integrations\OpenBao\Requests\DynamicRequest;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Laravel\Prompts\Prompt;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;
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
    MockClient::destroyGlobal();
});

function savePushTestConfig(string $dir, array $envOverrides = []): void
{
    $config = ConfigData::from([
        'name' => 'push-test',
        'serverVariation' => 'fpm-nginx',
        'phpVersion' => '8.5',
        'database' => 'postgres',
        'environments' => [
            'local' => [],
            'production' => $envOverrides,
        ],
    ]);
    $config->setDatabase(DatabaseDriver::POSTGRESQL);
    $config->setCloud('production', ['context' => 'fake-ctx']);
    $config->setPath($dir);
    $config->saveToFile($dir);
}

/** @param  array<string, string>  $lines */
function writePushEnvFile(string $dir, array $lines): void
{
    $body = '';
    foreach ($lines as $key => $value) {
        $body .= "{$key}={$value}\n";
    }
    file_put_contents($dir.'/.env.production', $body);
}

test('dotenv:push must be run inside a project', function (): void {
    openBaoRegistered();
    $this->artisan('dotenv:push')
        ->assertExitCode(1)
        ->expectsOutputToContain('inside a LaraKube project');
});

test('dotenv:push errors when .env.<environment> does not exist', function (): void {
    openBaoRegistered();
    savePushTestConfig($this->tempDir);

    $this->artisan('dotenv:push', ['environment' => 'production'])
        ->assertExitCode(1)
        ->expectsOutputToContain('nothing to push');
});

test('dotenv:push warns and skips a Plex/OpenBao-managed key', function (): void {
    openBaoRegistered();
    savePushTestConfig($this->tempDir, ['plex' => ['postgres']]);
    writePushEnvFile($this->tempDir, ['DB_PASSWORD' => 'should-not-be-pushed', 'APP_KEY' => 'base64:abc']);

    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: '', exitCode: 1),
        '*create configmap*' => Process::result(output: 'configured'),
        '*create secret generic laravel-secrets*' => Process::result(output: 'configured'),
        '*' => Process::result(),
    ]);

    $this->artisan('dotenv:push', ['environment' => 'production'])
        ->assertExitCode(0)
        ->expectsOutputToContain('DB_PASSWORD — managed by Plex/OpenBao, excluded from push');
});

test('dotenv:push writes directly to the cluster Secret when OpenBao is absent', function (): void {
    openBaoRegistered();
    savePushTestConfig($this->tempDir);
    writePushEnvFile($this->tempDir, ['APP_KEY' => 'base64:abc', 'DB_PASSWORD' => 'super-secret']);

    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: '', exitCode: 1),
        '*create namespace*' => Process::result(output: 'configured'),
        '*create configmap*' => Process::result(output: 'configured'),
        '*create secret generic laravel-secrets*' => Process::result(output: 'configured'),
        '*' => Process::result(),
    ]);

    $this->artisan('dotenv:push', ['environment' => 'production'])
        ->assertExitCode(0)
        ->expectsOutputToContain('OpenBao not detected')
        ->expectsOutputToContain("Pushed .env.production to 'laravel-secrets'");

    Process::assertRan(fn ($process) => str_contains($process->command, 'apply -f -')
        && str_contains((string) $process->input, '"laravel-secrets"')
        && str_contains((string) $process->input, base64_encode('super-secret')));
    Process::assertNotRan(fn ($process) => str_contains($process->command, 'super-secret'));
});

test('dotenv:push writes each secret key into OpenBao, scoped by app, when OpenBao is present', function (): void {
    openBaoRegistered();
    savePushTestConfig($this->tempDir);
    writePushEnvFile($this->tempDir, ['APP_KEY' => 'base64:abc']);

    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*port-forward*' => Process::result(output: ''),
        '*create namespace*' => Process::result(output: 'configured'),
        '*apply -f *' => Process::result(output: 'applied'),
        '*' => Process::result(),
    ]);

    Saloon::fake([
        DynamicRequest::class => MockResponse::make([]),
        DynamicNoBodyRequest::class => openBaoFake([
            '*/v1/secret/metadata/production/push-test*' => ['data' => ['keys' => ['APP_KEY']]],
        ], default: ['data' => ['data' => ['value' => 'base64:abc']]]),
    ]);

    $this->artisan('dotenv:push', ['environment' => 'production'])
        ->assertExitCode(0)
        ->expectsOutputToContain("synced 'laravel-secrets'");

    Saloon::assertSent(fn ($request) => $request instanceof DynamicRequest
        && str_contains($request->resolveEndpoint(), '/v1/secret/data/production/push-test/APP_KEY')
        && $request->body()->get('data')['value'] === 'base64:abc');
});

test('dotenv:push never sends S3 keys: not the Commons admin key, and not the .env copy (storage-login delivers them)', function (): void {
    openBaoRegistered();
    savePushTestConfig($this->tempDir, ['plex' => ['postgres', 'seaweedfs']]);
    writePushEnvFile($this->tempDir, [
        'APP_KEY' => 'base64:abc',
        'FILESYSTEM_DISK' => 's3',
        'AWS_ACCESS_KEY_ID' => 'stale-access',
        'AWS_SECRET_ACCESS_KEY' => 'stale-secret',
    ]);
    $config = ConfigData::loadFromFile($this->tempDir);
    $config->setObjectStorage(App\Enums\StorageDriver::SEAWEEDFS);
    $config->saveToFile($this->tempDir);

    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*get secret plex-admin*S3_ACCESS_KEY*' => Process::result(output: base64_encode('commons-access')),
        '*get secret plex-admin*S3_SECRET_KEY*' => Process::result(output: base64_encode('commons-secret')),
        '*port-forward*' => Process::result(output: ''),
        '*create namespace*' => Process::result(output: 'configured'),
        '*apply -f *' => Process::result(output: 'applied'),
        '*' => Process::result(),
    ]);

    Saloon::fake([
        DynamicRequest::class => MockResponse::make([]),
        DynamicNoBodyRequest::class => openBaoFake([
            '*/v1/secret/metadata/production/push-test*' => ['data' => ['keys' => ['APP_KEY', 'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY']]],
        ], default: ['data' => ['data' => ['value' => 'x']]]),
    ]);

    $this->artisan('dotenv:push', ['environment' => 'production'])
        ->assertExitCode(0)
        ->doesntExpectOutputToContain('read from the Plex Commons');

    $sentKey = fn (string $key) => fn ($request): bool => $request instanceof DynamicRequest
        && str_ends_with($request->resolveEndpoint(), "/production/push-test/{$key}");

    Saloon::assertNotSent($sentKey('AWS_ACCESS_KEY_ID'));
    Saloon::assertNotSent($sentKey('AWS_SECRET_ACCESS_KEY'));
    Saloon::assertSent($sentKey('APP_KEY'));
});

test('dotenv:push on a static site uploads PRODUCTION_BUILD_ENV to Forgejo without writing cluster secrets', function (): void {
    $config = ConfigData::from([
        'name' => 'docs',
        'framework' => AppFramework::DOCUSAURUS->value,
        'environments' => [
            'local' => [],
            'production' => [],
        ],
    ]);
    $config->setPath($this->tempDir);
    $config->saveToFile($this->tempDir);

    writePushEnvFile($this->tempDir, [
        'ALGOLIA_APP_ID' => 'L42693MTAB',
        'ALGOLIA_API_KEY' => 'search-only-key',
        'ALGOLIA_INDEX_NAME' => 'LaraKube Documentation',
    ]);

    $uploadedPayload = null;

    Process::fake([
        'command -v tea' => '/usr/local/bin/tea',
        'git remote get-url origin' => 'git@git.luchtech.dev:luchaveztech/larakube-docs.git',
        '*logins list --output json' => json_encode([
            ['name' => 'git.luchtech.dev', 'url' => 'https://git.luchtech.dev'],
        ]),
        '*actions secrets create*' => function (PendingProcess $process) use (&$uploadedPayload) {
            preg_match("/^cat '([^']+)'/", $process->command, $matches);
            if (isset($matches[1]) && is_file($matches[1])) {
                $uploadedPayload = file_get_contents($matches[1]);
            }

            return Process::result(output: 'created');
        },
        '*' => Process::result(),
    ]);

    $this->artisan('dotenv:push', ['environment' => 'production', '--json' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('"backend":"forgejo","secretName":"PRODUCTION_BUILD_ENV"');

    expect($uploadedPayload)
        ->toContain('ALGOLIA_APP_ID=L42693MTAB')
        ->toContain('ALGOLIA_API_KEY=search-only-key')
        ->toContain('ALGOLIA_INDEX_NAME="LaraKube Documentation"');

    Process::assertNotRan(fn ($process) => str_contains($process->command, 'kubectl create secret'));
});

test('dotenv:push on a hybrid Laravel app syncs only VITE_* build vars to CI alongside cluster secrets', function (): void {
    openBaoRegistered();
    savePushTestConfig($this->tempDir);
    writePushEnvFile($this->tempDir, [
        'APP_KEY' => 'base64:abc',
        'DB_PASSWORD' => 'super-secret',
        'VITE_APP_NAME' => 'LaraKube App',
    ]);

    mkdir($this->tempDir.'/.github/workflows', 0755, true);
    file_put_contents($this->tempDir.'/.github/workflows/larakube-deploy-production.yml', "name: deploy\n");

    $ciPayload = null;

    Process::fake([
        'command -v tea' => '/usr/local/bin/tea',
        'git remote get-url origin' => 'git@git.luchtech.dev:luchaveztech/hybrid-app.git',
        '*logins list --output json' => json_encode([
            ['name' => 'git.luchtech.dev', 'url' => 'https://git.luchtech.dev'],
        ]),
        '*actions secrets create*' => function (PendingProcess $process) use (&$ciPayload) {
            preg_match("/^cat '([^']+)'/", $process->command, $matches);
            if (isset($matches[1]) && is_file($matches[1])) {
                $ciPayload = file_get_contents($matches[1]);
            }

            return Process::result(output: 'created');
        },
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: '', exitCode: 1),
        '*create namespace*' => Process::result(output: 'configured'),
        '*create configmap*' => Process::result(output: 'configured'),
        '*create secret generic laravel-secrets*' => Process::result(output: 'configured'),
        '*' => Process::result(),
    ]);

    $this->artisan('dotenv:push', ['environment' => 'production', '--json' => true])
        ->assertExitCode(0);

    expect($ciPayload)
        ->toContain('VITE_APP_NAME="LaraKube App"')
        ->not->toContain('APP_KEY')
        ->not->toContain('DB_PASSWORD');
});

test('dotenv:push auto-detects custom Forgejo domains from tea logins and respects per-env teaLogin alias', function (): void {
    $config = ConfigData::from([
        'name' => 'docs',
        'framework' => AppFramework::DOCUSAURUS->value,
        'environments' => [
            'local' => [],
            'production' => [
                'teaLogin' => 'acme-work',
            ],
        ],
    ]);
    $config->setPath($this->tempDir);
    $config->saveToFile($this->tempDir);

    writePushEnvFile($this->tempDir, [
        'ALGOLIA_APP_ID' => 'L42693MTAB',
    ]);

    Process::fake([
        'git remote get-url origin' => 'ssh://git@code.acme.dev:2222/acme/docs.git',
        'command -v tea' => '/usr/local/bin/tea',
        '*logins list --output json' => json_encode([
            ['name' => 'acme-personal', 'url' => 'https://code.acme.dev', 'default' => true],
            ['name' => 'acme-work', 'url' => 'https://code.acme.dev', 'default' => false],
        ]),
        '*actions secrets create*' => Process::result(output: 'created'),
        '*' => Process::result(),
    ]);

    $this->artisan('dotenv:push', ['environment' => 'production', '--json' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('"backend":"forgejo"');

    Process::assertRan(fn (PendingProcess $process) => str_contains($process->command, 'actions secrets create')
        && str_contains($process->command, "--login 'acme-work'")
        && str_contains($process->command, "--repo 'acme/docs'"));
});

test('dotenv:push creates the environment namespace first, so it works before any deploy', function (): void {
    openBaoRegistered();
    savePushTestConfig($this->tempDir);
    writePushEnvFile($this->tempDir, ['APP_KEY' => 'base64:abc']);

    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: '', exitCode: 1),
        '*' => Process::result(output: 'configured'),
    ]);

    $this->artisan('dotenv:push', ['environment' => 'production'])->assertExitCode(0);

    Process::assertRan(fn ($process) => str_contains($process->command, 'create namespace')
        && str_contains($process->command, '--dry-run=client'));
});

test('dotenv:push sends secrets to OpenBao and every other setting to the app ConfigMap', function (): void {
    openBaoRegistered();
    savePushTestConfig($this->tempDir);
    writePushEnvFile($this->tempDir, ['APP_KEY' => 'base64:abc', 'ZITADEL_BASE_URL' => 'https://sso.example.com', 'APP_URL' => 'https://app.example.com']);

    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*port-forward*' => Process::result(output: ''),
        '*create namespace*' => Process::result(output: 'configured'),
        '*apply -f *' => Process::result(output: 'applied'),
        '*' => Process::result(),
    ]);
    Saloon::fake([
        DynamicRequest::class => MockResponse::make([]),
        DynamicNoBodyRequest::class => openBaoFake([
            '*/v1/secret/metadata/production/push-test*' => ['data' => ['keys' => ['APP_KEY']]],
        ], default: ['data' => ['data' => ['value' => 'x']]]),
    ]);

    $this->artisan('dotenv:push', ['environment' => 'production'])
        ->expectsOutputToContain('Wrote 2 setting(s) to ConfigMap')
        ->assertExitCode(0);

    Saloon::assertSent(fn ($request) => $request instanceof DynamicRequest
        && str_ends_with($request->resolveEndpoint(), '/v1/secret/data/production/push-test/APP_KEY'));
    Saloon::assertNotSent(fn ($request) => $request instanceof DynamicRequest
        && str_contains($request->resolveEndpoint(), 'ZITADEL_BASE_URL'));
    Process::assertRan(fn ($process) => str_contains((string) $process->input, '"kind":"ConfigMap"')
        && str_contains((string) $process->input, '"ZITADEL_BASE_URL":"https:\\/\\/sso.example.com"')
        && str_contains((string) $process->input, '"APP_URL"')
        && ! str_contains((string) $process->input, 'base64:abc'));
});

test('dotenv:push retries a key whose OpenBao write failed once, and names any that still fail', function (): void {
    openBaoRegistered();
    savePushTestConfig($this->tempDir);
    writePushEnvFile($this->tempDir, ['APP_KEY' => 'base64:abc', 'ZITADEL_CLIENT_SECRET' => 'shh']);

    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*port-forward*' => Process::result(output: ''),
        '*create namespace*' => Process::result(output: 'configured'),
        '*apply -f *' => Process::result(output: 'applied'),
        '*' => Process::result(),
    ]);
    $attempts = [];
    Saloon::fake([
        DynamicRequest::class => function ($pending) use (&$attempts) {
            $key = basename($pending->getRequest()->resolveEndpoint());
            $attempts[$key] = ($attempts[$key] ?? 0) + 1;

            // APP_KEY fails once then works; ZITADEL_CLIENT_SECRET always fails.
            return ($key === 'APP_KEY' && $attempts[$key] === 1) || $key === 'ZITADEL_CLIENT_SECRET'
                ? MockResponse::make(['errors' => ['backend unavailable']], 500)
                : MockResponse::make([]);
        },
        DynamicNoBodyRequest::class => MockResponse::make([]),
    ]);

    $this->artisan('dotenv:push', ['environment' => 'production'])
        ->expectsOutputToContain('1 of 2 key(s) failed to write to OpenBao (1 written)')
        ->expectsOutputToContain('ZITADEL_CLIENT_SECRET')
        ->assertExitCode(1);

    expect($attempts)->toBe(['APP_KEY' => 2, 'ZITADEL_CLIENT_SECRET' => 2]);
});

test('dotenv:push moves a setting an earlier push stored in OpenBao out of it, so it cannot override the ConfigMap', function (): void {
    openBaoRegistered();
    savePushTestConfig($this->tempDir);
    writePushEnvFile($this->tempDir, ['APP_KEY' => 'base64:abc', 'APP_LOCALE' => 'en']);

    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*port-forward*' => Process::result(output: ''),
        '*create namespace*' => Process::result(output: 'configured'),
        '*apply -f *' => Process::result(output: 'applied'),
        '*' => Process::result(),
    ]);
    Saloon::fake([
        DynamicRequest::class => MockResponse::make([]),
        DynamicNoBodyRequest::class => openBaoFake([
            '*/v1/secret/metadata/production/push-test*' => ['data' => ['keys' => ['APP_KEY', 'APP_LOCALE']]],
        ], default: ['data' => ['data' => ['value' => 'x']]]),
    ]);

    $this->artisan('dotenv:push', ['environment' => 'production'])
        ->expectsOutputToContain('Moved 1 setting(s)')
        ->assertExitCode(0);

    Saloon::assertSent(fn ($request) => $request instanceof DynamicNoBodyRequest
        && $request->getMethod()->value === 'DELETE'
        && str_ends_with($request->resolveEndpoint(), '/v1/secret/metadata/production/push-test/APP_LOCALE'));
    Saloon::assertNotSent(fn ($request) => $request->getMethod()->value === 'DELETE'
        && str_ends_with($request->resolveEndpoint(), '/APP_KEY'));
});

test('dotenv:push keeps credential files out of the ConfigMap, by name or by what the value holds', function (): void {
    openBaoRegistered();
    savePushTestConfig($this->tempDir);
    writePushEnvFile($this->tempDir, [
        'GOOGLE_PLATFORM_CREDENTIALS' => '{"type":"service_account"}',
        'SIGNER' => '{"type":"service_account","private_key":"x"}',
        'APP_LOCALE' => 'en',
    ]);

    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*port-forward*' => Process::result(output: ''),
        '*create namespace*' => Process::result(output: 'configured'),
        '*apply -f *' => Process::result(output: 'applied'),
        '*' => Process::result(),
    ]);
    Saloon::fake([
        DynamicRequest::class => MockResponse::make([]),
        DynamicNoBodyRequest::class => openBaoFake([
            '*/v1/secret/metadata/production/push-test*' => ['data' => ['keys' => []]],
        ], default: ['data' => ['data' => ['value' => 'x']]]),
    ]);

    $this->artisan('dotenv:push', ['environment' => 'production'])
        ->expectsOutputToContain('Wrote 1 setting(s) to ConfigMap')
        ->assertExitCode(0);

    foreach (['GOOGLE_PLATFORM_CREDENTIALS', 'SIGNER'] as $key) {
        Saloon::assertSent(fn ($request) => $request instanceof DynamicRequest
            && str_ends_with($request->resolveEndpoint(), "/v1/secret/data/production/push-test/{$key}"));
    }
    Process::assertNotRan(fn ($process) => str_contains((string) $process->input, '"kind":"ConfigMap"')
        && (str_contains((string) $process->input, 'GOOGLE_PLATFORM_CREDENTIALS') || str_contains((string) $process->input, 'SIGNER')));
});

test('dotenv:push moves a key marked as setting via envKeys out of OpenBao and into the ConfigMap', function (): void {
    openBaoRegistered();
    savePushTestConfig($this->tempDir);
    $config = ConfigData::loadFromFile($this->tempDir);
    $config->setEnvKeyOverride('STRIPE_KEY', secret: false);
    $config->saveToFile($this->tempDir);

    writePushEnvFile($this->tempDir, [
        'APP_KEY' => 'base64:abc',
        'STRIPE_KEY' => 'pk_live_public_publishable',
    ]);

    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*port-forward*' => Process::result(output: ''),
        '*create namespace*' => Process::result(output: 'configured'),
        '*apply -f *' => Process::result(output: 'applied'),
        '*' => Process::result(),
    ]);
    Saloon::fake([
        DynamicRequest::class => MockResponse::make([]),
        DynamicNoBodyRequest::class => openBaoFake([
            '*/v1/secret/metadata/production/push-test*' => ['data' => ['keys' => ['APP_KEY', 'STRIPE_KEY']]],
        ], default: ['data' => ['data' => ['value' => 'x']]]),
    ]);

    $this->artisan('dotenv:push', ['environment' => 'production'])
        ->expectsOutputToContain('Moved 1 setting(s)')
        ->assertExitCode(0);

    Saloon::assertSent(fn ($request) => $request instanceof DynamicNoBodyRequest
        && $request->getMethod()->value === 'DELETE'
        && str_ends_with($request->resolveEndpoint(), '/v1/secret/metadata/production/push-test/STRIPE_KEY'));
    Saloon::assertNotSent(fn ($request) => $request instanceof DynamicRequest
        && str_ends_with($request->resolveEndpoint(), '/v1/secret/data/production/push-test/STRIPE_KEY'));
    Process::assertRan(fn ($process) => str_contains((string) $process->input, '"kind":"ConfigMap"')
        && str_contains((string) $process->input, '"STRIPE_KEY":"pk_live_public_publishable"'));
});

/** @param  array<string, string>  $annotations */
function pushNextStepDeployment(string $name, array $annotations = [], int $replicas = 1, string $secret = 'laravel-secrets'): array
{
    return [
        'metadata' => ['name' => $name, 'annotations' => $annotations],
        'spec' => ['replicas' => $replicas, 'template' => ['spec' => ['containers' => [
            ['name' => 'php', 'envFrom' => [['secretRef' => ['name' => $secret]]]],
        ]]]],
    ];
}

/**
 * Fakes a cluster without OpenBao. $secrets are the values `laravel-secrets` holds on each read.
 *
 * @param  list<array<string, mixed>>|null  $deployments  null: they can't be listed
 * @param  list<string>  $secrets
 */
function fakePushNextStepCluster(?array $deployments, bool $reloader, array $secrets = ['old', 'new']): void
{
    $reads = Process::sequence();
    foreach ($secrets as $value) {
        $reads->push(Process::result(output: (string) json_encode(['data' => ['APP_KEY' => base64_encode($value)]])));
    }

    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: '', exitCode: 1),
        '*get*secret*laravel-secrets*json*' => $reads,
        '*get*deployments*reloader-reloader*' => Process::result(output: (string) json_encode(['items' => $reloader ? [['status' => ['readyReplicas' => 1]]] : []])),
        '*get*deployments*' => $deployments === null
            ? Process::result(errorOutput: 'forbidden', exitCode: 1)
            : Process::result(output: (string) json_encode(['items' => $deployments])),
        '*' => Process::result(),
    ]);
}

test('dotenv:push says what happens next', function (?array $deployments, bool $reloader, array $secrets, string $action, string $message, ?string $command): void {
    openBaoRegistered();
    savePushTestConfig($this->tempDir);
    writePushEnvFile($this->tempDir, ['APP_KEY' => 'base64:abc']);

    fakePushNextStepCluster($deployments, $reloader, $secrets);
    Artisan::call('dotenv:push', ['environment' => 'production', '--json' => true]);
    $lines = array_values(array_filter(explode("\n", trim(Artisan::output()))));
    $next = json_decode((string) end($lines), true)['next'];

    expect($next['action'])->toBe($action)
        ->and($next['message'])->toContain($message)
        ->and($next['command'])->toBe($command);
})->with(function (): array {
    $auto = ['reloader.stakater.com/auto' => 'true'];

    return [
        'Reloader restarts every app pod' => [[pushNextStepDeployment('web', $auto), pushNextStepDeployment('horizon', $auto)], true, ['old', 'new'], 'wait', 'restarting by itself', null],
        'no Reloader on the cluster' => [[pushNextStepDeployment('web', $auto)], false, ['old', 'new'], 'restart', 'Restart it to use the new ones (web)', 'larakube restart production'],
        'one workload did not opt in' => [[pushNextStepDeployment('web', $auto), pushNextStepDeployment('worker')], true, ['old', 'new'], 'restart', '(worker)', 'larakube restart production'],
        'the values are the same' => [[pushNextStepDeployment('web', $auto)], true, ['same', 'same'], 'none', 'Nothing changed, so the app keeps running', null],
        'same values, no Reloader' => [[pushNextStepDeployment('web', $auto)], false, ['same', 'same'], 'none', "hasn't restarted since your last change", null],
        'not deployed yet' => [[pushNextStepDeployment('postgres', [], 1, 'db')], true, ['old', 'new'], 'deploy', 'once it is deployed', null],
        'paused' => [[pushNextStepDeployment('web', $auto, 0)], true, ['old', 'new'], 'none', 'paused', null],
        'the deployments cannot be listed' => [null, true, ['old', 'new'], 'restart', 'Could not check', 'larakube restart production'],
    ];
});

test('dotenv:push prints the restart command, but not for another --context', function (): void {
    openBaoRegistered();
    savePushTestConfig($this->tempDir);
    writePushEnvFile($this->tempDir, ['APP_KEY' => 'base64:abc']);

    fakePushNextStepCluster([pushNextStepDeployment('web')], false);
    $this->artisan('dotenv:push', ['environment' => 'production'])
        ->expectsOutputToContain('Restart it to use the new ones')
        ->expectsOutputToContain('larakube restart production')
        ->assertExitCode(0);

    fakePushNextStepCluster([pushNextStepDeployment('web')], false);
    $this->artisan('dotenv:push', ['environment' => 'production', '--context' => 'other'])
        ->doesntExpectOutputToContain('larakube restart production')
        ->assertExitCode(0);
});

test('dotenv:push --json reports a push of settings alone to OpenBao clusters', function (): void {
    openBaoRegistered();
    savePushTestConfig($this->tempDir);
    writePushEnvFile($this->tempDir, ['APP_NAME' => 'Shop']);

    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*' => Process::result(),
    ]);
    Saloon::fake([
        DynamicRequest::class => MockResponse::make([]),
        DynamicNoBodyRequest::class => openBaoFake([], default: ['data' => ['keys' => []]]),
    ]);

    Artisan::call('dotenv:push', ['environment' => 'production', '--json' => true]);
    $lines = array_values(array_filter(explode("\n", trim(Artisan::output()))));
    $result = json_decode((string) end($lines), true);

    expect($result['success'])->toBeTrue()
        ->and($result['backend'])->toBe('configmap')
        ->and($result['keys'])->toBe(['APP_NAME'])
        ->and($result['next']['action'])->toBe('restart');
});

test('every app Deployment template restarts by itself when its settings change', function (): void {
    $apps = ['base', 'statamic', 'horizon', 'queues', 'reverb', 'ssr', 'server', 'springboot', 'axum', 'dotnet', 'fastapi', 'adonisjs', 'nextjs', 'gin', 'django'];

    $unmarked = [];
    foreach ($apps as $app) {
        $templates = glob(resource_path("views/k8s/{$app}/*deployment.blade.php")) ?: [];
        expect($templates)->not->toBeEmpty();

        foreach ($templates as $template) {
            if (! str_contains((string) file_get_contents($template), 'reloader.stakater.com/auto: "true"')) {
                $unmarked[] = "{$app}/".basename($template);
            }
        }
    }

    expect($unmarked)->toBeEmpty();
});
