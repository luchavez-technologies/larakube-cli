<?php

use App\Http\Integrations\Zitadel\Requests\SearchEmailProvidersRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;
use Tests\Support\FakeToolRegistry;

// Zitadel is an installed sign-on app: its spec ConfigMap answers before any other fake.
beforeEach(function (): void {
    fakeSsoSpec();
});

afterEach(function (): void {
    MockClient::destroyGlobal();
});

test('mail:status --json reports not installed when Stalwart has no Deployment', function (): void {
    FakeToolRegistry::install([]);
    Process::fake([
        '*get deployment*' => Process::result(output: '', exitCode: 1),
        '*' => Process::result(),
    ]);

    Artisan::call('mail:status', ['--json' => true]);
    $output = json_decode(Artisan::output(), true);

    expect($output)->toBe([
        'success' => true,
        'installed' => false,
    ]);
});

test('mail:status reports not installed in human readable mode', function (): void {
    FakeToolRegistry::install([]);
    Process::fake([
        '*get deployment*' => Process::result(output: '', exitCode: 1),
        '*' => Process::result(),
    ]);

    $this->artisan('mail:status')
        ->assertExitCode(0)
        ->expectsOutputToContain('Stalwart is not deployed');
});

test('mail:status --json reports zero tools wired when Stalwart is installed but no tools are wired', function (): void {
    FakeToolRegistry::install([
        ['tool' => 'stalwart', 'instance' => '', 'host' => 'mail.example.com'],
    ]);

    Process::fake([
        '*luchtech.dev/tool=stalwart*' => Process::result(output: 'stalwart   1/1   1   1   10d'),
        '*get deployment*' => Process::result(output: '', exitCode: 1),
        '*get secret*' => Process::result(output: '', exitCode: 1),
        '*' => Process::result(),
    ]);

    Artisan::call('mail:status', ['--json' => true]);
    $output = json_decode(Artisan::output(), true);

    expect($output)->toBe([
        'success' => true,
        'installed' => true,
        'wiredTools' => [],
    ]);
});

test('mail:status --json correctly reports one tool wired with exact row attributes', function (): void {
    FakeToolRegistry::install([
        ['tool' => 'stalwart', 'instance' => '', 'host' => 'mail.example.com'],
        ssoRegistryRow(),
    ]);

    Process::fake([
        '*luchtech.dev/tool=stalwart*' => Process::result(output: 'stalwart   1/1   1   1   10d'),
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*get deployment*' => Process::result(output: '', exitCode: 1),
        '*get secret*' => Process::result(output: '', exitCode: 1),
        '*' => Process::result(),
    ]);

    Saloon::fake([
        SearchEmailProvidersRequest::class => MockResponse::make([
            'result' => [
                ['id' => 'provider-123'],
            ],
        ]),
    ]);

    Artisan::call('mail:status', ['--json' => true]);
    $output = json_decode(Artisan::output(), true);

    expect($output['success'])->toBeTrue()
        ->and($output['installed'])->toBeTrue()
        ->and($output['wiredTools'])->toHaveCount(1)
        ->and($output['wiredTools'][0])->toBe([
            'tool' => 'Zitadel',
            'slug' => 'zitadel',
            'instance' => 'sso-example-com',
            'host' => 'sso.example.com',
            'wired' => true,
        ]);
});

test('mail:status renders table in non-json mode when tools are wired', function (): void {
    FakeToolRegistry::install([
        ['tool' => 'stalwart', 'instance' => '', 'host' => 'mail.example.com'],
        ssoRegistryRow(),
    ]);

    Process::fake([
        '*luchtech.dev/tool=stalwart*' => Process::result(output: 'stalwart   1/1   1   1   10d'),
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*get deployment*' => Process::result(output: '', exitCode: 1),
        '*get secret*' => Process::result(output: '', exitCode: 1),
        '*' => Process::result(),
    ]);

    Saloon::fake([
        SearchEmailProvidersRequest::class => MockResponse::make([
            'result' => [
                ['id' => 'provider-123'],
            ],
        ]),
    ]);

    $this->artisan('mail:status')
        ->assertExitCode(0)
        ->expectsOutputToContain('Stalwart mail is deployed.');
});

test('mail:status lists the installed sign-on app when its own API has an SMTP provider set', function (): void {
    FakeToolRegistry::install([
        ['tool' => 'stalwart', 'instance' => '', 'host' => 'mail.example.com'],
        ssoRegistryRow(),
    ]);

    Process::fake([
        '*luchtech.dev/tool=stalwart*' => Process::result(output: 'stalwart   1/1   1   1   10d'),
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*get deployment*' => Process::result(output: '', exitCode: 1),
        '*get secret*' => Process::result(output: '', exitCode: 1),
        '*' => Process::result(),
    ]);

    Saloon::fake([
        SearchEmailProvidersRequest::class => MockResponse::make([
            'result' => [
                ['id' => 'provider-123'],
            ],
        ]),
    ]);

    Artisan::call('mail:status', ['--json' => true]);
    $output = json_decode(Artisan::output(), true);

    expect($output['success'])->toBeTrue()
        ->and($output['installed'])->toBeTrue()
        ->and($output['wiredTools'])->toHaveCount(1)
        ->and($output['wiredTools'][0])->toBe([
            'tool' => 'Zitadel',
            'slug' => 'zitadel',
            'instance' => 'sso-example-com',
            'host' => 'sso.example.com',
            'wired' => true,
        ]);
});

test('mail:status leaves the installed sign-on app out when its own API has no SMTP provider', function (): void {
    FakeToolRegistry::install([
        ['tool' => 'stalwart', 'instance' => '', 'host' => 'mail.example.com'],
        ssoRegistryRow(),
    ]);

    Process::fake([
        '*luchtech.dev/tool=stalwart*' => Process::result(output: 'stalwart   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*get deployment*' => Process::result(output: '', exitCode: 1),
        '*get secret*' => Process::result(output: '', exitCode: 1),
        '*' => Process::result(),
    ]);

    Saloon::fake([
        SearchEmailProvidersRequest::class => MockResponse::make(['result' => []]),
    ]);

    Artisan::call('mail:status', ['--json' => true]);

    expect(json_decode(Artisan::output(), true)['wiredTools'])->toBe([]);
    Saloon::assertSent(SearchEmailProvidersRequest::class);
});

test('mail:status omits capable-and-installed tool when its wiring secret is absent', function (): void {
    FakeToolRegistry::install([
        ['tool' => 'stalwart', 'instance' => '', 'host' => 'mail.example.com'],
        ssoRegistryRow(),
    ]);

    Process::fake([
        '*luchtech.dev/tool=stalwart*' => Process::result(output: 'stalwart   1/1   1   1   10d'),
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*get deployment*' => Process::result(output: '', exitCode: 1),
        '*get secret*' => Process::result(output: '', exitCode: 1),
        '*' => Process::result(),
    ]);

    // Zitadel has NO email provider configured
    Saloon::fake([
        SearchEmailProvidersRequest::class => MockResponse::make([
            'result' => [],
        ]),
    ]);

    Artisan::call('mail:status', ['--json' => true]);
    $output = json_decode(Artisan::output(), true);

    expect($output['success'])->toBeTrue()
        ->and($output['installed'])->toBeTrue()
        ->and($output['wiredTools'])->toBeEmpty();
});
