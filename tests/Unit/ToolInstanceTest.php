<?php

use App\Data\ResourceRef;
use App\Data\ToolInstance;
use App\Enums\ClusterTool;

test('the instance is derived from the host, never passed in', function (): void {
    $instance = ToolInstance::forHost(ClusterTool::BULWARK, 'docs.example.com');

    expect($instance->instance)->toBe('docs-example-com')
        ->and($instance->namespace())->toBe(ClusterTool::BULWARK->namespace());
});

test('every name comes from the same ClusterTool derivation :init and :remove use', function (): void {
    $instance = ToolInstance::forHost(ClusterTool::BULWARK, 'docs.example.com');
    // Bulwark has no Commons database, so the Commons tenant and bucket names are
    // checked on Stalwart, the tool that owns both.
    $stalwart = ToolInstance::forHost(ClusterTool::STALWART, 'docs.example.com');

    expect($instance->deployment())->toBe(ClusterTool::BULWARK->deploymentName('docs-example-com'))
        ->and($stalwart->commonsRedisTenants())->toBe(['stalwart_docs_example_com'])
        ->and($stalwart->commonsBuckets())->toBe(['stalwart-storage-docs-example-com'])
        ->and($instance->vpnMiddleware())->toEqual(new ResourceRef('Middleware', 'bulwark-vpn-only-docs-example-com', 'larakube-shared'));
});

test('two hosts never share a name', function (): void {
    $a = ToolInstance::forHost(ClusterTool::BULWARK, 'a.example.com');
    $b = ToolInstance::forHost(ClusterTool::BULWARK, 'b.example.com');

    expect($a->deployment())->not->toBe($b->deployment())
        ->and(array_intersect($a->commonsRedisTenants(), $b->commonsRedisTenants()))->toBeEmpty()
        ->and(array_intersect($a->commonsBuckets(), $b->commonsBuckets()))->toBeEmpty();
});

test('an unknown component is an error, not a guessed name', function (): void {
    ToolInstance::forHost(ClusterTool::BULWARK, 'docs.example.com')->deployment('nope');
})->throws(LogicException::class);

test('every other resource shares the component\'s stem (ADR 0021)', function (): void {
    $instance = ToolInstance::forHost(ClusterTool::BULWARK, 'docs.example.com');

    expect($instance->base())->toBe('bulwark')
        ->and($instance->secret())->toBe('bulwark-secrets-docs-example-com')
        ->and($instance->secret(App\Enums\SecretKind::OIDC))->toBe('bulwark-oidc-docs-example-com')
        ->and($instance->configMap('config'))->toBe('bulwark-config-docs-example-com')
        ->and($instance->volume())->toBe('bulwark-storage-docs-example-com');
});

test('the single-tenant helpers refuse a tool that has none, instead of guessing', function (): void {
    ToolInstance::forHost(ClusterTool::BULWARK, 'docs.example.com')->database();
})->throws(LogicException::class, 'uses no Commons database');
