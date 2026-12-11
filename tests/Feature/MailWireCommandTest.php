<?php

use App\Http\Integrations\Zitadel\Requests\ActivateEmailProviderRequest;
use App\Http\Integrations\Zitadel\Requests\CreateSmtpProviderRequest;
use App\Http\Integrations\Zitadel\Requests\SearchEmailProvidersRequest;
use Illuminate\Support\Facades\Process;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

afterEach(function (): void {
    MockClient::destroyGlobal();
});

test('mail:wire --forget clears the cached sender and exits (no Stalwart needed)', function (): void {
    Process::fake([
        '*delete secret stalwart-sender*' => Process::result(output: 'secret "stalwart-sender" deleted'),
    ]);

    $this->artisan('mail:wire --forget')
        ->assertExitCode(0)
        ->expectsOutputToContain('Cleared cached sender credentials');

    Process::assertRan(fn ($process) => str_contains($process->command, 'delete secret stalwart-sender'));
});

test('mail:wire --tool=zitadel configures Zitadel SMTP via API', function (): void {
    ssoRegistered();
    Saloon::fake([
        SearchEmailProvidersRequest::class => MockResponse::make(['result' => []]),
        CreateSmtpProviderRequest::class => MockResponse::make(['id' => 'smtp-123']),
        ActivateEmailProviderRequest::class => MockResponse::make([], 200),
    ]);

    Process::fake([
        '*get secret stalwart-sender*' => Process::result(output: base64_encode('noreply@luchtech.dev')),
        '*get secret zitadel-secrets-sso-example-com*' => Process::result(output: base64_encode('pat-token')),
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*luchtech.dev/tool=stalwart*' => Process::result(output: 'stalwart   1/1   1   1   10d'),
        '*exec deploy/stalwart*' => Process::result(output: "235 2.7.0 Authentication succeeded.\n"),
    ]);

    $this->artisan('mail:wire local --tool=zitadel')
        ->expectsOutputToContain('Wired to Stalwart: Zitadel (Identity Provider & SSO)');
});

test('mail:wire local --tool=penpot configures Penpot SMTP via deployment secret', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode(json_encode([
            ['tool' => 'penpot', 'instance' => 'design-example-com', 'host' => 'design.example.com'],
        ]))),
        '*get secret stalwart-sender*' => Process::result(output: base64_encode('noreply@luchtech.dev')),
        '*get deployment penpot-backend-design-example-com*' => Process::result(output: 'penpot-backend-design-example-com   1/1   1   1   10d'),
        '*luchtech.dev/tool=stalwart*' => Process::result(output: 'stalwart   1/1   1   1   10d'),
        '*exec deploy/stalwart*' => Process::result(output: "235 2.7.0 Authentication succeeded.\n"),
        '*apply -f -*' => Process::result(output: 'applied'),
        '*set env deployment/penpot-backend-design-example-com*' => Process::result(output: 'updated'),
        '*set env deployment/penpot-frontend-design-example-com*' => Process::result(output: 'updated'),
        '*rollout restart deployment/penpot-backend-design-example-com*' => Process::result(output: 'restarted'),
        '*rollout restart deployment/penpot-frontend-design-example-com*' => Process::result(output: 'restarted'),
    ]);

    $this->artisan('mail:wire local --tool=penpot')
        ->expectsOutputToContain('Wired to Stalwart: Penpot (Design & Prototyping)');

    Process::assertRan(fn ($process) => isset(appliedSecret($process)['data']['PENPOT_SMTP_HOST']));
});

test('mail:wire --domain targets that host\'s instance, even pasted as a URL', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode(json_encode([
            ssoRegistryRow(),
            ['tool' => 'outline', 'instance' => 'notes-example-com', 'host' => 'notes.example.com'],
        ]))),
        '*get secret stalwart-sender*' => Process::result(output: base64_encode('noreply@example.com')),
        '*get deployment outline-notes-example-com*' => Process::result(output: 'outline-notes-example-com   1/1   1   1   1d'),
        '*luchtech.dev/tool=stalwart*' => Process::result(output: 'stalwart   1/1   1   1   10d'),
        '*exec deploy/stalwart*' => Process::result(output: "235 2.7.0 Authentication succeeded.\n"),
        '*' => Process::result(output: ''),
    ]);

    $this->artisan('mail:wire local --tool=outline --domain=https://Notes.Example.com/')
        ->expectsOutputToContain('Wired to Stalwart');

    Process::assertRan(fn ($process) => str_contains($process->command, 'set env deployment/outline-notes-example-com')
        && str_contains($process->command, 'secret/outline-smtp-notes-example-com'));
});

function mailWireRegistryFakes(array $rows): array
{
    return [
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode(json_encode($rows))),
        '*get secret stalwart-sender*' => Process::result(output: base64_encode('noreply@example.com')),
        '*luchtech.dev/tool=stalwart*' => Process::result(output: 'stalwart   1/1   1   1   10d'),
        '*exec deploy/stalwart*' => Process::result(output: "235 2.7.0 Authentication succeeded.\n"),
        '*get deployment notes-*' => Process::result(output: '', exitCode: 1),
        '*' => Process::result(output: ''),
    ];
}

test('mail:wire --domain for a host with no instance names the hosts that have one', function (): void {
    Process::fake(mailWireRegistryFakes([
        ['tool' => 'outline', 'instance' => 'notes-example-com', 'host' => 'notes.example.com'],
    ]));

    $this->artisan('mail:wire production --tool=outline --domain=typo.example.com')
        ->expectsOutputToContain('has no instance at typo.example.com')
        ->expectsOutputToContain('notes.example.com');
});

test('mail:wire for a tool with no instance at all says how to install it', function (): void {
    Process::fake(mailWireRegistryFakes([]));

    $this->artisan('mail:wire production --tool=outline --domain=notes.example.com')
        ->expectsOutputToContain('is not installed. Run `larakube tool:init production --tool=outline` first.');
});
