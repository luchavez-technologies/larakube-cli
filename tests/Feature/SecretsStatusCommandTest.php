<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;
use Tests\Support\FakeToolRegistry;

afterEach(function (): void {
    MockClient::destroyGlobal();
});

test('secrets:status --json reports not installed when OpenBao has no Deployment', function (): void {
    FakeToolRegistry::install([]);
    Process::fake([
        '*get deployment*' => Process::result(output: '', exitCode: 1),
        '*' => Process::result(),
    ]);

    Artisan::call('secrets:status', ['--json' => true]);
    $output = json_decode(Artisan::output(), true);

    expect($output['success'])->toBeTrue()
        ->and($output['installed'])->toBeFalse()
        ->and($output['bootstrapped'])->toBeFalse()
        ->and($output['sealed'])->toBeNull()
        ->and($output['staticRoles'])->toBe([])
        ->and($output['customEnv'])->toBe([]);
});

test('secrets:status --json reports bootstrapped but sealed, skipping live reads that need a port-forward', function (): void {
    FakeToolRegistry::install([
        ['tool' => 'openbao', 'instance' => 'secrets-example-com', 'host' => 'secrets.example.com'],
    ]);

    Process::fake([
        '*get deployment openbao*' => Process::result(output: 'openbao'),
        '*get deployment*' => Process::result(output: '', exitCode: 1),
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: base64_encode('hvs.token')),
        '*port-forward*' => Process::result(output: ''),
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode(json_encode([
            ['tool' => 'openbao', 'instance' => 'secrets-example-com', 'host' => 'secrets.example.com'],
        ]))),
        '*' => Process::result(),
    ]);

    Saloon::fake([
        // GET /v1/sys/seal-status
        MockResponse::make(['sealed' => true]),
    ]);

    Artisan::call('secrets:status', ['--json' => true]);
    $output = json_decode(Artisan::output(), true);

    expect($output['installed'])->toBeTrue()
        ->and($output['bootstrapped'])->toBeTrue()
        ->and($output['sealed'])->toBeTrue()
        ->and($output['staticRoles'])->toBe([])
        ->and($output['customEnv'])->toBe([]);
});
