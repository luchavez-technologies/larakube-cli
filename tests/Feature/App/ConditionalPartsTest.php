<?php

use App\Apps\InstalledApp;
use App\Apps\InstalledDataApps;
use App\Data\ResourceRef;
use App\Exceptions\MissingFlagException;
use App\Traits\InteractsWithBackup;
use App\Traits\InteractsWithVpn;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeKubectl;
use Tests\Support\FakeToolRegistry;

/**
 * One package, two installs: a whole VPN, or only what connects this server to a VPN elsewhere.
 * What the person answered decides which parts the install has, for as long as it is installed.
 */
function twoModePackage(): string
{
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    static $keep = [];
    $keep[] = $dir;
    $base = $dir->path();
    mkdir("{$base}/manifests");
    file_put_contents("{$base}/app.yaml", <<<'YAML'
schema: 1
name: NetBird
slug: netbird
version: 1.0.0
category: security
description: A private network
images:
  netbird:
    repository: example/netbird
    tag: 1.0.0
inputs:
  - key: mode
    type: select
    default: new
    options:
      - { value: new, label: Start a new VPN }
      - { value: join, label: Connect this server to a VPN I already have }
  - key: vpn_url
    type: text
    required: true
    when: "inputs.mode == 'join'"
secrets:
  - name: relay-secret
    kind: base64
    length: 32
    when: "inputs.mode == 'new'"
components:
  - name: netbird
    resources: { requests: { cpu: 10m, memory: 48Mi } }
  - name: dashboard
    when: "inputs.mode == 'new'"
    resources: { requests: { cpu: 10m, memory: 48Mi } }
hosts:
  - prefix: vpn
    port: 80
provides:
  vpn:
    when: "inputs.mode == 'new'"
wiring:
  oidc:
    redirect_path: /oauth2/callback
    when: "inputs.mode == 'new'"
backup:
  volumes:
    - component: netbird
      claim: storage
      when: "inputs.mode == 'new'"
manifests:
  - file: manifests/new.yaml
    when: "inputs.mode == 'new'"
  - file: manifests/join.yaml
    when: "inputs.mode == 'join'"
YAML);
    foreach (['new' => 'whole', 'join' => '${input:vpn_url}'] as $mode => $value) {
        file_put_contents("{$base}/manifests/{$mode}.yaml", <<<YAML
apiVersion: apps/v1
kind: Deployment
metadata:
  name: \${name}
  namespace: \${namespace}
  labels:
    \${labels_yaml}
spec:
  replicas: 1
  selector:
    matchLabels:
      app: \${name}
  template:
    metadata:
      labels:
        app: \${name}
        \${labels_yaml}
    spec:
      containers:
        - name: netbird
          image: \${image:netbird}
          env:
            - name: VPN_MODE
              value: "{$value}"
          envFrom:
            - configMapRef:
                name: \${custom_env_configmap}
                optional: true
            - secretRef:
                name: \${custom_env_secret}
                optional: true
          resources:
            requests:
              cpu: \${components.netbird.cpu}
              memory: \${components.netbird.memory}
YAML);
    }

    return $base;
}

function twoModeViews(): object
{
    return new class
    {
        use InteractsWithBackup, InteractsWithVpn {
            InteractsWithVpn::secretsNamespace insteadof InteractsWithBackup;
        }

        /** The VPN every vpn:* command would act on, '' when this cluster has none. */
        public function vpn(): string
        {
            return $this->vpnInstance('kubectl');
        }

        /** @return list<string> */
        public function volumes(): array
        {
            return array_column($this->dataAppVolumeTargets('kubectl'), 'name');
        }

        /** @return list<string> Secrets a backup reports as missing when they aren't there. */
        public function neededSecrets(): array
        {
            return array_values(array_filter(
                array_column(array_filter($this->backupSecretTargets('kubectl'), fn (array $t): bool => ! $t['optional']), 'name'),
                fn (string $name): bool => str_starts_with($name, 'netbird-'),
            ));
        }
    };
}

test('starting a new VPN needs no address, and the install counts as the VPN', function (): void {
    FakeKubectl::install();
    FakeToolRegistry::install();

    $this->artisan('app:install local --path='.twoModePackage().' --domain=vpn.example.com --allow-undigested --no-interaction')->assertExitCode(0);

    expect(twoModeViews()->vpn())->toBe('vpn-example-com')
        ->and(twoModeViews()->volumes())->toBe(['netbird-storage-vpn-example-com'])
        ->and(twoModeViews()->neededSecrets())->toBe(['netbird-credentials-vpn-example-com'])
        ->and(app(InstalledDataApps::class)->withWiring('kubectl', 'oidc'))->toHaveCount(1);
});

test('connecting to a VPN elsewhere asks for its address', function (): void {
    FakeKubectl::install();
    FakeToolRegistry::install();

    expect(fn () => $this->artisan('app:install local --path='.twoModePackage().' --domain=gateway.example.com --input=mode=join --allow-undigested --no-interaction'))
        ->toThrow(MissingFlagException::class, 'vpn_url');
});

test('a server connected to a VPN elsewhere is not a VPN itself, and has no VPN data to back up or sign in to', function (): void {
    $cluster = FakeKubectl::install();
    FakeToolRegistry::install();

    $this->artisan('app:install local --path='.twoModePackage().' --domain=gateway.example.com --input=mode=join --input=vpn_url=https://vpn.example.com --allow-undigested --no-interaction')->assertExitCode(0);

    $deployment = $cluster->object(new ResourceRef('Deployment', 'netbird-gateway-example-com', 'larakube-netbird'));

    expect($deployment['spec']['template']['spec']['containers'][0]['env'][0]['value'])->toBe('https://vpn.example.com')
        ->and(twoModeViews()->vpn())->toBe('')
        ->and(twoModeViews()->volumes())->toBe([])
        ->and(twoModeViews()->neededSecrets())->toBe([])
        ->and(app(InstalledDataApps::class)->withWiring('kubectl', 'oidc'))->toBeEmpty();
});

test('a generated key whose condition is about the cluster is always backed up', function (): void {
    $spec = AppSpec::fromYaml("slug: x\nsecrets:\n  - { name: a, when: \"requires.database.engine == 'mysql'\" }\n");

    expect(InstalledApp::fromDataApp($spec)->hasGeneratedSecrets())->toBeTrue();
});
