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
    expect(ClusterTool::ZITADEL->deploymentName('sister'))->toBe('zitadel-sister')
        ->and(ClusterTool::ZITADEL->commonsDatabases('sister'))->toBe(['zitadel_sister'])
        ->and(ClusterTool::ZITADEL->dbSecretRef('sister'))->toBe([
            'namespace' => 'larakube-sso',
            'secret' => 'zitadel-secrets-sister',
            'key' => 'db-password',
        ]);
});
