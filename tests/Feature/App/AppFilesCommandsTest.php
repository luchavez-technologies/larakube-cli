<?php

use App\Apps\AppSpecStore;
use App\Services\Kubectl;
use Illuminate\Support\Facades\Http;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeKubectl;
use Tests\Support\FakeToolRegistry;

/** An installed app with a functions folder set, stored on the fake cluster as app:install leaves it. */
function appFilesCommandsInstall(FakeKubectl $fake, int $maxSizeMb = 5): void
{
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
    (new AppSpecStore)->save(Kubectl::forContext('kiri'), 'larakube-stacked', $spec, 'db-example-com', ['inputs' => []]);

    FakeToolRegistry::install([[
        'tool' => 'stacked', 'host' => 'db.example.com', 'instance' => 'db-example-com',
        'namespace' => 'larakube-stacked', 'spec_configmap' => (new AppSpecStore)->configMapName($spec, 'db-example-com'),
    ]]);
    $fake->onExec(fn (array $command): string => $command[0] === 'find' ? "main\t1700000000\nhello\t1700000100\n" : '');
}

function appFilesCommandsZip(TemporaryDirectory $dir): string
{
    $zip = new ZipArchive;
    $zip->open($dir->path('up.zip'), ZipArchive::CREATE);
    $zip->addFromString('hello/index.ts', 'export default () => new Response("hi")');
    $zip->close();

    return $dir->path('up.zip');
}

test('app:files:list reads the stored package and lists folders with their addresses', function (): void {
    $fake = FakeKubectl::install();
    appFilesCommandsInstall($fake);

    $this->artisan('app:files:list production --app=stacked --context=kiri --json')
        ->expectsOutputToContain('"max_size_mb":5,"folders":[{"name":"hello","modified_at":"2023-11-14T22:15:00+00:00","url":"https://db.example.com/functions/v1/hello"}]}')
        ->assertExitCode(0);
});

test('app:files:list explains an app without folder sets or not installed', function (): void {
    FakeKubectl::install();
    FakeToolRegistry::install();

    $this->artisan('app:files:list production --app=ghost --context=kiri --json')
        ->expectsOutputToContain('not installed on this cluster')
        ->assertExitCode(1);
});

test('app:files:push copies a local archive and restarts the app', function (): void {
    $fake = FakeKubectl::install();
    appFilesCommandsInstall($fake);
    $dir = TemporaryDirectory::make();

    $this->artisan('app:files:push production --app=stacked --context=kiri --json --path='.appFilesCommandsZip($dir))
        ->expectsOutputToContain('"folders":[{"name":"hello","url":"https://db.example.com/functions/v1/hello"}]')
        ->assertExitCode(0);

    expect(collect($fake->execs())->firstWhere('command.0', 'sh')['target'])->toBe('deploy/functions-db-example-com');
    $dir->delete();
});

test('app:files:push downloads from Cloud only when the checksum matches', function (): void {
    $fake = FakeKubectl::install();
    appFilesCommandsInstall($fake);
    $dir = TemporaryDirectory::make();
    $bytes = (string) file_get_contents(appFilesCommandsZip($dir));
    Http::fake(['https://cloud.example.com/*' => fn () => Http::response($bytes)]);

    $this->artisan('app:files:push production --app=stacked --context=kiri --json --url=https://cloud.example.com/u/1 --sha256='.str_repeat('0', 64))
        ->expectsOutputToContain('does not match its SHA-256')
        ->assertExitCode(1);
    expect(collect($fake->execs())->where('command.0', 'sh'))->toBeEmpty();

    $this->artisan('app:files:push production --app=stacked --context=kiri --json --url=https://cloud.example.com/u/1 --sha256='.hash('sha256', $bytes))
        ->expectsOutputToContain('"name":"hello"')
        ->assertExitCode(0);
    $dir->delete();
});

test('app:files:push holds downloads to the size limit, and --max-size-mb overrides it', function (): void {
    $fake = FakeKubectl::install();
    appFilesCommandsInstall($fake, maxSizeMb: 1);
    $big = str_repeat('x', 1024 * 1024 + 10);
    Http::fake(['https://cloud.example.com/*' => fn () => Http::response($big)]);

    $this->artisan('app:files:push production --app=stacked --context=kiri --json --url=https://cloud.example.com/u/2 --sha256='.hash('sha256', $big))
        ->expectsOutputToContain('1 MB limit')
        ->assertExitCode(1);

    // A raised limit lets it through to unpacking, where it fails for not being an archive.
    $this->artisan('app:files:push production --app=stacked --context=kiri --json --max-size-mb=2 --url=https://cloud.example.com/u/2 --sha256='.hash('sha256', $big))
        ->expectsOutputToContain('not a zip or tar file')
        ->assertExitCode(1);
});

test('app:files:push refuses plain http links and a missing source', function (): void {
    $fake = FakeKubectl::install();
    appFilesCommandsInstall($fake);

    $this->artisan('app:files:push production --app=stacked --context=kiri --json --url=http://cloud.example.com/u --sha256='.str_repeat('a', 64))
        ->expectsOutputToContain('https link')
        ->assertExitCode(1);
    $this->artisan('app:files:push production --app=stacked --context=kiri --json')
        ->expectsOutputToContain('Pass either --path')
        ->assertExitCode(1);
});

test('app:files:remove deletes an existing folder with --force, and refuses unknown or protected ones', function (): void {
    $fake = FakeKubectl::install();
    appFilesCommandsInstall($fake);

    $this->artisan('app:files:remove production --app=stacked --context=kiri --folder=hello --force --json')
        ->expectsOutputToContain('"removed":"hello"')
        ->assertExitCode(0);
    expect(collect($fake->execs())->firstWhere('command.0', 'rm')['command'])->toBe(['rm', '-rf', '--', '/home/deno/functions/hello']);

    $this->artisan('app:files:remove production --app=stacked --context=kiri --folder=gone --force --json')
        ->expectsOutputToContain("no folder 'gone'")
        ->assertExitCode(1);
    $this->artisan('app:files:remove production --app=stacked --context=kiri --folder=main --force --json')
        ->expectsOutputToContain('managed by the app')
        ->assertExitCode(1);
    $this->artisan('app:files:remove production --app=stacked --context=kiri --folder=hello --json')
        ->expectsOutputToContain('Pass --force')
        ->assertExitCode(1);
});
