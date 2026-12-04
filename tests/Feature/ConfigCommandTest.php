<?php

use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;

test('config --email saves the admin email and exits cleanly, as the LaraKube Cloud runner needs', function (): void {
    $home = TemporaryDirectory::make()->deleteWhenDestroyed();
    $previous = $_SERVER['HOME'] ?? null;
    $_SERVER['HOME'] = $home->path();
    Process::fake(['*' => Process::result()]);

    try {
        $this->artisan('config', ['--email' => 'ops@example.com'])
            ->expectsOutputToContain('Global email updated to: ops@example.com')
            ->expectsOutputToContain('Default Provider:')
            ->assertExitCode(0);
    } finally {
        $_SERVER['HOME'] = $previous;
    }
});
