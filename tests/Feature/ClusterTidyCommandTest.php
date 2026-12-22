<?php

/**
 * cluster:tidy (read-only report) and cluster:tidy:apply (removal): which namespaces count as
 * empty, which are kept, and that removal checks every kind again before deleting.
 */

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Laravel\Prompts\Prompt;

beforeEach(fn () => Prompt::interactive(false));

function clusterTidyFakes(string $recheck = ''): array
{
    $old = now()->subDays(3)->toIso8601ZuluString();
    $fresh = now()->subHour()->toIso8601ZuluString();

    $namespaces = implode("\n", [
        'default Active', 'kube-system Active', 'larakube-access Active', 'shop-production Active',
        'gone-production Active', 'settings-left Active', 'has-data Active', 'leaving Terminating',
    ]);

    $objects = implode("\n", [
        "Deployment shop-production web <none> <none> <none> <none> {$old}",
        "Pod shop-production web-1 <none> Running <none> ReplicaSet {$old}",
        "ConfigMap gone-production kube-root-ca.crt <none> <none> <none> <none> {$old}",
        "ServiceAccount gone-production default <none> <none> <none> <none> {$old}",
        "RoleBinding gone-production larakube-user-sam <none> <none> <none> <none> {$old}",
        "Secret settings-left database-login Opaque <none> <none> <none> {$old}",
        "PersistentVolumeClaim has-data storage <none> Bound <none> <none> {$old}",
        "Pod larakube-shared n8n-old <none> Succeeded <none> ReplicaSet {$old}",
        "Pod larakube-shared runner-old <none> Failed Evicted ReplicaSet {$old}",
        "Pod larakube-shared n8n-new <none> Succeeded <none> ReplicaSet {$fresh}",
        "Pod larakube-shared backup-123 <none> Succeeded <none> Job {$old}",
        "Pod default debugger <none> Succeeded <none> <none> {$old}",
    ]);

    return [
        '*get namespaces*' => Process::result(output: $namespaces),
        '*get pods,deployments*' => Process::result(output: $objects),
        '*api-resources*' => Process::result(output: "pods\nsecrets\nevents\nrolebindings.rbac.authorization.k8s.io\nexternalsecrets.external-secrets.io\npods.metrics.k8s.io"),
        '*-n gone-production*' => Process::result(output: $recheck),
        '*delete*' => Process::result(output: 'deleted'),
    ];
}

test('the report lists empty, idle and data namespaces and only stale finished pods', function (): void {
    Process::fake(clusterTidyFakes());

    expect(Artisan::call('cluster:tidy', ['--context' => 'test-ctx', '--json' => true]))->toBe(0);

    $output = Artisan::output();
    $report = json_decode(substr($output, strpos($output, '{')), true);

    expect(array_column($report['namespaces'], 'state', 'name'))->toBe([
        'gone-production' => 'empty',
        'settings-left' => 'idle',
        'has-data' => 'data',
    ])
        ->and($report['namespaces'][0]['contents'])->toBe(['RoleBinding/larakube-user-sam'])
        ->and(array_column($report['pods'], 'name'))->toBe(['n8n-old', 'runner-old', 'debugger']);

    Process::assertNotRan(fn ($process) => str_contains(implode(' ', (array) $process->command), 'delete'));
});

test('apply removes only the empty namespace and the stale pods', function (): void {
    Process::fake(clusterTidyFakes(recheck: "RoleBinding larakube-user-sam <none> <none>\nConfigMap kube-root-ca.crt <none> <none>"));

    $this->artisan('cluster:tidy:apply', ['--context' => 'test-ctx', '--force' => true])->assertExitCode(0);

    Process::assertRan(fn ($process) => str_contains(implode(' ', (array) $process->command), 'delete namespace gone-production'));
    Process::assertNotRan(fn ($process) => preg_match('/delete namespace (settings-left|has-data|shop-production|default)/', implode(' ', (array) $process->command)) === 1);
    Process::assertRan(fn ($process) => str_contains(implode(' ', (array) $process->command), 'pod/n8n-old') && str_contains(implode(' ', (array) $process->command), 'pod/runner-old'));
    Process::assertNotRan(fn ($process) => str_contains(implode(' ', (array) $process->command), 'pod/n8n-new') || str_contains(implode(' ', (array) $process->command), 'pod/backup-123'));
});

test('apply keeps a namespace whose full check finds anything the report did not', function (): void {
    Process::fake(clusterTidyFakes(recheck: 'ExternalSecret app-env <none> <none>'));

    $this->artisan('cluster:tidy:apply', ['--context' => 'test-ctx', '--force' => true])
        ->expectsOutputToContain('Kept gone-production: holds ExternalSecret/app-env')
        ->assertExitCode(0);

    Process::assertNotRan(fn ($process) => str_contains(implode(' ', (array) $process->command), 'delete namespace'));
});

test('apply removes nothing without --force when it cannot ask', function (): void {
    Process::fake(clusterTidyFakes());

    $this->artisan('cluster:tidy:apply', ['--context' => 'test-ctx'])
        ->expectsOutputToContain('Nothing removed')
        ->assertExitCode(0);

    Process::assertNotRan(fn ($process) => str_contains(implode(' ', (array) $process->command), 'delete'));
});

test('the Cloud verbs need a kubeconfig and run the tidy commands against it as JSON', function (): void {
    expect(Artisan::call('cloud:cluster:tidy', ['--kubeconfig' => '/nope']))->toBe(1)
        ->and(Artisan::output())->toContain('A kubeconfig for the cluster is required');

    $kubeconfig = Spatie\TemporaryDirectory\TemporaryDirectory::make()->deleteWhenDestroyed();
    $path = $kubeconfig->path('read.kubeconfig');
    file_put_contents($path, "apiVersion: v1\nkind: Config\ncurrent-context: cloud\n");

    Process::fake([
        '*current-context*' => Process::result(output: 'cloud'),
        '*--flatten*' => Process::result(output: "apiVersion: v1\nkind: Config\n"),
        ...clusterTidyFakes(recheck: 'RoleBinding larakube-user-sam <none> <none>'),
    ]);

    $output = new Symfony\Component\Console\Output\BufferedOutput;
    expect(Artisan::call('cloud:cluster:tidy:apply', ['--kubeconfig' => $path], $output))->toBe(0)
        ->and(substr_count(trim($fetched = $output->fetch()), "\n"))->toBe(0)
        ->and(json_decode($fetched, true)['removed_namespaces'] ?? null)->toBe(['gone-production']);

    Process::assertRan(fn ($process) => str_contains(implode(' ', (array) $process->command), 'delete namespace gone-production'));
});
