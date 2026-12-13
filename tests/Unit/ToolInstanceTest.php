<?php

use App\Data\ResourceRef;
use App\Data\ToolInstance;
use App\Enums\ClusterTool;

test('the instance is derived from the host, never passed in', function (): void {
    $instance = ToolInstance::forHost(ClusterTool::OPENBAO, 'docs.example.com');

    expect($instance->instance)->toBe('docs-example-com')
        ->and($instance->namespace())->toBe(ClusterTool::OPENBAO->namespace());
});

test('every name comes from the same ClusterTool derivation :init and :remove use', function (): void {
    $instance = ToolInstance::forHost(ClusterTool::OPENBAO, 'docs.example.com');
    // OpenBao uses its own instance naming, while Stalwart owns both Redis and S3.
    $stalwart = ToolInstance::forHost(ClusterTool::STALWART, 'docs.example.com');

    expect($instance->deployment())->toBe(ClusterTool::OPENBAO->deploymentName('docs-example-com'))
        ->and($stalwart->commonsRedisTenants())->toBe(['stalwart_docs_example_com'])
        ->and($stalwart->commonsBuckets())->toBe(['stalwart-storage-docs-example-com'])
        ->and(ToolInstance::forHost(ClusterTool::OPENBAO, 'docs.example.com')->vpnMiddleware())
        ->toEqual(new ResourceRef('Middleware', 'openbao-vpn-only-docs-example-com', 'larakube-secrets'));
});

test('two hosts never share a name', function (): void {
    $a = ToolInstance::forHost(ClusterTool::OPENBAO, 'a.example.com');
    $b = ToolInstance::forHost(ClusterTool::OPENBAO, 'b.example.com');

    expect($a->deployment())->not->toBe($b->deployment())
        ->and(array_intersect($a->commonsRedisTenants(), $b->commonsRedisTenants()))->toBeEmpty()
        ->and(array_intersect($a->commonsBuckets(), $b->commonsBuckets()))->toBeEmpty();
});

test('an unknown component is an error, not a guessed name', function (): void {
    ToolInstance::forHost(ClusterTool::OPENBAO, 'docs.example.com')->deployment('nope');
})->throws(LogicException::class);

test('every other resource shares the component\'s stem (ADR 0021)', function (): void {
    $instance = ToolInstance::forHost(ClusterTool::OPENBAO, 'docs.example.com');

    expect($instance->base())->toBe('openbao')
        ->and($instance->secret())->toBe('openbao-secrets-docs-example-com')
        ->and($instance->secret(App\Enums\SecretKind::OIDC))->toBe('openbao-oidc-docs-example-com')
        ->and($instance->configMap('config'))->toBe('openbao-config-docs-example-com')
        ->and($instance->volume())->toBe('openbao-storage-docs-example-com');
});

test('the single-tenant helpers refuse a tool that has none, instead of guessing', function (): void {
    ToolInstance::forHost(ClusterTool::OPENBAO, 'docs.example.com')->database();
})->throws(LogicException::class, 'uses no Commons database');
