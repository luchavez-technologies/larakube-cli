<?php

use App\Apps\AppReleaseStore;
use App\Apps\InputsParser;
use App\Http\Integrations\LaraKubeCloud\LaraKubeCloudConnector;
use App\Http\Integrations\LaraKubeCloud\Requests\LatestRelease;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

function resolveSpecLatestStore(MockClient $mock): AppReleaseStore
{
    return new AppReleaseStore((new LaraKubeCloudConnector('https://cloud.example.com'))->withMockClient($mock));
}

test('without a release named, Cloud is asked for the latest before the cached copy is used', function (): void {
    $cached = home_path('.larakube/apps/widget/latest');
    mkdir($cached, 0755, true);
    file_put_contents("{$cached}/app.yaml", "schema: 1\nname: Widget\nslug: widget\nversion: 1.0.0\n");
    $mock = new MockClient([LatestRelease::class => MockResponse::make(['message' => 'Cloud is down.'], 503)]);

    $spec = InputsParser::resolveSpec(null, 'widget', null, resolveSpecLatestStore($mock));

    // Cloud couldn't answer, so the last release fetched still installs: the LaraKube CLI works without Cloud.
    expect($spec->version)->toBe('1.0.0');
    $mock->assertSent(LatestRelease::class);
});

test('without a release named and nothing cached, a Cloud failure is reported', function (): void {
    $mock = new MockClient([LatestRelease::class => MockResponse::make(['message' => 'Cloud is down.'], 503)]);

    expect(fn () => InputsParser::resolveSpec(null, 'widget', null, resolveSpecLatestStore($mock)))
        ->toThrow(InvalidArgumentException::class, "No cached release found for 'widget'");
});

test('a release named and already cached is used without asking Cloud', function (): void {
    $cached = home_path('.larakube/apps/widget/1.0.0');
    mkdir($cached, 0755, true);
    file_put_contents("{$cached}/app.yaml", "schema: 1\nname: Widget\nslug: widget\nversion: 1.0.0\n");
    $mock = new MockClient([]);

    expect(InputsParser::resolveSpec(null, 'widget', '1.0.0', resolveSpecLatestStore($mock))->version)->toBe('1.0.0');
    $mock->assertNothingSent();
});
