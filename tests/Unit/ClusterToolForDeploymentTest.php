<?php

use App\Enums\ClusterTool;

/**
 * Pins ClusterTool::forDeployment() — the reverse lookup dynamic PVC backup
 * discovery relies on to decide whether a live Deployment is backup-worthy.
 */
test('resolves an instance-suffixed PRIMARY component', function (): void {
    $match = ClusterTool::forDeployment('zitadel-sso-example-com');
    expect($match['tool'])->toBe(ClusterTool::ZITADEL)
        ->and($match['component']->key)->toBe('zitadel');
});

test('the longest component name wins, so a WORKER is not mistaken for its primary', function (): void {
    $match = ClusterTool::forDeployment('zitadel-db-sso-example-com');
    expect($match['tool'])->toBe(ClusterTool::ZITADEL)
        ->and($match['component']->key)->toBe('db');
});

test('resolves an instance-suffixed Deployment to its base component', function (): void {
    $match = ClusterTool::forDeployment('zitadel-blog-example-com');
    expect($match['tool'])->toBe(ClusterTool::ZITADEL)
        ->and($match['component']->key)->toBe('zitadel');
});

test('resolves an instance-suffixed worker component', function (): void {
    $match = ClusterTool::forDeployment('proxy-flow-example-com');
    expect($match['tool'])->toBe(ClusterTool::ZITADEL);
});

test('returns null for an unmanaged Deployment — the exclusion mechanism itself', function (): void {
    expect(ClusterTool::forDeployment('prometheus-server'))->toBeNull();
});

test('a compound tool\'s component resolves by its own exact name', function (): void {
    $match = ClusterTool::forDeployment('proxy-sso-example-com');
    expect($match['tool'])->toBe(ClusterTool::ZITADEL)
        ->and($match['component']->key)->toBe('proxy');
});

test('a canonical tool\'s bare, instance-less name resolves to nothing', function (): void {
    expect(ClusterTool::forDeployment('zitadel'))->toBeNull()
        ->and(ClusterTool::forDeployment('vaultwarden'))->toBeNull()
        ->and(ClusterTool::forDeployment('zitadel-sso-example-com'))->not->toBeNull();
});
