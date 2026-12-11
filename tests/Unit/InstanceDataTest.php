<?php

use App\Data\InstanceData;
use App\Enums\ClusterTool;

test('InstanceData round-trips a raw registry entry onto its properties', function (): void {
    // The registry's own raw arrays use these exact camelCase keys (see
    // InteractsWithToolRegistry) — matching
    // ConfigData/GlobalConfigData's convention of no name translation
    // between the Data class and its persisted JSON.
    $data = InstanceData::from([
        'tool' => 'wordpress',
        'host' => 'data.example.com',
        'instance' => 'main',
        'aliases' => ['alt.example.com'],
        'adminEmail' => 'admin@example.com',
        'engine' => 'wordpress',
        'installedAt' => '2026-08-01T09:00:00+00:00',
        'updatedAt' => '2026-08-09T12:00:00+00:00',
    ]);

    expect($data->tool)->toBe('wordpress')
        ->and($data->getTool())->toBe(ClusterTool::WORDPRESS)
        ->and($data->host)->toBe('data.example.com')
        ->and($data->instance)->toBe('main')
        ->and($data->aliases)->toBe(['alt.example.com'])
        ->and($data->adminEmail)->toBe('admin@example.com')
        ->and($data->engine)->toBe('wordpress')
        ->and($data->installedAt)->toBe('2026-08-01T09:00:00+00:00')
        ->and($data->updatedAt)->toBe('2026-08-09T12:00:00+00:00');
});

test('InstanceData stores dates as ISO-8601 strings, not raw timestamps', function (): void {
    $data = InstanceData::from([
        'tool' => 'zitadel',
        'installedAt' => '2026-08-01T09:00:00+00:00',
        'updatedAt' => '2026-08-01T09:00:00+00:00',
    ]);

    expect($data->installedAt)->toBeString()
        ->and($data->installedAt)->toBe('2026-08-01T09:00:00+00:00')
        ->and($data->updatedAt)->toBeString();
});

test('getTool() returns null for an unrecognized or missing tool value', function (): void {
    expect((new InstanceData(tool: 'not-a-real-tool'))->getTool())->toBeNull()
        ->and((new InstanceData)->getTool())->toBeNull();
});

test('adminEmail defaults to null for tools that never record one (e.g. mail, flow)', function (): void {
    $data = InstanceData::from([
        'tool' => 'flow',
        'host' => 'flow.example.com',
        'instance' => 'main',
    ]);

    expect($data->adminEmail)->toBeNull();
});

test('engine defaults to null for tools with no engine concept', function (): void {
    $data = InstanceData::from([
        'tool' => 'zitadel',
        'host' => 'sso.example.com',
        'instance' => 'main',
    ]);

    expect($data->engine)->toBeNull();
});
