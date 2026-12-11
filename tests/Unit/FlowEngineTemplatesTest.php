<?php

use App\Enums\ClusterTool;
use App\Tools\Windmill;

test('the Windmill Flow engine names its resources per instance through ToolInstance', function (): void {
    $windmill = App\Data\ToolInstance::forHost(ClusterTool::WINDMILL, 'jobs.example.com', 'windmill');

    expect($windmill->deployment())->toBe('windmill-jobs-example-com')
        ->and($windmill->database())->toBe('windmill_jobs_example_com')
        ->and($windmill->vpnMiddleware()?->name)->toBe('windmill-vpn-only-jobs-example-com');
});

test('Flow templates take every image from the engine class, never a literal tag', function (string $template): void {
    $source = (string) file_get_contents(base_path("resources/views/k8s/{$template}/shared.blade.php"));

    preg_match_all('/^\s*image:\s*(.+)$/m', $source, $m);

    expect($m[1])->not->toBeEmpty()
        ->and(array_filter($m[1], fn (string $image) => ! str_starts_with(trim($image), '{{ $tool->image(')))->toBeEmpty();
})->with(['windmill']);

test('every Flow engine pins every image it declares to an explicit version', function (): void {
    foreach (['windmill' => new Windmill] as $engineName => $tool) {
        foreach ($tool->images() as $key => $image) {
            expect($image)->toMatch('/:[0-9][^:\/]*$/', "{$engineName}.{$key} is not pinned to a version");
        }
    }
});
