<?php

use App\Commands\Sso\SsoPasswordCommand;
use App\Http\Integrations\Zitadel\Requests\SearchUsersRequest;
use App\Http\Integrations\Zitadel\Requests\SetUserPasswordRequest;
use Illuminate\Support\Facades\Process;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

afterEach(function (): void {
    MockClient::destroyGlobal();
});

function ssoPasswordCluster(): void
{
    ssoRegistered();
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: base64_encode('zitadel-pat')),
        '*get ingress zitadel-sso-example-com*' => Process::result(output: 'sso.example.com'),
    ]);
}

test('sso:password sets a new password for an existing user', function (): void {
    ssoPasswordCluster();
    Saloon::fake([
        SearchUsersRequest::class => MockResponse::make(['result' => [['userId' => 'uid-1']]]),
        SetUserPasswordRequest::class => MockResponse::make([]),
    ]);

    $this->artisan(SsoPasswordCommand::class, ['environment' => 'local', '--email' => 'client@example.com', '--password' => 'NewSecret-123!'])
        ->assertExitCode(0)
        ->expectsOutputToContain('SSO password changed');

    Saloon::assertSent(fn ($request) => $request instanceof SetUserPasswordRequest
        && $request->resolveEndpoint() === 'v2/users/uid-1/password'
        && $request->body()->get('newPassword')['password'] === 'NewSecret-123!');
});

test('sso:password refuses an unknown email without creating anyone', function (): void {
    ssoPasswordCluster();
    Saloon::fake([SearchUsersRequest::class => MockResponse::make(['result' => []])]);

    $this->artisan(SsoPasswordCommand::class, ['environment' => 'local', '--email' => 'nobody@example.com'])
        ->assertExitCode(1)
        ->expectsOutputToContain('No Zitadel SSO user');

    Saloon::assertNotSent(SetUserPasswordRequest::class);
});

test('sso:password reports a password Zitadel rejects', function (): void {
    ssoPasswordCluster();
    Saloon::fake([
        SearchUsersRequest::class => MockResponse::make(['result' => [['userId' => 'uid-1']]]),
        SetUserPasswordRequest::class => MockResponse::make(['message' => 'too weak'], 400),
    ]);

    $this->artisan(SsoPasswordCommand::class, ['environment' => 'local', '--email' => 'client@example.com', '--password' => 'short'])
        ->assertExitCode(1)
        ->expectsOutputToContain('did not accept');
});
