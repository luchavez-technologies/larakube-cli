<?php

/**
 * The one picker every wire/unwire pair shares.
 *
 * It exists because the pairs drifted: sso:* listed real installations with
 * their hosts while mail:*, secrets:* and vpn:* listed bare tool labels, so on
 * a cluster running two instances of a tool there was no way to say which one
 * you meant — the picker could not even show the second one existed.
 */

use App\Enums\ClusterTool;
use App\Traits\PicksRegisteredTool;
use Illuminate\Support\Facades\Process;

function picksSubject(string $registryJson): object
{
    Process::fake([
        '*larakube-tools-registry*' => Process::result(output: base64_encode($registryJson)),
        '*' => Process::result(output: ''),
    ]);

    return new class
    {
        use PicksRegisteredTool;

        /** @return array<int, array{tool: ClusterTool, host: ?string, label: string}> */
        public array $seen = [];

        public function laraKubeError(string $m): void {}

        public function line(string $m): void {}

        /** Capture the options the picker would render, without prompting. */
        public function choicesFor(string $kubectl, callable $capable, ?callable $wired = null): array
        {
            $out = [];
            foreach ($this->getRegisteredTools($kubectl) as $entry) {
                $tool = ClusterTool::tryFrom((string) ($entry['tool'] ?? ''));
                if ($tool === null || ! $capable($tool)) {
                    continue;
                }
                $host = (string) ($entry['host'] ?? '');
                if ($wired !== null && ! $wired($tool, $host)) {
                    continue;
                }
                $out[$tool->value.'|'.$host] = $host !== ''
                    ? "{$tool->getLabel()} ({$host})"
                    : $tool->getLabel();
            }

            return $out;
        }
    };
}

test('each registered instance is its own row, labelled by the host that identifies it', function (): void {
    $subject = picksSubject((string) json_encode([
        ['tool' => 'openbao', 'host' => 'notes.example.com'],
        ['tool' => 'openbao', 'host' => 'team.notes.example.com'],
        ['tool' => 'openbao', 'host' => 'vault.example.com'],
    ]));

    $choices = $subject->choicesFor('kubectl', fn (ClusterTool $t): bool => $t->hasSsoWire());

    // Three OpenBao rows, distinguishable by host.
    expect($choices)->toHaveCount(3)
        ->and($choices['openbao|notes.example.com'])->toContain('notes.example.com')
        ->and($choices['openbao|team.notes.example.com'])->toContain('team.notes.example.com')
        ->and($choices['openbao|vault.example.com'])->toContain('vault.example.com');
});

test('keys are strings, never integers', function (): void {
    // Laravel Prompts treats an integer-keyed array as a LIST and returns the
    // selected LABEL instead of the key; casting that back to a tool resolves
    // to whatever sits first. Confirmed live 2026-08-29 — picking NetBird
    // wired Matrix.
    $subject = picksSubject((string) json_encode([
        ['tool' => 'openbao', 'host' => 'secrets.example.com'],
    ]));

    $choices = $subject->choicesFor('kubectl', fn (ClusterTool $t): bool => $t->hasVpnWire());

    expect(array_keys($choices))->each->toBeString()->toContain('|');
});

test('the capability predicate keeps out tools the pair cannot act on', function (): void {
    $subject = picksSubject((string) json_encode([
        ['tool' => 'openbao', 'host' => 'secrets.example.com'],
        ['tool' => 'external-dns', 'host' => 'dns.example.com'],
    ]));

    $choices = $subject->choicesFor('kubectl', fn (ClusterTool $t): bool => $t->hasVpnWire());

    expect($choices)->toHaveKey('openbao|secrets.example.com')
        ->and($choices)->not->toHaveKey('external-dns|dns.example.com');
});

test('the wired gate narrows unwire to instances that are actually wired', function (): void {
    $subject = picksSubject((string) json_encode([
        ['tool' => 'openbao', 'host' => 'notes.example.com'],
        ['tool' => 'openbao', 'host' => 'team.notes.example.com'],
    ]));

    $choices = $subject->choicesFor(
        'kubectl',
        fn (ClusterTool $t): bool => $t->hasVpnWire(),
        fn (ClusterTool $t, string $host): bool => $host === 'team.notes.example.com',
    );

    expect($choices)->toBe(['openbao|team.notes.example.com' => ClusterTool::OPENBAO->getLabel().' (team.notes.example.com)']);
});

test('--tool narrows the list to that tool\'s instances instead of skipping the choice', function (): void {
    // Naming a tool used to mean "and take its default instance", so on a
    // multi-instance tool it silently acted on the wrong one.
    $subject = picksSubject((string) json_encode([
        ['tool' => 'openbao', 'host' => 'notes.example.com'],
        ['tool' => 'openbao', 'host' => 'team.notes.example.com'],
        ['tool' => 'netbird', 'host' => 'vpn.example.com'],
    ]));

    $choices = $subject->choicesFor(
        'kubectl',
        fn (ClusterTool $t): bool => $t->hasVpnWire() && $t === ClusterTool::OPENBAO,
    );

    expect($choices)->toHaveCount(2)
        ->and(array_keys($choices))->each->toStartWith('openbao|');
});
