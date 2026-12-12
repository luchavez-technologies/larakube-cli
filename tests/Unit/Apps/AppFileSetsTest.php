<?php

use App\Apps\AppFileSets;
use App\Services\Kubectl;
use LaraKube\AppSchema\AppSchema;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeKubectl;

function appFileSetsSpec(string $files = ''): AppSpec
{
    $files = $files !== '' ? $files : <<<'YAML'
files:
  functions:
    component: functions
    path: /home/deno/functions
    max_size_mb: 1
    protected: [main]
    url: https://${host}/functions/v1/${folder}
YAML;

    return AppSpec::fromYaml(<<<YAML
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
manifests:
  - file: manifests/shared.yaml
{$files}
YAML);
}

/** A source folder with the given files (relative path => contents). */
function appFileSetsSource(TemporaryDirectory $dir, array $files): string
{
    foreach ($files as $path => $contents) {
        @mkdir(dirname($dir->path("src/{$path}")), 0777, true);
        file_put_contents($dir->path("src/{$path}"), $contents);
    }

    return $dir->path('src');
}

/** @return list<string> The paths inside a tar given as bytes. */
function appFileSetsTarEntries(string $bytes, TemporaryDirectory $dir): array
{
    file_put_contents($dir->path('check.tar'), $bytes);
    $entries = [];
    foreach (new RecursiveIteratorIterator(new PharData($dir->path('check.tar')), RecursiveIteratorIterator::SELF_FIRST) as $entry) {
        $entries[] = substr($entry->getPathname(), strlen('phar://'.realpath($dir->path('check.tar')).'/'));
    }
    sort($entries);

    return $entries;
}

test('a set resolves its defaults, and the only set needs no name', function (): void {
    $set = AppFileSets::set(appFileSetsSpec(), null);

    expect($set)->toMatchArray(['name' => 'functions', 'component' => 'functions', 'container' => 'functions', 'path' => '/home/deno/functions', 'restart' => 'functions', 'max_size_mb' => 1, 'protected' => ['main']])
        ->and(AppFileSets::url($set['url'], 'db.example.com', 'hello'))->toBe('https://db.example.com/functions/v1/hello')
        ->and(AppFileSets::url($set['url'], 'db.example.com', '_shared'))->toBeNull()
        ->and(fn () => AppFileSets::set(appFileSetsSpec(), 'nope'))->toThrow(InvalidArgumentException::class, "no folder set 'nope'")
        ->and(fn () => AppFileSets::set(appFileSetsSpec('files: {}'), null))->toThrow(InvalidArgumentException::class, 'no folders you can manage');
});

test('list reads the folders on the volume, leaving out protected ones', function (): void {
    $fake = FakeKubectl::install()->onExec(fn (array $command): string => "main\t1700000000.5\nhello\t1700000100.2\n_shared\t1700000200\n");

    $folders = (new AppFileSets)->list(Kubectl::forContext('kiri'), 'larakube-stacked', appFileSetsSpec(), 'db-example-com', AppFileSets::set(appFileSetsSpec(), null));

    expect($folders)->toBe(['_shared' => 1700000200, 'hello' => 1700000100])
        ->and($fake->execs()[0]['target'])->toBe('deploy/functions-db-example-com')
        ->and($fake->execs()[0]['command'])->toContain('/home/deno/functions');
});

test('push replaces each folder whole from a local folder, then restarts the component', function (): void {
    $fake = FakeKubectl::install();
    $dir = TemporaryDirectory::make();
    $source = appFileSetsSource($dir, ['hello/index.ts' => 'export {}', 'hello/lib/util.ts' => '1', 'bye/index.ts' => '2', 'hello/.DS_Store' => 'x']);

    $pushed = (new AppFileSets)->push(Kubectl::forContext('kiri'), 'larakube-stacked', appFileSetsSpec(), 'db-example-com', AppFileSets::set(appFileSetsSpec(), null), $source);

    $exec = $fake->execs()[0];
    expect($pushed)->toBe(['bye', 'hello'])
        ->and($exec['target'])->toBe('deploy/functions-db-example-com')
        ->and($exec['command'][2])->toBe("cd '/home/deno/functions' && rm -rf -- 'bye' 'hello' && tar -xf -")
        ->and(appFileSetsTarEntries((string) $exec['stdin'], $dir))->toBe(['bye', 'bye/index.ts', 'hello', 'hello/index.ts', 'hello/lib', 'hello/lib/util.ts'])
        ->and(collect($fake->calls())->contains(fn (array $a): bool => $a[0] === 'rollout' && $a[1] === 'restart' && $a[2] === 'deployment/functions-db-example-com'))->toBeTrue();
    $dir->delete();
});

test('push takes a zip archive and can push only some folders', function (): void {
    $fake = FakeKubectl::install();
    $dir = TemporaryDirectory::make();
    $zip = new ZipArchive;
    $zip->open($dir->path('up.zip'), ZipArchive::CREATE);
    $zip->addFromString('hello/index.ts', 'a');
    $zip->addFromString('other/index.ts', 'b');
    $zip->close();

    $pushed = (new AppFileSets)->push(Kubectl::forContext('kiri'), 'larakube-stacked', appFileSetsSpec(), 'db-example-com', AppFileSets::set(appFileSetsSpec(), null), $dir->path('up.zip'), ['hello']);

    expect($pushed)->toBe(['hello'])
        ->and(appFileSetsTarEntries((string) $fake->execs()[0]['stdin'], $dir))->toBe(['hello', 'hello/index.ts']);
    $dir->delete();
});

