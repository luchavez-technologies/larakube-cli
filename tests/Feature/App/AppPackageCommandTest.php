<?php

use App\Commands\App\AppPackageCommand;
use Illuminate\Support\Facades\Artisan;
use LaraKube\AppSchema\AppSchema;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Yaml\Yaml;

/**
 * Runs app:package inside a made-up repo checkout.
 *
 * @param  array<string, mixed>  $options
 * @param  array<string, mixed>|null  $listing  null leaves the listing file out
 * @return array{result: array<string, mixed>, output: string, repo: TemporaryDirectory}
 */
function runCheckoutPackage(array $options = [], ?array $listing = [], bool $blueprint = true): array
{
    $repo = TemporaryDirectory::make()->deleteWhenDestroyed();
    $output = $repo->path('package');
    if ($blueprint) {
        file_put_contents($repo->path('.larakube.json'), json_encode([
            'name' => 'guest-book',
            'framework' => 'laravel-rust',
            'features' => ['queues'],
            'database' => 'postgres',
            'cacheDriver' => 'redis',
            'queueDriver' => 'redis',
            'environments' => ['local' => [], 'publish' => ['registry' => ['provider' => 'ghcr', 'image' => 'acme/guest-book']]],
        ], JSON_THROW_ON_ERROR));
    }
    file_put_contents($repo->path('.env.example'), "APP_NAME=GuestBook\n");
    if ($listing !== null) {
        @mkdir($repo->path('.larakube'));
        file_put_contents($repo->path(AppPackageCommand::LISTING_FILE), json_encode([
            'slug' => 'acme-guest-book',
            'name' => 'Guest Book',
            'description' => 'Visitors sign a guest book.',
            'category' => 'tools',
            'prefix' => 'guests',
            ...$listing,
        ], JSON_THROW_ON_ERROR));
    }

    $back = (string) getcwd();
    chdir($repo->path());
    try {
        $exit = Artisan::call('app:package', [
            '--repository' => 'ghcr.io/acme/guest-book',
            '--tag' => 'v1.2.0',
            '--output' => $output,
            '--json' => true,
            ...$options,
        ]);
    } finally {
        chdir($back);
    }

    $lines = array_filter(explode("\n", trim(Artisan::output())));
    $result = json_decode((string) end($lines), true, flags: JSON_THROW_ON_ERROR);
    expect($exit)->toBe($result['success'] ? 0 : 1);

    return ['result' => $result, 'output' => $output, 'repo' => $repo];
}

it('packages the checkout with the image digest, ready for app:update', function (): void {
    $digest = 'sha256:'.str_repeat('ab', 32);
    $run = runCheckoutPackage(['--digest' => $digest]);

    expect($run['result']['error'])->toBeNull()
        ->and($run['result']['files'])->toBe(['app.yaml', 'manifests/app.yaml']);

    $app = Yaml::parseFile($run['output'].'/app.yaml');
    expect($app['images']['app'])->toBe(['repository' => 'ghcr.io/acme/guest-book', 'tag' => 'v1.2.0', 'digest' => $digest])
        ->and($app['version'])->toBe('1.2.0')
        ->and($run['output'].'/manifests/app.yaml')->toBeFile()
        ->and((new AppSchema)->validate(AppSpec::fromDirectory($run['output']), requireDigests: true)->errors)->toBeEmpty();
});

it('leaves the digest out when none is given', function (): void {
    $run = runCheckoutPackage();

    expect(Yaml::parseFile($run['output'].'/app.yaml')['images']['app'])->toBe(['repository' => 'ghcr.io/acme/guest-book', 'tag' => 'v1.2.0']);
});

it('refuses a digest that is not a sha256', function (): void {
    $run = runCheckoutPackage(['--digest' => 'latest']);

    expect($run['result']['success'])->toBeFalse()
        ->and($run['result']['error'])->toContain('digest');
});

it('says what is missing: the blueprint, the listing or the output folder', function (): void {
    expect(runCheckoutPackage(blueprint: false)['result']['error'])->toContain('.larakube.json')
        ->and(runCheckoutPackage(listing: null)['result']['error'])->toContain('no listing')
        ->and(runCheckoutPackage(['--output' => ''])['result']['error'])->toContain('--output');
});
