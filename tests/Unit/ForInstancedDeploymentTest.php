<?php

use App\Enums\ClusterTool;

test('a suffixed deployment yields its tool and instance', function (): void {
    $hit = ClusterTool::forInstancedDeployment('zitadel-notes-luchtech-dev');

    expect($hit)->not->toBeNull()
        ->and($hit['tool'])->toBe(ClusterTool::ZITADEL)
        ->and($hit['instance'])->toBe('notes-luchtech-dev');
});

test('a bare component name is deliberately NOT matched', function (): void {
    // No suffix means no recoverable identity, so tool:list --refresh leaves it
    // undiscovered until it is migrated. That absence IS the migration list.
    expect(ClusterTool::forInstancedDeployment('ocis'))->toBeNull()
        ->and(ClusterTool::forInstancedDeployment('chat-synapse'))->toBeNull()
        ->and(ClusterTool::forInstancedDeployment('documenso'))->toBeNull()
        // ...and so is the permissive lookup, for a migrated tool.
        ->and(ClusterTool::forDeployment('ocis'))->toBeNull();
});

test('the longest matching component wins', function (): void {
    // Otherwise zitadel-db-sso-x resolves to the zitadel component with the
    // instance "db-sso-x".
    $hit = ClusterTool::forInstancedDeployment('zitadel-db-sso-luchtech-dev');

    expect($hit['tool'])->toBe(ClusterTool::ZITADEL)
        ->and($hit['component']->deployment)->toBe('zitadel-db')
        ->and($hit['instance'])->toBe('sso-luchtech-dev');
});

test('components added to close the enum gaps are now discoverable', function (): void {
    foreach ([
        'zitadel-db-sso-luchtech-dev' => [ClusterTool::ZITADEL, 'sso-luchtech-dev'],
        'proxy-sso-luchtech-dev' => [ClusterTool::ZITADEL, 'sso-luchtech-dev'],
    ] as $deployment => [$tool, $instance]) {
        $hit = ClusterTool::forInstancedDeployment($deployment);

        expect($hit)->not->toBeNull()
            ->and($hit['tool'])->toBe($tool)
            ->and($hit['instance'])->toBe($instance);
    }
});

test('unrelated cluster infrastructure never maps to a tool', function (): void {
    expect(ClusterTool::forInstancedDeployment('kube-state-metrics'))->toBeNull()
        ->and(ClusterTool::forInstancedDeployment('external-secrets-webhook'))->toBeNull()
        ->and(ClusterTool::forInstancedDeployment('reloader-reloader'))->toBeNull();
});

test('a headless tool is identified by a null service(), not a parallel contract', function (): void {
    // service() already models "exposes something over HTTP". Adding a
    // NeedsDomain contract beside it would be a second source of truth that
    // could disagree.
    expect(ClusterTool::EXTERNAL_DNS->service())->toBeNull();

    foreach ([ClusterTool::ZITADEL, ClusterTool::OPENBAO] as $tool) {
        expect($tool->service())->not->toBeNull();
    }
});

test('zitadel components map to their respective component roles and share the same instance', function (): void {
    $expected = [
        'zitadel-sso-luchtech-dev' => ['comp' => 'zitadel', 'role' => App\Enums\ClusterToolComponentRole::PRIMARY],
        'zitadel-db-sso-luchtech-dev' => ['comp' => 'zitadel-db', 'role' => App\Enums\ClusterToolComponentRole::DATABASE],
        'proxy-sso-luchtech-dev' => ['comp' => 'proxy', 'role' => App\Enums\ClusterToolComponentRole::AUTH],
    ];

    foreach ($expected as $deployment => $data) {
        $hit = ClusterTool::forInstancedDeployment($deployment);

        expect($hit)->not->toBeNull()
            ->and($hit['tool'])->toBe(ClusterTool::ZITADEL)
            ->and($hit['component']->deployment)->toBe($data['comp'])
            ->and($hit['component']->role)->toBe($data['role'])
            ->and($hit['instance'])->toBe('sso-luchtech-dev');
    }
});
