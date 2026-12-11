<?php

use App\Support\Templates\TrustedKeys;

function templatesKeysCommandWithBuild(bool $stable, callable $callback): void
{
    TrustedKeys::resolveRunningInPharUsing(static fn (): bool => true);
    TrustedKeys::resolveStableReleaseUsing(static fn (): bool => $stable);

    try {
        $callback();
    } finally {
        TrustedKeys::resolveRunningInPharUsing(null);
        TrustedKeys::resolveStableReleaseUsing(null);
    }
}

test('templates:keys lists the production keys on a stable build, never a staging key', function (): void {
    templatesKeysCommandWithBuild(true, function (): void {
        $this->artisan('templates:keys')
            ->expectsOutput('production-2026-12-11')
            ->doesntExpectOutput('staging-2026-12-11')
            ->assertExitCode(0);
    });
});

test('templates:keys --json lists production and staging keys on a canary build', function (): void {
    templatesKeysCommandWithBuild(false, function (): void {
        expect(Artisan::call('templates:keys', ['--json' => true]))->toBe(0);
        $keys = json_decode(Artisan::output(), true)['keys'] ?? [];

        expect($keys)->toContain('production-2026-12-11')->toContain('staging-2026-12-11');
    });
});
