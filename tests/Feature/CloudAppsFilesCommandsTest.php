<?php

use App\Apps\AppSpecStore;
use App\Http\Integrations\CloudUpload\Requests\DownloadUploadRequest;
use App\Services\Kubectl;
use Illuminate\Support\Facades\Artisan;
use LaraKube\AppSchema\AppSpec;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeKubectl;
use Tests\Support\FakeToolRegistry;

/**
 * An installed app with a functions folder set in a rented space, and the kubeconfig LaraKube Cloud
 * hands over.
 *
 * @return array{0: FakeKubectl, 1: TemporaryDirectory, 2: string}
 */
function cloudAppsFilesInstall(int $maxSizeMb = 5): array
{
    $fake = FakeKubectl::install();
    $spec = AppSpec::fromYaml(<<<YAML
schema: 1
name: Stacked
slug: stacked
version: 1.0.0
category: devops
description: Folder sets test app
images:
  app:
    repository: example/stacked
    tag: 1.0.0
components:
  - name: studio
  - name: functions
manifests: []
files:
  functions:
    component: functions
    path: /home/deno/functions
    max_size_mb: {$maxSizeMb}
    protected: [main]
    url: https://\${host}/functions/v1/\${folder}
YAML);
    (new AppSpecStore)->save(Kubectl::forContext('larakube-cloud-installer'), 'larakube-guest-abcd', $spec, 'db-example-com', ['inputs' => []]);

    FakeToolRegistry::install([[
        'tool' => 'stacked', 'host' => 'db.example.com', 'instance' => 'db-example-com',
        'namespace' => 'larakube-guest-abcd', 'spec_configmap' => (new AppSpecStore)->configMapName($spec, 'db-example-com'),
    ]]);
    $fake->onExec(fn (array $command): string => $command[0] === 'find' ? "main\t1700000000\nhello\t1700000100\n" : '');

    $directory = TemporaryDirectory::make();
    file_put_contents($kubeconfig = $directory->path('installer.kubeconfig'), "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");

    return [$fake, $directory, $kubeconfig];
}

/**
 * @param  array<string, mixed>  $options
 * @return array<string, mixed>
 */
function cloudAppsFiles(string $verb, string $kubeconfig, array $options = []): array
{
    $exit = Artisan::call("cloud:apps:files:{$verb}", ['--kubeconfig' => $kubeconfig, '--app' => 'stacked', '--domain' => 'db.example.com', '--json' => true, ...$options]);
    $lines = preg_split('/\R/', trim(Artisan::output())) ?: [];

    return ['exit' => $exit, ...(array) json_decode((string) end($lines), true)];
}

/** @return array{0: string, 1: string} the upload file LaraKube Cloud writes, and the archive's bytes */
function cloudAppsFilesUpload(TemporaryDirectory $directory, ?string $sha256 = null): array
{
    $zip = new ZipArchive;
    $zip->open($directory->path('up.zip'), ZipArchive::CREATE);
    $zip->addFromString('hello/index.ts', 'export default () => new Response("hi")');
    $zip->close();
    $bytes = (string) file_get_contents($directory->path('up.zip'));

    file_put_contents($file = $directory->path('upload.json'), json_encode([
        'url' => 'http://web.cloud.svc.cluster.local/internal/operations/01abc/upload',
        'token' => 'one-job-token',
        'sha256' => $sha256 ?? hash('sha256', $bytes),
    ]));

    return [$file, $bytes];
}

test('cloud:apps:files:list lists the folders with their addresses and the size limit', function (): void {
    [, $directory, $kubeconfig] = cloudAppsFilesInstall();

    expect(cloudAppsFiles('list', $kubeconfig, ['--guest' => 'abcd']))->toMatchArray([
        'exit' => 0, 'success' => true, 'host' => 'db.example.com', 'set' => 'functions', 'max_size_mb' => 5, 'error' => null,
        'folders' => [['name' => 'hello', 'modified_at' => '2023-11-14T22:15:00+00:00', 'url' => 'https://db.example.com/functions/v1/hello']],
    ]);
    $directory->delete();
});

