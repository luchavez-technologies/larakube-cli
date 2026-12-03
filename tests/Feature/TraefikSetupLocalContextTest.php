<?php

use Illuminate\Support\Facades\Process;

/** Local Traefik lands on the current kube-context, so a different --context must stop, not install elsewhere. */
test('local traefik:setup refuses a --context that is not the current kube-context', function (): void {
    Process::fake([
        '*config current-context*' => Process::result(output: "orbstack\n"),
        '*' => Process::result(output: ''),
    ]);

    $this->artisan('traefik:setup local --context=kiri')->assertExitCode(1);

    Process::assertDidntRun(fn ($process): bool => str_contains((string) $process->command, 'apply'));
});
