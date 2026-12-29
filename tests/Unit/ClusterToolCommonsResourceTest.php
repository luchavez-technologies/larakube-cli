<?php

use App\Enums\ClusterTool;

test('forCommonsResource returns null for a genuine Application Tenant', function (): void {
    expect(ClusterTool::forCommonsResource('luchtech_local'))->toBeNull()
        ->and(ClusterTool::forCommonsResource('demo-production'))->toBeNull();
});

test('resolveCommonsResource names no tool for an application tenant', function (): void {
    expect(ClusterTool::resolveCommonsResource('luchtech_local'))->toBeNull();
});