test('push refuses unsafe or oversized sources without touching the app', function (Closure $make, string $error): void {
    $fake = FakeKubectl::install();
    $dir = TemporaryDirectory::make();
    $source = $make($dir);

    expect(fn () => (new AppFileSets)->push(Kubectl::forContext('kiri'), 'larakube-stacked', appFileSetsSpec(), 'db-example-com', AppFileSets::set(appFileSetsSpec(), null), $source))
        ->toThrow(InvalidArgumentException::class, $error)
        ->and($fake->execs())->toBeEmpty();
    $dir->delete();
})->with([
    'a path outside the folder' => [function (TemporaryDirectory $d): string {
        $zip = new ZipArchive;
        $zip->open($d->path('bad.zip'), ZipArchive::CREATE);
        $zip->addFromString('../escape.ts', 'x');
        $zip->close();

        return $d->path('bad.zip');
    }, 'outside its folder'],
    'a link in a zip' => [function (TemporaryDirectory $d): string {
        $zip = new ZipArchive;
        $zip->open($d->path('link.zip'), ZipArchive::CREATE);
        $zip->addFromString('hello/secret', '/etc/passwd');
        $zip->setExternalAttributesName('hello/secret', ZipArchive::OPSYS_UNIX, (0120777 << 16));
        $zip->close();

        return $d->path('link.zip');
    }, 'holds a link'],
    'a link in a local folder' => [function (TemporaryDirectory $d): string {
        $source = appFileSetsSource($d, ['hello/index.ts' => 'a']);
        symlink('/etc/hosts', "{$source}/hello/hosts");

        return $source;
    }, 'is a link'],
    'over the size limit' => [fn (TemporaryDirectory $d): string => appFileSetsSource($d, ['big/blob.bin' => str_repeat('x', 1024 * 1024 + 1)]), '1 MB limit'],
    'a protected folder' => [fn (TemporaryDirectory $d): string => appFileSetsSource($d, ['main/index.ts' => 'a']), 'managed by the app'],
    'a bad folder name' => [fn (TemporaryDirectory $d): string => appFileSetsSource($d, ['has space/index.ts' => 'a']), 'not a valid folder name'],
    'no folders' => [fn (TemporaryDirectory $d): string => appFileSetsSource($d, ['loose.ts' => 'a']), 'no folders to push'],
]);

test('remove deletes one folder and restarts; protected and odd names are refused', function (): void {
    $fake = FakeKubectl::install();
    $set = AppFileSets::set(appFileSetsSpec(), null);
    $files = new AppFileSets;

    $files->remove(Kubectl::forContext('kiri'), 'larakube-stacked', appFileSetsSpec(), 'db-example-com', $set, 'hello');

    expect($fake->execs()[0]['command'])->toBe(['rm', '-rf', '--', '/home/deno/functions/hello'])
        ->and(fn () => $files->remove(Kubectl::forContext('kiri'), 'larakube-stacked', appFileSetsSpec(), 'db-example-com', $set, 'main'))->toThrow(InvalidArgumentException::class, 'managed by the app')
        ->and(fn () => $files->remove(Kubectl::forContext('kiri'), 'larakube-stacked', appFileSetsSpec(), 'db-example-com', $set, '../etc'))->toThrow(InvalidArgumentException::class, 'not a valid folder name');
});

test('app:validate checks folder sets', function (string $files, string $error): void {
    $errors = (new AppSchema)->validate(appFileSetsSpec($files), requireDigests: false)->errors;

    expect(implode("\n", $errors))->toContain($error);
})->with([
    'unknown component' => ["files:\n  f:\n    component: ghost\n    path: /data", "component 'ghost' is not one of the app's components"],
    'relative path' => ["files:\n  f:\n    component: functions\n    path: data", 'needs an absolute path'],
    'root path' => ["files:\n  f:\n    component: functions\n    path: /", 'needs an absolute path'],
    'bad size' => ["files:\n  f:\n    component: functions\n    path: /data\n    max_size_mb: 0", 'max_size_mb must be'],
    'url without folder' => ["files:\n  f:\n    component: functions\n    path: /data\n    url: https://x", 'url must be an https address'],
]);

test('the Supabase-style folder set passes app:validate', function (): void {
    expect((new AppSchema)->validate(appFileSetsSpec(), requireDigests: false)->errors)
        ->not->toContain(fn ($e) => str_contains($e, 'Folder set'));
});

test('push takes a gzipped tar whatever its file name', function (): void {
    $fake = FakeKubectl::install();
    $dir = TemporaryDirectory::make();
    $tar = new PharData($dir->path('build.tar'));
    $tar->addFromString('hello/index.ts', 'a');
    $tar->compress(Phar::GZ);
    rename($dir->path('build.tar.gz'), $dir->path('upload.bin'));

    $pushed = (new AppFileSets)->push(Kubectl::forContext('kiri'), 'larakube-stacked', appFileSetsSpec(), 'db-example-com', AppFileSets::set(appFileSetsSpec(), null), $dir->path('upload.bin'));

    expect($pushed)->toBe(['hello'])
        ->and(appFileSetsTarEntries((string) $fake->execs()[0]['stdin'], $dir))->toBe(['hello', 'hello/index.ts']);
    $dir->delete();
});
