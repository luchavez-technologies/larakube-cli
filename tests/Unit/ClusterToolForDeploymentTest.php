<?php

use App\Enums\ClusterTool;

/**
 * Pins ClusterTool::forDeployment() — the reverse lookup dynamic PVC backup
 * discovery relies on to decide whether a live Deployment is backup-worthy.
 */
test('resolves an instance-suffixed PRIMARY component', function (): void {
    $match = ClusterTool::forDeployment('netbird-vpn-example-com');
    expect($match['tool'])->toBe(ClusterTool::NETBIRD)
        ->and($match['component']->key)->toBe('management');
});

test('the longest component name wins, so a WORKER is not mistaken for its primary', function (): void {
    // "netbird-client" is itself the client component's own base deployment
    // name — the exact-match-first pass must resolve it directly to the
    // "client" component without ever falling through to the suffix-stripping
    // pass that would read it as the "netbird" primary.
    $match = ClusterTool::forDeployment('netbird-client-vpn-example-com');
    expect($match['tool'])->toBe(ClusterTool::NETBIRD)
        ->and($match['component']->key)->toBe('client');
});

test('resolves an instance-suffixed Deployment to its base component', function (): void {
    $match = ClusterTool::forDeployment('windmill-blog-example-com');
    expect($match['tool'])->toBe(ClusterTool::WINDMILL)
        ->and($match['component']->key)->toBe('app');
});

test('checks every engine variant, not just the default', function (): void {
    // A windmill instance must resolve to its own identity.
    $match = ClusterTool::forDeployment('windmill-flow-example-com');
    expect($match['tool'])->toBe(ClusterTool::WINDMILL);
});

test('returns null for an unmanaged Deployment — the exclusion mechanism itself', function (): void {
    expect(ClusterTool::forDeployment('prometheus-server'))->toBeNull();
});

test('a compound tool\'s bundled-storage component resolves by its own exact name', function (): void {
    $match = ClusterTool::forDeployment('synapse-db-chat-example-com');
    expect($match['tool'])->toBe(ClusterTool::MATRIX)
        ->and($match['component']->key)->toBe('db');
});

test('a canonical tool\'s bare, instance-less name resolves to nothing', function (): void {
    // A dead `deployment/stalwart` once aborted backup:run by claiming to be Mail.
    expect(ClusterTool::forDeployment('stalwart'))->toBeNull()
        ->and(ClusterTool::forDeployment('vaultwarden'))->toBeNull()
        ->and(ClusterTool::forDeployment('stalwart-mail-example-com'))->not->toBeNull();
});
