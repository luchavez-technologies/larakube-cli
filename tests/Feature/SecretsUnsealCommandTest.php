<?php

use Illuminate\Support\Facades\Process;
use LuchTech\OpenBao\Http\Requests\Raw\RawBodyRequest;
use LuchTech\OpenBao\Http\Requests\Raw\RawRequest;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

afterEach(function (): void {
    MockClient::destroyGlobal();
});

test('secrets:unseal is registered', function (): void {
    openBaoRegistered();
    $this->artisan('list --no-interaction')
        ->assertExitCode(0)
        ->expectsOutputToContain('secrets:unseal');
});

test('secrets:unseal fails when OpenBao is not deployed', function (): void {
    openBaoRegistered();
    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: '', exitCode: 1),
    ]);

    $this->artisan('secrets:unseal local')
        ->assertExitCode(1)
        ->expectsOutputToContain('not deployed');
});

test('secrets:unseal fails when OpenBao was never initialized', function (): void {
    openBaoRegistered();
    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => base64_encode('s.test-token'),
        '*port-forward*' => Process::result(output: ''),
        '*' => Process::result(output: ''),
    ]);

    Saloon::fake([RawRequest::class => MockResponse::make(['initialized' => false])]);

    $this->artisan('secrets:unseal local')
        ->assertExitCode(1)
        ->expectsOutputToContain('never been initialized');
});

test('secrets:unseal unseals a sealed OpenBao', function (): void {
    openBaoRegistered();
    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => base64_encode('s.test-token'),
        '*port-forward*' => Process::result(output: ''),
        '*' => Process::result(output: ''),
    ]);

    Saloon::fake([
        RawBodyRequest::class => MockResponse::make(['sealed' => false]),
        RawRequest::class => openBaoFake([
            '*seal-status' => ['sealed' => true],
        ], default: ['initialized' => true]),
    ]);

    $this->artisan('secrets:unseal local')
        ->assertExitCode(0)
        ->expectsOutputToContain('is unsealed');
});

test('secrets:unseal is a no-op when already unsealed', function (): void {
    openBaoRegistered();
    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => base64_encode('s.test-token'),
        '*port-forward*' => Process::result(output: ''),
        '*' => Process::result(output: ''),
    ]);

    Saloon::fake([
        RawRequest::class => openBaoFake([
            '*seal-status' => ['sealed' => false],
        ], default: ['initialized' => true]),
    ]);

    $this->artisan('secrets:unseal local')->assertExitCode(0);

    Saloon::assertNotSent(fn ($request) => str_contains($request->resolveEndpoint(), '/sys/unseal'));
});
