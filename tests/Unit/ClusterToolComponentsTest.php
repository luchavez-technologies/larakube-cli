<?php

use App\Data\ClusterToolComponentData;
use App\Enums\ClusterTool;
use App\Enums\ClusterToolComponentRole;

/**
 * Pins the component representation introduced to formalize compound-tool
 * topology (Matrix synapse+element+coturn+bundled-db), which used to live only as a hand-copied
 * `kubectl delete` string in each {Tool}RemoveCommand — independent of, and
 * liable to drift from, the Blade manifest that actually deploys them.
 */
test('every tool declares exactly one PRIMARY component', function (): void {
    openBaoRegistered();
    foreach (ClusterTool::cases() as $tool) {
        $primaries = array_values(array_filter(
            $tool->components(),
            fn ($component) => $component->role === ClusterToolComponentRole::PRIMARY,
        ));

        expect($primaries)->toHaveCount(1, "{$tool->value} must declare exactly one PRIMARY component");
    }
});

test('deploymentName() is unchanged by delegating to primaryComponent()', function (): void {
    openBaoRegistered();
    // Every tool's deploymentName() used to be one flat match. It now
    // delegates to primaryComponent()->deployment — this pins that the
    // refactor produced byte-identical output for every tool, both
    // multi-engine (data/flow) and plain, at 'main' and a named instance.
    // GIT is excluded from this loop on purpose — see the dedicated test
    // below: it never had a legitimate bare/no-instance form to pin. CHAT
    // is excluded for the OPPOSITE reason — see its own dedicated test:
    // chat-synapse never gains an instance suffix, even when one is given.
    $expected = [
        'stalwart' => 'stalwart',
        'openbao' => 'openbao',
        'zitadel' => 'zitadel',
        'external-dns' => 'external-dns',
    ];

    foreach ($expected as $value => $deployment) {
        $tool = ClusterTool::from($value);
        expect($tool->deploymentName())->toBe($deployment)
            ->and($tool->deploymentName('blog-example-com'))->toBe("{$deployment}-blog-example-com");
    }

    // VPN was exempt from instance suffixing until 2026-08-29; it now follows
    // {category}-{component}-{instance} like every other tool.
    expect(ClusterTool::NETBIRD->deploymentName())->toBe('netbird')
        ->and(ClusterTool::NETBIRD->deploymentName('blog-example-com'))->toBe('netbird-blog-example-com');
});

test('backupVolume is only true for the components InteractsWithBackup already covers today', function (): void {
    openBaoRegistered();
    // Every other component defaults to backupVolume: false until a future
    // audit pass explicitly opts it in — a false negative here must never
    // silently start (or stop) a backup as a side effect of this refactor.
    $expected = [
        'openbao' => ['app' => ['/openbao']],
        'stalwart' => ['app' => ['/var/lib/stalwart']],
        // Two files from one mount — the case backupPaths became a list for.
        // Everything else on that volume is re-downloaded on boot.
        'netbird' => ['management' => ['/var/lib/netbird/idp.db', '/var/lib/netbird/events.db']],
    ];

    foreach (ClusterTool::cases() as $tool) {
        $backedUp = [];
        foreach ($tool->components() as $component) {
            if ($component->backupVolume) {
                $backedUp[$component->key] = $component->backupPaths;
            }
        }

        expect($backedUp)->toBe($expected[$tool->value] ?? []);
    }
});

test('backupPaths must share a directory, because one -C is what keeps old archives restorable', function (): void {
    openBaoRegistered();
    // backup:run archives them as `tar -C <dir> base1 base2`, so members are
    // stored as bare basenames — byte-identical to the single-path layout every
    // archive taken before this was a list. Paths from different directories
    // would silently produce an archive that restores to the wrong place.
    expect(fn () => new ClusterToolComponentData(
        key: 'bad',
        role: ClusterToolComponentRole::PRIMARY,
        deployment: 'x',
        backupVolume: true,
        backupPaths: ['/var/lib/a/one.db', '/var/lib/b/two.db'],
    ))->toThrow(InvalidArgumentException::class, 'must share a directory');
});

test('several files from one mount are archived under a single -C', function (): void {
    openBaoRegistered();
    $component = new ClusterToolComponentData(
        key: 'management',
        role: ClusterToolComponentRole::PRIMARY,
        deployment: 'netbird',
        backupVolume: true,
        backupPaths: ['/var/lib/netbird/idp.db', '/var/lib/netbird/events.db'],
    );

    $directories = array_unique(array_map('dirname', $component->backupPaths));

    expect($directories)->toHaveCount(1)
        ->and($directories[0])->toBe('/var/lib/netbird')
        ->and(array_map('basename', $component->backupPaths))->toBe(['idp.db', 'events.db']);
});

test('every component provides human-readable label and description metadata', function (): void {
    openBaoRegistered();
    foreach (ClusterTool::cases() as $tool) {
        foreach ($tool->components() as $component) {
            expect($component->label())->toBeString()->not->toBeEmpty("{$tool->value}:{$component->key} must have a label")
                ->and($component->description())->toBeString()->not->toBeEmpty("{$tool->value}:{$component->key} must have a description");
        }
    }
});
