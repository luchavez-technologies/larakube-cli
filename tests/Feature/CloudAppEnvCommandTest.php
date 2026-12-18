<?php

use Illuminate\Support\Facades\Artisan;
use Spatie\TemporaryDirectory\TemporaryDirectory;

/** @return array<string, mixed> */
function runCloudAppEnv(?string $envExample, bool $withBlueprint = true): array
{
    $folder = TemporaryDirectory::make()->deleteWhenDestroyed();
    $blueprint = [
        'name' => 'guest-book',
        'framework' => 'laravel-rust',
        'database' => 'postgres',
        'cacheDriver' => 'redis',
        'objectStorage' => 'seaweedfs',
        'environments' => ['local' => [], 'publish' => ['registry' => ['provider' => 'ghcr', 'image' => 'acme/guest-book']]],
    ];
    $files = ($withBlueprint ? ['.larakube.json' => json_encode($blueprint, JSON_THROW_ON_ERROR)] : []) + ($envExample === null ? [] : ['.env.example' => $envExample]);
    file_put_contents($folder->path('repo.json'), json_encode(['name' => 'acme/guest-book', 'framework' => 'laravel-rust', 'files' => $files], JSON_THROW_ON_ERROR));

    $exit = Artisan::call('cloud:app:env', ['--repo-file' => $folder->path('repo.json'), '--json' => true]);
    $lines = array_filter(explode("\n", trim(Artisan::output())));
    $result = json_decode((string) end($lines), true, flags: JSON_THROW_ON_ERROR);
    expect($exit)->toBe($result['success'] ? 0 : 1);

    return $result;
}

it('leaves the keys the package sets itself out of the publisher\'s choices', function (): void {
    $result = runCloudAppEnv(implode("\n", [
        'APP_NAME="Guest Book"',
        'APP_KEY=',
        'APP_URL=http://localhost',
        'APP_DEBUG=true',
        'DATABASE_URL=postgres://localhost/guests',
        'REDIS_URL=redis://127.0.0.1',
        'MAIL_PASSWORD=',
        'GUESTBOOK_TITLE="Sign here"',
        'GUESTBOOK_API_TOKEN=changeme',
        'GUESTBOOK_FOOTER=',
        'LOG_CHANNEL=stack',
    ]));

    expect($result['success'])->toBeTrue();
    $keys = collect($result['keys'])->keyBy('key');

    foreach (['APP_NAME', 'APP_KEY', 'APP_URL', 'APP_DEBUG', 'DATABASE_URL', 'REDIS_URL', 'MAIL_PASSWORD'] as $key) {
        expect($keys[$key]['set_by_larakube'])->toBeTrue("{$key} is set by the package")
            ->and($keys[$key]['by_default'])->toBeNull();
    }
    expect($keys['GUESTBOOK_TITLE'])->toMatchArray(['set_by_larakube' => false, 'by_default' => 'fixed', 'secret' => false])
        ->and($keys['GUESTBOOK_API_TOKEN'])->toMatchArray(['set_by_larakube' => false, 'by_default' => 'skip', 'secret' => true])
        ->and($keys['GUESTBOOK_FOOTER'])->toMatchArray(['set_by_larakube' => false, 'by_default' => 'skip', 'secret' => false, 'suggested' => null])
        ->and($keys['LOG_CHANNEL'])->toMatchArray(['set_by_larakube' => false, 'by_default' => 'fixed', 'suggested' => 'stderr']);
});

it('answers with no keys when the version has no .env.example', function (): void {
    expect(runCloudAppEnv(null))->toMatchArray(['success' => true, 'keys' => []]);
});

it('refuses a version without a blueprint', function (): void {
    $result = runCloudAppEnv('APP_NAME=x', withBlueprint: false);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain('.larakube.json');
});
