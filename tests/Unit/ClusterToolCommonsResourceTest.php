<?php

use App\Enums\ClusterTool;

test('forCommonsResource resolves a tool from its Commons DB name', function (): void {
    expect(ClusterTool::forCommonsResource('netbird'))->toBe(ClusterTool::NETBIRD)
        ->and(ClusterTool::forCommonsResource('zitadel'))->toBe(ClusterTool::ZITADEL);
});

test('forCommonsResource returns null for a genuine Application Tenant', function (): void {
    expect(ClusterTool::forCommonsResource('luchtech_local'))->toBeNull()
        ->and(ClusterTool::forCommonsResource('demo-production'))->toBeNull();
});

test('resolveCommonsResource names the tool and the instance an instanced tenant belongs to', function (): void {
    $cases = [
        'zitadel_docs_example_com' => [ClusterTool::ZITADEL, 'docs-example-com'],
        'netbird_vpn_luchtech_dev' => [ClusterTool::NETBIRD, 'vpn-luchtech-dev'],
    ];

    foreach ($cases as $name => [$tool, $instance]) {
        $resolved = ClusterTool::resolveCommonsResource($name);

        expect($resolved['tool'] ?? null)->toBe($tool, $name)
            ->and($resolved['instance'] ?? null)->toBe($instance, $name);
    }

    // A bare name is the tool itself, and an application tenant is nobody's.
    expect(ClusterTool::resolveCommonsResource('zitadel'))->toBe(['tool' => ClusterTool::ZITADEL, 'instance' => null])
        ->and(ClusterTool::resolveCommonsResource('luchtech_local'))->toBeNull();
});
