<?php

use App\Apps\AppReleaseStore;
use App\Http\Integrations\LaraKubeCloud\LaraKubeCloudConnector;
use App\Http\Integrations\LaraKubeCloud\Requests\LatestRelease;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;

test('downloading the latest app release asks Cloud for the app.yaml format', function (): void {
    $mock = new MockClient([
        LatestRelease::class => MockResponse::make(['message' => 'No published release fits this LaraKube CLI.'], 404),
    ]);
    $connector = (new LaraKubeCloudConnector('https://cloud.example.com'))->withMockClient($mock);

    expect(fn () => (new AppReleaseStore($connector))->download('n8n'))->toThrow(RuntimeException::class);

    $mock->assertSent(fn (LatestRelease $request, $response): bool => $response->getPendingRequest()->query()->get('format') === 'app-yaml'
        && $response->getPendingRequest()->query()->get('engine') === 'default');
});

test('a latest-release request sends no format unless given one, as template clients expect', function (): void {
    $plain = new PendingRequest(new LaraKubeCloudConnector('https://cloud.example.com'), new LatestRelease('outline'));
    $dataApp = new PendingRequest(new LaraKubeCloudConnector('https://cloud.example.com'), new LatestRelease('n8n', format: 'app-yaml'));

    expect($plain->query()->all())->not->toHaveKey('format')
        ->and($dataApp->query()->get('format'))->toBe('app-yaml');
});
