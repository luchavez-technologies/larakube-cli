<?php

use App\Enums\ClusterTool;

test('whiteLabel() returns null for all remaining built-in tools', function (): void {
    foreach (ClusterTool::cases() as $tool) {
        expect($tool->whiteLabel())->toBeNull("{$tool->name} should not have whitelabeling spec");
    }
});

test('whiteLabel() returns null for unsupported tools like DNS, NetBird, OpenBao', function (): void {
    $unsupportedTools = [
        ClusterTool::EXTERNAL_DNS,
        ClusterTool::NETBIRD,
        ClusterTool::OPENBAO,
    ];

    foreach ($unsupportedTools as $tool) {
        expect($tool->whiteLabel())->toBeNull("{$tool->name} should not have whitelabeling spec");
    }
});

test('whiteLabel() specs define valid app_name_key, logo_url_key, sub_filter, or blade_variables when present', function (): void {
    $nonNull = array_filter(array_map(fn (ClusterTool $tool) => $tool->whiteLabel(), ClusterTool::cases()));
    expect($nonNull)->toBeArray();
    foreach ($nonNull as $spec) {
        expect(
            isset($spec['app_name_key']) || isset($spec['sub_filter']) || isset($spec['blade_variables']),
        )->toBeTrue('whiteLabel spec must declare app_name_key, sub_filter, or blade_variables');
    }
});
