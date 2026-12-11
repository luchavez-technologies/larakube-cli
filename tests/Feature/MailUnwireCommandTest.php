<?php

use Illuminate\Support\Facades\Process;

test('mail:unwire is registered', function (): void {
    $this->artisan('list')
        ->assertExitCode(0)
        ->expectsOutputToContain('mail:unwire');
});

test('mail:unwire unsets tool mail environment variables', function (): void {
    Process::fake([
        '*get deployment*outline*' => Process::result(output: 'outline-notes-example-com   1/1   1   1   10d'),
        '*set env deployment/*outline*' => Process::result(output: 'env updated'),
        '*rollout restart*' => Process::result(output: 'restarted'),
    ]);

    $this->artisan('mail:unwire', ['--tool' => 'outline'])
        ->assertExitCode(0)
        ->expectsOutputToContain('no longer routes mail through Stalwart');
});
