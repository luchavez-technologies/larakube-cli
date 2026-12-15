<?php

use App\Data\ResourceRef;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeKubectl;
use Tests\Support\FakeToolRegistry;

/**
 * A catalog app's CronJob has no replica count, so `tool:pause` used to scale
 * the app's Deployments to zero and leave its CronJob starting a Job on its
 * schedule. Pause now suspends the app's own CronJobs (marking them) and
 * Resume turns back on only the ones it marked.
 */
function makeCronJobPauseApp(): string
{
    $dir = TemporaryDirectory::make()->deleteWhenDestroyed();
    $base = $dir->path();
    mkdir("{$base}/manifests", 0755, true);

    file_put_contents("{$base}/app.yaml", <<<'YAML'
schema: 1
name: Ticker
slug: ticker
version: 1.0.0
category: utility
description: Data app with a scheduled job
images:
  app:
    repository: example/ticker
    tag: 1.0.0
components:
  - name: ticker
    resources:
      requests:
        cpu: 50m
        memory: 128Mi
hosts:
  - prefix: ticker
    port: 8080
manifests:
  - file: manifests/shared.yaml
YAML);

    file_put_contents("{$base}/manifests/shared.yaml", <<<'YAML'
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
  labels:
    ${labels_yaml}
spec:
  replicas: 1
  selector:
    matchLabels:
      app: ${name}
  template:
    metadata:
      labels:
        app: ${name}
    spec:
      containers:
        - name: ticker
          image: ${image:app}
          envFrom:
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
          ports:
            - containerPort: 8080
---
apiVersion: batch/v1
kind: CronJob
metadata:
  name: ${name}-tick
  namespace: ${namespace}
  labels:
    ${labels_yaml}
spec:
  schedule: "* * * * *"
  jobTemplate:
    spec:
      template:
        spec:
          restartPolicy: Never
          containers:
            - name: tick
              image: ${image:app}
YAML);

    static $pool = [];
    $pool[] = $dir;

    return $base;
}

function installCronJobPauseApp(object $test): FakeKubectl
{
    $fake = FakeKubectl::install();
    FakeToolRegistry::install();

    $test->artisan('app:install local --path='.makeCronJobPauseApp().' --domain=ticker.example.com --allow-undigested --no-interaction')
        ->assertExitCode(0);

    return $fake;
}

function cronJobPauseAnnotateCalls(FakeKubectl $fake, string $cronJob): array
{
    return array_values(array_filter(
        $fake->calls(),
        static fn (array $args): bool => ($args[0] ?? '') === 'annotate' && ($args[1] ?? '') === 'cronjob' && ($args[2] ?? '') === $cronJob,
    ));
}

test('tool:pause suspends the app\'s CronJob, marks it, and removes its running Job', function (): void {
    $fake = installCronJobPauseApp($this);
    $ref = new ResourceRef('CronJob', 'ticker-ticker-example-com-tick', 'larakube-ticker');

    expect($fake->has($ref))->toBeTrue();

    $live = $fake->object($ref);
    $live['status'] = ['active' => [['kind' => 'Job', 'name' => 'ticker-tick-29012345']]];
    $fake->with($live);

    $this->artisan('tool:pause local --domain=ticker.example.com')
        ->expectsOutputToContain('is paused')
        ->assertExitCode(0);

    expect($fake->object($ref)['spec']['suspend'] ?? null)->toBeTrue()
        ->and(cronJobPauseAnnotateCalls($fake, 'ticker-ticker-example-com-tick')[0] ?? [])->toContain('larakube.app/paused-cronjob=true')
        ->and($fake->calls())->toContain(['delete', 'job', 'ticker-tick-29012345', '-n', 'larakube-ticker', '--ignore-not-found']);
});

test('tool:pause leaves another app\'s CronJob in the same namespace alone', function (): void {
    $fake = installCronJobPauseApp($this);
    $other = new ResourceRef('CronJob', 'someone-else-backup', 'larakube-ticker');
    $fake->with([
        'apiVersion' => 'batch/v1',
        'kind' => 'CronJob',
        'metadata' => ['name' => 'someone-else-backup', 'namespace' => 'larakube-ticker'],
        'spec' => ['schedule' => '0 * * * *', 'suspend' => false],
    ]);

    $this->artisan('tool:pause local --domain=ticker.example.com')->assertExitCode(0);

    expect($fake->object($other)['spec']['suspend'])->toBeFalse()
        ->and(cronJobPauseAnnotateCalls($fake, 'someone-else-backup'))->toBeEmpty();
});

test('tool:pause leaves a CronJob that was already suspended unmarked', function (): void {
    $fake = installCronJobPauseApp($this);
    $ref = new ResourceRef('CronJob', 'ticker-ticker-example-com-tick', 'larakube-ticker');
    $live = $fake->object($ref);
    $live['spec']['suspend'] = true;
    $fake->with($live);

    $this->artisan('tool:pause local --domain=ticker.example.com')->assertExitCode(0);

    expect(cronJobPauseAnnotateCalls($fake, 'ticker-ticker-example-com-tick'))->toBeEmpty();
});

test('tool:resume turns back on a CronJob that pause suspended and clears its marker', function (): void {
    $fake = installCronJobPauseApp($this);
    $ref = new ResourceRef('CronJob', 'ticker-ticker-example-com-tick', 'larakube-ticker');
    $live = $fake->object($ref);
    $live['spec']['suspend'] = true;
    $live['metadata']['annotations'] = ['larakube.app/paused-cronjob' => 'true'];
    $fake->with($live);

    $this->artisan('tool:resume local --domain=ticker.example.com')
        ->expectsOutputToContain('running again')
        ->assertExitCode(0);

    expect($fake->object($ref)['spec']['suspend'])->toBeFalse()
        ->and(cronJobPauseAnnotateCalls($fake, 'ticker-ticker-example-com-tick')[0] ?? [])->toContain('larakube.app/paused-cronjob-');
});

test('tool:resume leaves a CronJob suspended on purpose alone', function (): void {
    $fake = installCronJobPauseApp($this);
    $ref = new ResourceRef('CronJob', 'ticker-ticker-example-com-tick', 'larakube-ticker');
    $live = $fake->object($ref);
    $live['spec']['suspend'] = true;
    $fake->with($live);

    $this->artisan('tool:resume local --domain=ticker.example.com')->assertExitCode(0);

    expect($fake->object($ref)['spec']['suspend'])->toBeTrue()
        ->and(cronJobPauseAnnotateCalls($fake, 'ticker-ticker-example-com-tick'))->toBeEmpty();
});
