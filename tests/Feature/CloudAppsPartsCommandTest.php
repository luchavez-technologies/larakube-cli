<?php

use Illuminate\Support\Facades\Artisan;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Tests\Support\FakeKubectl;
use Tests\Support\FakeToolRegistry;

/**
 * @param  array<string, mixed>  $options
 * @return array<string, mixed>
 */
function cloudAppsParts(array $options = []): array
{
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    file_put_contents($kubeconfig = $directory->path('installer.kubeconfig'), "apiVersion: v1\nkind: Config\ncurrent-context: larakube-cloud-installer\n");

    $fake = FakeKubectl::install();
    FakeToolRegistry::install([['tool' => 'james-blog', 'instance' => 'blog-example-com', 'host' => 'blog.example.com', 'namespace' => 'larakube-guest-abcd']]);
    $fake->with([
        'apiVersion' => 'apps/v1', 'kind' => 'Deployment',
        'metadata' => ['name' => 'james-blog-blog-example-com', 'namespace' => 'larakube-guest-abcd'],
        'spec' => [
            'replicas' => 1,
            'selector' => ['matchLabels' => ['luchtech.dev/tool' => 'james-blog', 'luchtech.dev/instance' => 'blog-example-com']],
            'template' => ['spec' => ['containers' => [['name' => 'app'], ['name' => 'sidecar']]]],
        ],
    ]);

    $exit = Artisan::call('cloud:apps:parts', ['--kubeconfig' => $kubeconfig, '--domain' => 'blog.example.com', '--json' => true, ...$options]);
    $lines = preg_split('/\R/', trim(Artisan::output())) ?: [];

    return ['exit' => $exit, ...(array) json_decode((string) end($lines), true)];
}

test('cloud:apps:parts says where each part of an app runs', function (): void {
    expect(cloudAppsParts(['--guest' => 'abcd']))->toMatchArray([
        'exit' => 0,
        'success' => true,
        'host' => 'blog.example.com',
        'namespace' => 'larakube-guest-abcd',
        'parts' => [[
            'name' => 'web',
            'selector' => ['luchtech.dev/tool' => 'james-blog', 'luchtech.dev/instance' => 'blog-example-com'],
            'container' => 'app',
        ]],
        'error' => null,
    ]);
});

test('cloud:apps:parts tells a renter nothing about an app outside the renter\'s space', function (): void {
    $result = cloudAppsParts(['--guest' => 'wxyz']);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain('not in this rented space')
        ->and($result['parts'])->toBe([])
        ->and($result['namespace'])->toBeNull();
});
