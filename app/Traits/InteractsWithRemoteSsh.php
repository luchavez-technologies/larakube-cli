<?php

namespace App\Traits;

use App\Facades\State;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

/**
 * Shared SSH primitives for the cloud:* commands that drive a remote host
 * (provision, harden). Kept in one place so connection + remote-exec behaviour
 * stays identical across them.
 */
trait InteractsWithRemoteSsh
{
    /**
     * Set up the machine this runs on instead of one reached over SSH (`cloud:init --on-this-machine`,
     * run as root on the server). Every "remote" command then runs locally; nothing reboots the
     * machine or closes root sign-in, since that would cut off the session running the setup.
     */
    protected bool $onThisMachine = false;

    /**
     * Drop any remembered host key for an address. Clouds hand a freed public
     * IP to the next VM, which has a new host key; ssh then refuses it as a
     * possible man-in-the-middle and every later step fails. Only called for an
     * address LaraKube just created, or one it just destroyed.
     */
    protected function forgetHostKey(?string $ip): void
    {
        if ($ip === null || $ip === '' || $this->onThisMachine) {
            return;
        }

        Process::run(['ssh-keygen', '-R', $ip]);
    }

    /** Probe the SSH connection with a key, non-interactively. */
    protected function testSsh($user, $ip, $port, $keyPath): bool
    {
        if ($this->onThisMachine) {
            return true;
        }

        $command = "ssh -o ConnectTimeout=5 -o BatchMode=yes -o StrictHostKeyChecking=no -i {$keyPath} -p {$port} {$user}@{$ip} 'echo success'";

        return trim(Process::run($command)->output()) === 'success';
    }

    /**
     * Poll the SSH endpoint until it answers (or we give up). A freshly created
     * droplet needs ~30–60s before sshd accepts connections, so the OpenTofu
     * flow calls this between `tofu apply` and the provisioning steps; a
     * post-reboot hardening run (rebootIfRequired()) uses it too, to know when
     * the box is back.
     *
     * @param  int  $maxAttempts  attempts at $delay-second intervals (default ~2.5min)
     */
    protected function waitForSsh($user, $ip, $port, $keyPath, int $maxAttempts = 30, int $delay = 5): bool
    {
        $this->laraKubeInfo("Waiting for SSH on {$user}@{$ip}:{$port}...");

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            if ($this->testSsh($user, $ip, $port, $keyPath)) {
                $this->laraKubeInfo('SSH is up.');

                return true;
            }

            if ($attempt % 3 === 0) {
                $this->line('  ⏳ Still waiting for sshd... ('.($attempt * $delay).'s)');
            }
            Sleep::sleep($delay);
        }

