<?php

use App\Commands\Cloud\CloudAppsTerminalCommand;

test('each part maps to its own Deployment', function (): void {
    $deployments = ['queue-worker-app-blog', 'queue-worker-app-worker-blog', 'queue-worker-app-scheduler-blog'];

    expect(CloudAppsTerminalCommand::deploymentFor($deployments, 'web'))->toBe('queue-worker-app-blog')
        ->and(CloudAppsTerminalCommand::deploymentFor($deployments, 'worker'))->toBe('queue-worker-app-worker-blog')
        ->and(CloudAppsTerminalCommand::deploymentFor($deployments, 'scheduler'))->toBe('queue-worker-app-scheduler-blog')
        ->and(CloudAppsTerminalCommand::deploymentFor(['blog'], 'scheduler'))->toBeNull();
});
