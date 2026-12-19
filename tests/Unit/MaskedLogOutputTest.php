<?php

use App\Support\Console\MaskedLogOutput;
use Symfony\Component\Console\Output\BufferedOutput;

function maskedLogOutputRun(array $lines): array
{
    $log = new BufferedOutput;
    $output = new MaskedLogOutput($log);
    foreach ($lines as $line) {
        $output->writeln($line);
    }

    return [$log->fetch(), $output->fetch()];
}

test('a credential an install prints never reaches the Job log or the stored error', function (string $line, string $secret): void {
    [$log, $captured] = maskedLogOutputRun(['  ▸ Deploying', $line, '  Done']);

    expect($log)->not->toContain($secret)->toContain('••••••')->toContain('Deploying')->toContain('Done')
        ->and($captured)->not->toContain($secret);
})->with([
    'password label' => ['  <fg=gray>Admin Password:</>  <fg=yellow>Sup3rS3cret!</>', 'Sup3rS3cret!'],
    'login pair' => ['  <fg=gray>Admin login:</>  <fg=blue>admin@example.com</> / <fg=blue>Pw-123456</>', 'Pw-123456'],
    'admin slash' => ['  <fg=gray>Grafana:</>  <fg=blue>https://grafana.example.com</>  <fg=gray>admin / Gr4f4na</>', 'Gr4f4na'],
    'token' => ['  API token: tok_abcdef123', 'tok_abcdef123'],
]);

test('a value printed alone after the line that introduces it is masked', function (): void {
    [$log] = maskedLogOutputRun(['  <fg=gray>Or use the password directly:</>', '  <fg=yellow>Lone-Secret-9</>', '  Username · database tenant']);

    expect($log)->not->toContain('Lone-Secret-9')->toContain('Username · database tenant');
});

test('ordinary progress lines pass through unchanged', function (): void {
    [$log] = maskedLogOutputRun(['  ▸ Setting up the shared Commons (postgres)', 'deployment "postgres" successfully rolled out']);

    expect($log)->toBe("  ▸ Setting up the shared Commons (postgres)\ndeployment \"postgres\" successfully rolled out\n");
});

test('prose that mentions Secrets and a command with a colon is not masked', function (): void {
    $line = '  ✅ status.example.com is paused. Its data (PVCs, Secrets) is untouched — run `larakube tool:resume production --domain=status.example.com` to bring it back.';
    [$log] = maskedLogOutputRun([$line]);

    expect($log)->toBe($line."\n");
});

test('a credential after a colon later in the line is still masked', function (): void {
    [$log] = maskedLogOutputRun(['  Grafana: https://grafana.example.com (password: Gr4f4na-9)', '  Admin: password Pw-777777']);

    expect($log)->not->toContain('Gr4f4na-9')->not->toContain('Pw-777777')->toContain('https://grafana.example.com');
});

test('an app whose name or address only looks like a credential word keeps its address', function (string $line): void {
    [$log] = maskedLogOutputRun([$line]);

    expect($log)->not->toContain('••••••')->toContain('larakube.app');
})->with([
    'pass inside a name' => ['  Installed Yopass v14.8.1 at https://paste.larakube.app (larakube-shared).'],
    'secret inside a host' => ['  Installed OpenBao v2.4.0 at https://secrets.larakube.app (larakube-secrets).'],
]);

test('a login error keeps the reason it failed, so LaraKube Cloud can show it', function (string $line): void {
    [$log, $captured] = maskedLogOutputRun([$line]);

    expect($log)->not->toContain('••••••')->toContain('predates per-app logins')
        ->and($captured)->toContain('predates per-app logins');
})->with([
    'redis owner' => ["  LARAKUBE  The Redis login for 'chatwoot_support' isn't working (owner): This Commons Valkey predates per-app logins. Fix: larakube plex:init (it keeps existing data), then run this command again."],
    'valkey owner' => ["  The Valkey login for 'shop_production' isn't working (owner): This Commons Valkey predates per-app logins."],
]);

test('a credential label after a login error is still masked', function (): void {
    [$log] = maskedLogOutputRun(["  The Redis login for 'shop' isn't working (check): retry with password: Leak-123456"]);

    expect($log)->not->toContain('Leak-123456')->toContain("isn't working (check)");
});

test('a registered secret is masked even after the console formatter rewrites its backslashes', function (): void {
    $log = new BufferedOutput;
    $output = new MaskedLogOutput($log);
    $secret = 'q{#5vdMD$\>U5Tq\<od&';
    $output->redact($secret);

    $output->writeln('Provisioned mailbox with '.$secret);

    expect($log->fetch())->toContain('••••••')->not->toContain('U5Tq')
        ->and($output->fetch())->not->toContain('U5Tq');
});
