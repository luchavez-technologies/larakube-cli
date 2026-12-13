<?php

use App\Data\ResourceRef;
use App\Data\ToolInstance;
use App\Enums\ClusterTool;

test('the instance is derived from the host, never passed in', function (): void {
    $instance = ToolInstance::forHost(ClusterTool::GRAFANA, 'docs.example.com');

    expect($instance->instance)->toBe('docs-example-com')
        ->and($instance->namespace())->toBe(ClusterTool::GRAFANA->namespace());
});

test('every name comes from the same ClusterTool derivation :init and :remove use', function (): void {
    $instance = ToolInstance::forHost(ClusterTool::GRAFANA, 'docs.example.com');
    // Grafana uses its own instance naming, while Stalwart owns both Redis and S3.
    $stalwart = ToolInstance::forHost(ClusterTool::STALWART, 'docs.example.com');

    expect($instance->deployment())->toBe(ClusterTool::GRAFANA->deploymentName('docs-example-com'))
        ->and($stalwart->commonsRedisTenants())->toBe(['stalwart_docs_example_com'])
        ->and($stalwart->commonsBuckets())->toBe(['stalwart-storage-docs-example-com'])
        ->and(ToolInstance::forHost(ClusterTool::GRAFANA, 'docs.example.com')->vpnMiddleware())
        ->toEqual(new ResourceRef('Middleware', 'grafana-vpn-only-docs-example-com', 'larakube-shared'));
});

test('two hosts never share a name', function (): void {
    $a = ToolInstance::forHost(ClusterTool::GRAFANA, 'a.example.com');
    $b = ToolInstance::forHost(ClusterTool::GRAFANA, 'b.example.com');

    expect($a->deployment())->not->toBe($b->deployment())
        ->and(array_intersect($a->commonsRedisTenants(), $b->commonsRedisTenants()))->toBeEmpty()
        ->and(array_intersect($a->commonsBuckets(), $b->commonsBuckets()))->toBeEmpty();
});

test('an unknown component is an error, not a guessed name', function (): void {
    ToolInstance::forHost(ClusterTool::GRAFANA, 'docs.example.com')->deployment('nope');
})->throws(LogicException::class);

test('every other resource shares the component\'s stem (ADR 0021)', function (): void {
    $instance = ToolInstance::forHost(ClusterTool::GRAFANA, 'docs.example.com');

    expect($instance->base())->toBe('grafana')
        ->and($instance->secret())->toBe('grafana-secrets-docs-example-com')
        ->and($instance->secret(App\Enums\SecretKind::OIDC))->toBe('grafana-oidc-docs-example-com')
        ->and($instance->configMap('config'))->toBe('grafana-config-docs-example-com')
        ->and($instance->volume())->toBe('grafana-storage-docs-example-com');
});

test('the single-tenant helpers refuse a tool that has none, instead of guessing', function (): void {
    ToolInstance::forHost(ClusterTool::OPENBAO, 'docs.example.com')->database();
})->throws(LogicException::class, 'uses no Commons database');