test('a renter\'s request never reaches an app outside the renter\'s space', function (): void {
    [$fake, $directory, $kubeconfig] = cloudAppsFilesInstall();

    $result = cloudAppsFiles('remove', $kubeconfig, ['--guest' => 'wxyz', '--folder' => 'hello']);

    expect($result)->toMatchArray(['exit' => 1, 'success' => false, 'removed' => null])
        ->and($result['error'])->toContain('not in this rented space')
        ->and(collect($fake->execs())->where('command.0', 'rm'))->toBeEmpty();
    $directory->delete();
});

test('cloud:apps:files:push fetches the archive from LaraKube Cloud with the job\'s token and copies it in', function (): void {
    [$fake, $directory, $kubeconfig] = cloudAppsFilesInstall();
    [$upload, $bytes] = cloudAppsFilesUpload($directory);
    $mock = MockClient::global([DownloadUploadRequest::class => MockResponse::make($bytes)]);

    expect(cloudAppsFiles('push', $kubeconfig, ['--upload-file' => $upload]))->toMatchArray([
        'exit' => 0, 'success' => true, 'set' => 'functions', 'error' => null,
        'folders' => [['name' => 'hello', 'url' => 'https://db.example.com/functions/v1/hello']],
    ]);

    $sent = $mock->getLastPendingRequest();
    expect($sent?->getUrl())->toBe('http://web.cloud.svc.cluster.local/internal/operations/01abc/upload')
        ->and($sent?->headers()->get('X-Upload-Token'))->toBe('one-job-token')
        ->and(collect($fake->execs())->firstWhere('command.0', 'sh')['target'])->toBe('deploy/functions-db-example-com');
    MockClient::destroyGlobal();
    $directory->delete();
});

test('cloud:apps:files:push changes nothing when the archive is not the one uploaded, is too large, or can\'t be fetched', function (): void {
    [$fake, $directory, $kubeconfig] = cloudAppsFilesInstall(maxSizeMb: 1);

    [$upload, $bytes] = cloudAppsFilesUpload($directory, sha256: str_repeat('0', 64));
    MockClient::global([DownloadUploadRequest::class => MockResponse::make($bytes)]);
    expect(cloudAppsFiles('push', $kubeconfig, ['--upload-file' => $upload])['error'])->toContain('does not match its SHA-256');
    MockClient::destroyGlobal();

    [$upload] = cloudAppsFilesUpload($directory);
    MockClient::global([DownloadUploadRequest::class => MockResponse::make(str_repeat('x', 1024 * 1024 + 10))]);
    expect(cloudAppsFiles('push', $kubeconfig, ['--upload-file' => $upload])['error'])->toContain('1 MB limit');
    MockClient::destroyGlobal();

    MockClient::global([DownloadUploadRequest::class => MockResponse::make('gone', 404)]);
    expect(cloudAppsFiles('push', $kubeconfig, ['--upload-file' => $upload])['error'])->toContain('HTTP 404');
    MockClient::destroyGlobal();

    expect(cloudAppsFiles('push', $kubeconfig)['error'])->toContain('--upload-file')
        ->and(collect($fake->execs())->where('command.0', 'sh'))->toBeEmpty();
    $directory->delete();
});

test('cloud:apps:files:remove deletes a folder that is there, and refuses unknown or protected ones', function (): void {
    [$fake, $directory, $kubeconfig] = cloudAppsFilesInstall();

    expect(cloudAppsFiles('remove', $kubeconfig, ['--folder' => 'hello']))->toMatchArray(['exit' => 0, 'success' => true, 'removed' => 'hello'])
        ->and(collect($fake->execs())->firstWhere('command.0', 'rm')['command'])->toBe(['rm', '-rf', '--', '/home/deno/functions/hello'])
        ->and(cloudAppsFiles('remove', $kubeconfig, ['--folder' => 'gone'])['error'])->toContain("no folder 'gone'")
        ->and(cloudAppsFiles('remove', $kubeconfig, ['--folder' => 'main'])['error'])->toContain('managed by the app')
        ->and(cloudAppsFiles('remove', $kubeconfig)['error'])->toContain('--folder');
    $directory->delete();
});
