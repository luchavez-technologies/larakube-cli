<?php

use App\Enums\ClusterTool;
use App\Services\K8s\ToolFootprint;
use App\Support\Templates\ImageDigestResolver;
use App\Support\Templates\ReleaseManifestBuilder;
use App\Support\Templates\TemplateApp;

test('Plex Commons and every Cluster Tool resolve to a template app, by slug and by folder', function (): void {
    expect(TemplateApp::find('plex')?->folder)->toBe('plex')
        ->and(TemplateApp::find('plex')?->tool)->toBeNull()
        ->and(TemplateApp::forFolder('plex')?->slug)->toBe('plex')
        ->and(TemplateApp::find('windmill')?->tool)->toBe(ClusterTool::WINDMILL)
        ->and(TemplateApp::forFolder('wordpress')?->slug)->toBe('wordpress')
        ->and(TemplateApp::find('nope'))->toBeNull();
});

test('a Plex Commons release pins every engine image and carries the Commons template', function (): void {
    $digests = Mockery::mock(ImageDigestResolver::class);
    $digests->shouldReceive('pin')->andReturnUsing(fn (string $image): string => $image.'@sha256:'.str_repeat('a', 64));

    $built = app(ReleaseManifestBuilder::class)->build(TemplateApp::find('plex'), null, '1.0.0', false, $digests);

    expect($built['manifest']['app'])->toBe('plex')
        ->and($built['manifest']['contract'])->toBe(1)
        ->and(array_keys($built['manifest']['images']))->toContain('postgres', 'mariadb', 'redis', 'seaweedfs')
        ->and($built['manifest']['files'])->toHaveKey('commons.blade.php')
        ->and($built['manifest']['services'])->toBeEmpty();
});

test('Cluster Tool release manifests emit cpu_request and memory_request matching ToolFootprint', function (string $slug): void {
    $digests = Mockery::mock(ImageDigestResolver::class);
    $digests->shouldReceive('pin')->andReturnUsing(fn (string $image): string => $image.'@sha256:'.str_repeat('b', 64));

    $app = TemplateApp::find($slug);
    $built = app(ReleaseManifestBuilder::class)->build($app, null, '1.0.0', false, $digests);
    $measured = app(ToolFootprint::class)->measure($app->tool);

    $services = $built['manifest']['services'];
    $sumCpu = array_sum(array_map(fn (array $s): int => (int) rtrim((string) ($s['cpu_request'] ?? '0m'), 'm'), $services));
    $sumMemMi = array_sum(array_map(fn (array $s): int => (int) rtrim((string) ($s['memory_request'] ?? '0Mi'), 'Mi'), $services));

    expect($services)->not->toBeEmpty()
        ->and($sumCpu)->toBe($measured['cpu_millicores'])
        ->and($sumMemMi)->toBe((int) ceil($measured['memory_bytes'] / 1_048_576));
})->with(['pocketbase', 'windmill', 'supabase']);

test('Cluster Tool release manifests include Cloud-safe install options schema', function (): void {
    $digests = Mockery::mock(ImageDigestResolver::class);
    $digests->shouldReceive('pin')->andReturnUsing(fn (string $image): string => $image.'@sha256:'.str_repeat('c', 64));

    $builder = app(ReleaseManifestBuilder::class);

    $ocis = $builder->build(TemplateApp::find('ocis'), null, '1.0.0', false, $digests)['manifest']['options'] ?? [];
    $ocisKeys = array_column($ocis, 'key');
    expect($ocisKeys)->toContain('db', 'proxied', 'vpnOnly')
        ->and($ocisKeys)->not->toContain('noPlex');

    $supabase = collect($builder->build(TemplateApp::find('supabase'), null, '1.0.0', false, $digests)['manifest']['options'] ?? [])->keyBy('key');
    expect($supabase->get('noRealtime')['savesMemoryMb'] ?? null)->toBe(256)
        ->and($supabase->has('siteUrl'))->toBeFalse();

    $grafana = collect($builder->build(TemplateApp::find('grafana'), null, '1.0.0', false, $digests)['manifest']['options'] ?? [])->keyBy('key');
    expect($grafana->get('noLogs')['savesMemoryMb'] ?? null)->toBe(300)
        ->and($grafana->get('noTraces')['savesMemoryMb'] ?? null)->toBe(450);
});
