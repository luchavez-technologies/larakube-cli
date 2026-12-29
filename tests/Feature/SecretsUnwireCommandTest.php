<?php

use App\Traits\InteractsWithToolRegistry;
use Illuminate\Support\Facades\Process;
use Saloon\Http\Faking\MockClient;

pest()->use(InteractsWithToolRegistry::class);

afterEach(function (): void {
    MockClient::destroyGlobal();
});

test('secrets:unwire errors when OpenBao is not deployed', function (): void {
    openBaoRegistered();
    Process::fake([
        '*get secret openbao-secrets-secrets-example-com*' => Process::result(output: '', exitCode: 1),
    ]);

    $this->artisan('secrets:unwire local --tool=zitadel --force')
        ->assertExitCode(1)
        ->expectsOutputToContain('OpenBao is not deployed on this cluster');
});
