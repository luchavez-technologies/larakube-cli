<?php

use App\Enums\ClusterTool;

test('a suffixed deployment yields its tool and instance', function (): void {
    $hit = ClusterTool::forInstancedDeployment('openbao-notes-luchtech-dev');

    expect($hit)->not->toBeNull()
        ->and($hit['tool'])->toBe(ClusterTool::OPENBAO)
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

test('unrelated cluster infrastructure never maps to a tool', function (): void {
    expect(ClusterTool::forInstancedDeployment('kube-state-metrics'))->toBeNull()
        ->and(ClusterTool::forInstancedDeployment('external-secrets-webhook'))->toBeNull()
        ->and(ClusterTool::forInstancedDeployment('reloader-reloader'))->toBeNull();
});

test('every remaining built-in tool maps to a SharedClusterService', function (): void {
    foreach (ClusterTool::cases() as $tool) {
        expect($tool->service())->not->toBeNull();
    }
});