        return false;
    }

    /**
     * Poll an already-synced kube-context's API server until it answers (or
     * we give up). Used after anything that might have interrupted k3s
     * without reprovisioning it — a reboot (cloud:restart) or a live VPS
     * resize (cloud:scale) — never during first-time provisioning, which has
     * no local context to poll yet (see ProvisionsK3sNode::waitForK3sReady(),
     * its SSH-based equivalent for that earlier stage).
     */
    protected function waitForKubernetes(string $context, int $attempts = 36, int $delay = 5): bool
    {
        $this->laraKubeInfo('Waiting for Kubernetes...');

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            if (Process::timeout(15)->run(['kubectl', "--context={$context}", 'get', '--raw=/readyz', '--request-timeout=5s'])->successful()) {
                return true;
            }

            Sleep::sleep($delay);
        }

        return false;
    }

    /**
     * If a system upgrade pulled in a kernel/library update that needs a
     * reboot to fully take effect (Ubuntu/Debian flag this via the presence
     * of /var/run/reboot-required), reboot now and wait for the box to come
     * back — instead of leaving a patched-on-disk-but-not-running kernel in
     * place until unattended-upgrades' own scheduled reboot (hours/days later)
     * or a human happens to notice. Shared by the initial provisioning
     * pipeline (ProvisionsK3sNode::hardenServer(), where it also means k3s
     * installs onto the kernel it'll actually keep running on) and a later
     * standalone `cloud:harden` re-run, which does its own system upgrade too.
     */
    protected function rebootIfRequired($user, $ip, $port, $keyPath): void
    {
        if ($this->onThisMachine) {
            if (file_exists('/var/run/reboot-required')) {
                $this->laraKubeWarn('System updates need a reboot to finish. Reboot this server when the setup is done.');
            }

            return;
        }

        $check = "ssh -o ConnectTimeout=5 -o BatchMode=yes -o StrictHostKeyChecking=no -i {$keyPath} -p {$port} {$user}@{$ip} 'test -f /var/run/reboot-required'";
        if (! Process::run($check)->successful()) {
            return; // no reboot needed
        }

        $this->laraKubeInfo('A reboot is required to finish applying system updates — rebooting now...');

        $sudo = $user !== 'root' ? 'sudo ' : '';
        $rebootCmd = "ssh -o ConnectTimeout=5 -o BatchMode=yes -o StrictHostKeyChecking=no -i {$keyPath} -p {$port} {$user}@{$ip} '{$sudo}reboot'";
        // The reboot kills this SSH session immediately — a non-zero exit or
        // timeout here is the EXPECTED result, not a failure to check for.
        Process::timeout(10)->run($rebootCmd);

        Sleep::sleep(5); // give the box a moment to actually go down before polling

        if (! $this->waitForSsh($user, $ip, $port, $keyPath)) {
            $this->laraKubeWarn('Server did not come back online after reboot — check it manually before continuing.');

            return;
        }

        $this->laraKubeInfo('Server is back online after reboot.');
    }

    /**
     * Does this user have *passwordless* sudo on the host? `sudo -n true` exits 0
     * and prints nothing when it works; otherwise it prints a password/permission
     * error to stderr. Used as a lockout guard before we disable remote root login.
     */
    protected function canSudo($user, $ip, $port, $keyPath): bool
    {
        if ($this->onThisMachine) {
            return true;
        }

        $command = "ssh -o ConnectTimeout=5 -o BatchMode=yes -o StrictHostKeyChecking=no -i {$keyPath} -p {$port} {$user}@{$ip} 'sudo -n true'";
        $result = Process::run($command);

        return trim($result->output().$result->errorOutput()) === '';
    }

    /**
     * Run a bash script on the remote host (sudo-wrapped for non-root users),
     * streaming output live (matching passthru()'s user-visible behavior) via
     * the Process facade, so remote provisioning stays fakeable in tests. No
     * timeout — a remote install/hardening script can legitimately run for
     * minutes, and passthru() never had one either.
     *
     * Returns whether the remote script actually succeeded — callers MUST
     * check this rather than assume it, and MUST NOT print a success message
     * unconditionally afterward. Scripts built by this codebase start with
     * `set -e`, so a failed step aborts the rest silently from the caller's
     * point of view unless this return value is checked.
     */
    protected function runRemoteCommand($user, $ip, $port, $keyPath, $remoteCommand): bool
    {
        $sudo = $user !== 'root' ? 'sudo ' : '';
        $fullCommand = $sudo.'bash -c '.escapeshellarg($remoteCommand);
        $sshCommand = $this->onThisMachine
            ? 'bash -c '.escapeshellarg($remoteCommand)
            : "ssh -i {$keyPath} -p {$port} {$user}@{$ip} ".escapeshellarg($fullCommand);

        // Under --json, stdout carries only the one result line, so the
        // remote script's live output goes to stderr with the rest of the log.
        $result = Process::forever()->run($sshCommand, function (string $type, string $output): void {
            State::isJsonMode() ? State::writeStderr($output) : State::writeStdout($output);
        });

        return $result->successful();
    }

    /**
     * Run a script on the host as $user itself, without sudo. For work that must belong to that
     * user, such as installing a CLI that sets up rootless Podman in their home.
     */
    protected function runRemoteUserCommand(string $user, string $ip, string|int $port, string $keyPath, string $script): bool
    {
        $sshCommand = $this->onThisMachine
            ? 'runuser -l '.escapeshellarg($user).' -c '.escapeshellarg($script)
            : "ssh -i {$keyPath} -p {$port} {$user}@{$ip} ".escapeshellarg('bash -lc '.escapeshellarg($script));

        $result = Process::forever()->run($sshCommand, function (string $type, string $output): void {
            State::isJsonMode() ? State::writeStderr($output) : State::writeStdout($output);
        });

        return $result->successful();
    }
}
