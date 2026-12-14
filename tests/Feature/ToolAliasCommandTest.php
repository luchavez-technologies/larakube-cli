<?php

use App\Traits\InteractsWithToolRegistry;
use Illuminate\Support\Facades\Process;

pest()->use(InteractsWithToolRegistry::class);

test('tool:alias adds an alias domain to a registered tool and re-applies ingress', function (): void {
    $initialJson = json_encode([
        ['tool' => 'openbao', 'instance' => 'main', 'host' => 'secrets.luchtech.dev', 'installedAt' => '2026-08-01T00:00:00+00:00'],
    ]);

    $updatedJson = json_encode([
        ['tool' => 'openbao', 'instance' => 'main', 'host' => 'secrets.luchtech.dev', 'aliases' => ['secrets.next.site'], 'installedAt' => '2026-08-01T00:00:00+00:00'],
    ]);

    $callCount = 0;
    Process::fake([
        '*get secret larakube-tools-registry*' => function () use (&$callCount, $initialJson, $updatedJson) {
            $callCount++;
            $json = $callCount > 1 ? $updatedJson : $initialJson;

            return Process::result(output: base64_encode($json));
        },
        '*create secret generic larakube-tools-registry*' => Process::result(output: 'registry updated'),
        '*create namespace*' => Process::result(output: 'namespace created'),
        '*apply -f *' => Process::result(output: 'applied'),
    ]);

    $this->artisan('tool:alias', ['tool' => 'openbao', '--alias' => 'secrets.next.site'])
        ->assertExitCode(0)
        ->expectsOutputToContain('Registered alias domain \'secrets.next.site\' for OpenBao (Secrets & Encryption)')
        ->expectsOutputToContain('https://secrets.next.site');
});

test('tool:alias --domain= targets the registered instance serving that host, not a derived slug', function (): void {
    $registryJson = json_encode([
        ['tool' => 'openbao', 'instance' => 'main', 'host' => 'secrets.luchtech.dev', 'installedAt' => '2026-08-01T00:00:00+00:00'],
    ]);

    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode($registryJson)),
        '*create secret generic larakube-tools-registry*' => Process::result(output: 'registry updated'),
        '*create namespace*' => Process::result(output: 'namespace created'),
        '*apply -f *' => Process::result(output: 'applied'),
    ]);

    $this->artisan('tool:alias', ['tool' => 'openbao', '--alias' => 'secrets.next.site', '--domain' => 'secrets.luchtech.dev'])
        ->assertExitCode(0)
        ->expectsOutputToContain('Registered alias domain \'secrets.next.site\' for OpenBao (Secrets & Encryption)');
});

test('tool:alias --remove removes an alias domain from a registered tool', function (): void {
    $registryJson = json_encode([
        ['tool' => 'openbao', 'instance' => 'main', 'host' => 'secrets.luchtech.dev', 'aliases' => ['secrets.next.site'], 'installedAt' => '2026-08-01T00:00:00+00:00'],
    ]);

    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode($registryJson)),
        '*create secret generic larakube-tools-registry*' => Process::result(output: 'registry updated'),
        '*create namespace*' => Process::result(output: 'namespace created'),
        '*apply -f *' => Process::result(output: 'applied'),
    ]);

    $this->artisan('tool:alias', ['tool' => 'openbao', '--alias' => 'secrets.next.site', '--remove' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('Removed alias domain \'secrets.next.site\' from OpenBao (Secrets & Encryption)');
});
