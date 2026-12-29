<?php

use App\Enums\ClusterTool;

/**
 * Pins ClusterTool::forDeployment() — the reverse lookup dynamic PVC backup
 * discovery relies on to decide whether a live Deployment is backup-worthy.
 */
test('resolves an instance-suffixed PRIMARY component', function (): void {
    $match = ClusterTool::forDeployment('openbao-secrets-example-com');
    expect($match['tool'])->toBe(ClusterTool::OPENBAO)
        ->and($match['component']->key)->toBe('app');
});

test('returns null for an unmanaged Deployment — the exclusion mechanism itself', function (): void {
    expect(ClusterTool::forDeployment('prometheus-server'))->toBeNull();
});

test('a canonical tool\'s bare, instance-less name resolves to nothing', function (): void {
    expect(ClusterTool::forDeployment('openbao'))->toBeNull()
        ->and(ClusterTool::forDeployment('vaultwarden'))->toBeNull()
        ->and(ClusterTool::forDeployment('openbao-secrets-example-com'))->not->toBeNull();
});
