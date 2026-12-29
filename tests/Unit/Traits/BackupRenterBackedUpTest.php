<?php

use App\Apps\InstalledApp;
use App\Traits\InteractsWithBackup;
use Illuminate\Support\Facades\Process;
use LaraKube\AppSchema\AppSpec;

function renterBackupApp(string $namespace, string $instance, string $database): InstalledApp
{
    $spec = AppSpec::fromYaml(<<<'YAML'
schema: 1
name: Flow
slug: flow
version: 1.0.0
category: automation
description: Workflows
namespace: larakube-shared
images:
  flow:
    repository: example/flow
    tag: 1.0.0
    digest: sha256:dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd
components:
  - name: flow
    resources:
      requests:
        cpu: 50m
        memory: 128Mi
secrets:
  - key: encryption-key
manifests:
  - file: manifests/shared.yaml
YAML);

    return InstalledApp::fromDataApp($spec, ['tool' => 'flow', 'instance' => $instance, 'namespace' => $namespace, 'source' => 'data'], [
        'bindings' => ['postgres' => ['source' => 'commons', 'database' => $database, 'password_secret_name' => "{$instance}-database"]],
    ]);
}

function renterBackupReader(): object
{
    return new class
    {
        use InteractsWithBackup;

        public function secrets(): array
        {
            return $this->backupSecretTargets('kubectl --context kiri');
        }

        public function owners(): array
        {
            return $this->backupItemOwners('kubectl --context kiri');
        }

        public function skippedDatabases(): array
        {
            return $this->renterBackedUpDatabases('kubectl --context kiri');
        }

        protected function installedDataAppsForBackup(string $kubectl): array
        {
            return [
                renterBackupApp('larakube-shared', 'flow-main', 'flow_main'),
                renterBackupApp('larakube-guest-own', 'flow-own', 'flow_own'),
                renterBackupApp('larakube-guest-host', 'flow-host', 'flow_host'),
            ];
        }
    };
}

test('the server backup leaves out spaces their renters back up, and nothing else', function (): void {
    Process::fake(['*get namespace -l larakube.app/backed-up-by=renter*' => Process::result(output: 'larakube-guest-own')]);
    $reader = renterBackupReader();

    expect(collect($reader->secrets())->pluck('namespace')->unique()->values()->all())->toBe(['larakube-shared', 'larakube-guest-host'])
        ->and($reader->skippedDatabases())->toBe(['flow_own']);
});

test('with no renter backing up, the server backup covers every space', function (): void {
    Process::fake(['*' => Process::result(output: '')]);
    $reader = renterBackupReader();

    expect(collect($reader->secrets())->where('optional', false))->toHaveCount(3)
        ->and($reader->skippedDatabases())->toBe([]);
});

test('each backed-up item names the app it belongs to and what it is to that app', function (): void {
    $owners = renterBackupReader()->owners();

    expect($owners['database:flow_own'])->toBe(['app' => 'flow', 'instance' => 'flow-own', 'namespace' => 'larakube-guest-own', 'role' => 'postgres'])
        ->and(collect($owners)->filter(fn (array $o, string $item): bool => str_starts_with($item, 'secret:') && $o['instance'] === 'flow-own')->pluck('role')->all())->toBe(['keys', 'custom'])
        ->and($owners['database:flow_host']['instance'])->toBe('flow-host');
});
