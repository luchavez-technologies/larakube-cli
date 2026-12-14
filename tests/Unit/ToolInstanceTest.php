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
    $openbao = ToolInstance::forHost(ClusterTool::OPENBAO, 'docs.example.com');
    $zitadel = ToolInstance::forHost(ClusterTool::ZITADEL, 'docs.example.com');

    expect($openbao->deployment())->toBe(ClusterTool::OPENBAO->deploymentName('docs-example-com'))
        ->and($zitadel->database())->toBe('zitadel_docs_example_com')
        ->and($openbao->vpnMiddleware())
        ->toEqual(new ResourceRef('Middleware', 'openbao-vpn-only-docs-example-com', 'larakube-secrets'));
});

test('two hosts never share a name', function (): void {
    $a = ToolInstance::forHost(ClusterTool::ZITADEL, 'a.example.com');
    $b = ToolInstance::forHost(ClusterTool::ZITADEL, 'b.example.com');

    expect($a->deployment())->not->toBe($b->deployment())
        ->and($a->database())->not->toBe($b->database())
        ->and($a->secret())->not->toBe($b->secret());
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
