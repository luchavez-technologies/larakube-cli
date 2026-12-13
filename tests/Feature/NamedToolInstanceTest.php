<?php

use App\Enums\ClusterTool;
use App\Traits\InteractsWithToolRegistry;
use Saloon\Http\Faking\MockClient;

pest()->use(InteractsWithToolRegistry::class);

afterEach(function (): void {
    MockClient::destroyGlobal();
});

test('ClusterTool deploymentName, commonsDatabases, and dbSecretRef support named instances', function (): void {
    ssoRegistered();
    expect(ClusterTool::GRAFANA->deploymentName('sister'))->toBe('grafana-sister')
        ->and(ClusterTool::GRAFANA->commonsDatabases('sister'))->toBe(['grafana_sister'])
        ->and(ClusterTool::GRAFANA->dbSecretRef('sister'))->toBe([
            'namespace' => 'larakube-shared',
            'secret' => 'grafana-secrets-sister',
            'key' => 'db-password',
        ]);
});
