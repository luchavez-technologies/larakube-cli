<?php

use App\Apps\InstalledApp;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;

function installedAppDeploymentsSpec(): AppSpec
{
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    file_put_contents($dir->path('manifests/shared.yaml'), "apiVersion: v1\nkind: Service\nmetadata:\n  name: \${name}\n");
    file_put_contents($dir->path('app.yaml'), <<<'YAML'
schema: 1
name: Example
slug: photon
version: 1.0.0
category: utility
description: Test app
namespace: larakube-shared
images:
  app:
    repository: example/app
    tag: 1.0.0
components:
  - name: photon
  - name: runners
manifests:
  - file: manifests/shared.yaml
YAML);

    static $keep = [];
    $keep[] = $dir;

    return AppSpec::fromDirectory($dir->path());
}

test('a data app names the Deployments its install applied, not one per component', function (): void {
    $app = InstalledApp::fromDataApp(installedAppDeploymentsSpec(), ['instance' => 'flow-example-com'], [
        'appliedResources' => [
            ['kind' => 'Service', 'name' => 'photon-flow-example-com', 'namespace' => 'larakube-shared'],
            ['kind' => 'Deployment', 'name' => 'photon-flow-example-com', 'namespace' => 'larakube-shared'],
        ],
    ]);

    expect($app->deploymentNames())->toBe(['photon-flow-example-com']);
});

test('without a record of what was applied, a data app falls back to one Deployment per component', function (): void {
    $app = InstalledApp::fromDataApp(installedAppDeploymentsSpec(), ['instance' => 'flow-example-com']);

    expect($app->deploymentNames())->toHaveCount(2);
});
