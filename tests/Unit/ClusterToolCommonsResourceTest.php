<?php

use App\Enums\ClusterTool;

test('forCommonsResource resolves a tool from its Commons DB name', function (): void {
    expect(ClusterTool::forCommonsResource('documenso'))->toBe(ClusterTool::DOCUMENSO)
        ->and(ClusterTool::forCommonsResource('zitadel'))->toBe(ClusterTool::ZITADEL);
});

test('forCommonsResource resolves a tool from its Commons bucket name', function (): void {
    expect(ClusterTool::forCommonsResource('documenso-storage'))->toBe(ClusterTool::DOCUMENSO)
        ->and(ClusterTool::forCommonsResource('ocis-storage'))->toBe(ClusterTool::OCIS);
});

test('forCommonsResource returns null for a genuine Application Tenant', function (): void {
    expect(ClusterTool::forCommonsResource('luchtech_local'))->toBeNull()
        ->and(ClusterTool::forCommonsResource('demo-production'))->toBeNull();
});

test('resolveCommonsResource names the tool and the instance an instanced tenant or bucket belongs to', function (): void {
    $cases = [
        'stalwart_docs_example_com' => [ClusterTool::STALWART, 'docs-example-com'],
        'stalwart-storage-send-luchtech-dev' => [ClusterTool::STALWART, 'send-luchtech-dev'],
        'stalwart-storage-notes-luchtech-dev' => [ClusterTool::STALWART, 'notes-luchtech-dev'],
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
