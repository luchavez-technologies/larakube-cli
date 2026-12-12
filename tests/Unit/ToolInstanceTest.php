<?php

use App\Data\ResourceRef;
use App\Data\ToolInstance;
use App\Enums\ClusterTool;

test('the instance is derived from the host, never passed in', function (): void {
    $instance = ToolInstance::forHost(ClusterTool::PENPOT, 'docs.example.com');

    expect($instance->instance)->toBe('docs-example-com')
        ->and($instance->namespace())->toBe(ClusterTool::PENPOT->namespace());
});

test('every name comes from the same ClusterTool derivation :init and :remove use', function (): void {
    $instance = ToolInstance::forHost(ClusterTool::PENPOT, 'docs.example.com');

    expect($instance->deployment())->toBe(ClusterTool::PENPOT->deploymentName('docs-example-com'))
        ->and($instance->commonsRedisTenants())->toBe(['penpot_docs_example_com'])
        ->and($instance->commonsBuckets())->toBe(['penpot-assets-docs-example-com'])
        ->and($instance->vpnMiddleware())->toEqual(new ResourceRef('Middleware', 'penpot-vpn-only-docs-example-com', 'larakube-shared'));
});

test('two hosts never share a name', function (): void {
    $a = ToolInstance::forHost(ClusterTool::PENPOT, 'a.example.com');
    $b = ToolInstance::forHost(ClusterTool::PENPOT, 'b.example.com');

    expect($a->deployment())->not->toBe($b->deployment())
        ->and(array_intersect($a->commonsRedisTenants(), $b->commonsRedisTenants()))->toBeEmpty()
        ->and(array_intersect($a->commonsBuckets(), $b->commonsBuckets()))->toBeEmpty();
});

test('an unknown component is an error, not a guessed name', function (): void {
    ToolInstance::forHost(ClusterTool::PENPOT, 'docs.example.com')->deployment('nope');
})->throws(LogicException::class);

test('every other resource shares the component\'s stem (ADR 0021)', function (): void {
    $instance = ToolInstance::forHost(ClusterTool::PENPOT, 'docs.example.com');

    expect($instance->base())->toBe('penpot-backend')
        ->and($instance->secret())->toBe('penpot-backend-secrets-docs-example-com')
        ->and($instance->secret(App\Enums\SecretKind::OIDC))->toBe('penpot-backend-oidc-docs-example-com')
        ->and($instance->configMap('config'))->toBe('penpot-backend-config-docs-example-com')
        ->and($instance->volume())->toBe('penpot-backend-storage-docs-example-com');
});

test('the single-tenant helpers refuse a tool that has none, instead of guessing', function (): void {
    ToolInstance::forHost(ClusterTool::HEADLAMP, 'docs.example.com')->database();
})->throws(LogicException::class, 'uses no Commons database');
