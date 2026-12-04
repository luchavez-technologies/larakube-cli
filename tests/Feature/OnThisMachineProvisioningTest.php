<?php

use App\Facades\State;
use App\Traits\InteractsWithRemoteSsh;
use App\Traits\InteractsWithServerHardening;
use App\Traits\ProvisionsK3sNode;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use LaravelZero\Framework\Commands\Command;

function localProvisioner(): object
{
    return new class extends Command
    {
        use InteractsWithRemoteSsh, InteractsWithServerHardening, ProvisionsK3sNode;

        protected $signature = 'test:local-provisioner';

        public function __construct()
        {
            parent::__construct();
            $this->onThisMachine = true;
        }

        public function remote(string $script): bool
        {
            return $this->runRemoteCommand('root', '203.0.113.9', 22, '', $script);
        }

        public function sshOk(): bool
        {
            return $this->testSsh('root', '203.0.113.9', 22, '');
        }

        public function hardeningScript(): string
        {
            return $this->hardenServerScript(22, disablePasswordAuth: ! $this->onThisMachine);
        }
    };
}

test('on this machine, setup commands run locally and never over SSH', function (): void {
    Process::fake();

    $provisioner = localProvisioner();

    expect($provisioner->sshOk())->toBeTrue()
        ->and($provisioner->remote('echo hi'))->toBeTrue();

    Process::assertRan(fn ($process): bool => str_starts_with((string) $process->command, 'bash -c') && str_contains((string) $process->command, 'echo hi'));
    Process::assertDidntRun(fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : (string) $process->command, 'ssh '));
});

test('on this machine, hardening keeps password sign-in so the person running it is not locked out', function (): void {
    expect(localProvisioner()->hardeningScript())->not->toContain('PasswordAuthentication no');
});

test('cloud:init --on-this-machine refuses to run without root', function (): void {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $this->markTestSkipped('Running as root.');
    }

    $exit = Artisan::call('cloud:init', ['--on-this-machine' => true, '--ip' => '203.0.113.9', '--no-interaction' => true]);

    expect($exit)->toBe(1)->and(State::lastError())->toContain('Run this as root');
});
