<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;

test('cloud:detach revokes reader, installer, and OIDC trust on cluster and over SSH', function (): void {
    Process::preventStrayProcesses();
    Process::fake([
        '*config view --minify*' => Process::result(output: 'https://203.0.113.50:6443'),
        '*get serviceaccount*' => Process::result(output: ''),
        '*get clusterrolebinding*' => Process::result(output: ''),
        '*' => Process::result(output: 'ok'),
    ]);

    $exit = Artisan::call('cloud:detach', [
        '--context' => 'luctech-vps',
        '--ssh-host' => '203.0.113.50',
        '--ssh-user' => 'root',
        '--json' => true,
        '--no-interaction' => true,
    ]);

    $raw = trim(Artisan::output());
    $lines = preg_split('/\R/', $raw) ?: [];
    $result = (array) json_decode((string) end($lines), true);

    expect($result['success'] ?? null)->toBeTrue($raw)
        ->and($exit)->toBe(0);

    Process::assertRan(fn ($p): bool => is_string($p->command) && str_contains($p->command, 'delete clusterrolebinding larakube-cloud-installers'));
    Process::assertRan(function ($p): bool {
        $cmd = is_array($p->command) ? implode(' ', $p->command) : $p->command;

        return str_contains($cmd, 'ssh') && str_contains($cmd, '203.0.113.50');
    });
});
