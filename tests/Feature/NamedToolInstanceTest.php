<?php

use App\Enums\ClusterTool;
use App\Traits\InteractsWithToolRegistry;
use Saloon\Http\Faking\MockClient;

pest()->use(InteractsWithToolRegistry::class);

afterEach(function (): void {
    MockClient::destroyGlobal();
});

test('ClusterTool deploymentName supports named instances', function (): void {
    expect(ClusterTool::OPENBAO->deploymentName('sister'))->toBe('openbao-sister');
});
