<?php

use App\Data\ConfigData;
use App\Enums\CacheDriver;
use App\Enums\DatabaseDriver;
use App\Http\Integrations\Registry\Requests\GetManifestRequest;
use App\Services\Scaffolding\StackDownloads;
use App\Support\Os;
use App\Support\Templates\ImageDigestResolver;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;

afterEach(function (): void {
    MockClient::destroyGlobal();
    Os::setForcedMachine(null);
});

test('an image\'s download size is the sum of the layers of this machine\'s image', function (): void {
    $arm = 'sha256:'.str_repeat('a', 64);
    $amd = 'sha256:'.str_repeat('b', 64);
    $asked = [];

    MockClient::global([
        GetManifestRequest::class => function (PendingRequest $pending) use (&$asked, $arm, $amd): MockResponse {
            /** @var GetManifestRequest $request */
            $request = $pending->getRequest();
            $asked[] = $request->tag;

            return match ($request->tag) {
                $arm => MockResponse::make(['layers' => [['size' => 3_000_000], ['size' => 500_000]]]),
                $amd => MockResponse::make(['layers' => [['size' => 9_000_000]]]),
                default => MockResponse::make(['manifests' => [
                    ['digest' => $amd, 'platform' => ['os' => 'linux', 'architecture' => 'amd64']],
                    ['digest' => 'sha256:'.str_repeat('c', 64), 'platform' => ['os' => 'unknown', 'architecture' => 'unknown']],
                    ['digest' => $arm, 'platform' => ['os' => 'linux', 'architecture' => 'arm64']],
                ]]),
            };
        },
    ]);

    $resolver = new ImageDigestResolver;

    expect($resolver->downloadSize('valkey/valkey:9.2.2-alpine', 'arm64'))->toBe(3_500_000)
        ->and($resolver->downloadSize('valkey/valkey:9.2.2-alpine'))->toBe(9_000_000)
        ->and($asked)->toBe(['9.2.2-alpine', $arm, '9.2.2-alpine', $amd])
        ->and(fn () => $resolver->downloadSize('valkey/valkey:9.2.2-alpine', 'riscv64'))->toThrow(RuntimeException::class, 'no linux/riscv64 image');
});

test('a stack lists each service that runs from an image, and leaves a size out when the registry can\'t be asked', function (): void {
    Os::setForcedMachine('ARM64');
    MockClient::global([
        GetManifestRequest::class => fn (PendingRequest $pending): MockResponse => str_contains($pending->getUrl(), 'valkey')
            ? MockResponse::make(['layers' => [['size' => 12_345_678]]])
            : MockResponse::make('', 429),
    ]);

    $config = new ConfigData;
    $config->setDatabase(DatabaseDriver::POSTGRESQL);
    $config->setCacheDriver(CacheDriver::REDIS);

    $rows = app(StackDownloads::class)->for($config);

    expect(array_column($rows, 'service'))->toBe([DatabaseDriver::POSTGRESQL->getLabel(), CacheDriver::REDIS->getLabel()])
        ->and($rows[0]['bytes'])->toBeNull()
        ->and($rows[1])->toMatchArray(['image' => CacheDriver::REDIS->getDockerImage($config), 'bytes' => 12_345_678])
        ->and(StackDownloads::architecture())->toBe('arm64')
        ->and(StackDownloads::megabytes(12_345_678))->toBe('12 MB')
        ->and(StackDownloads::megabytes(3_500_000))->toBe('3.5 MB');
});

test('SQLite downloads nothing', function (): void {
    $config = new ConfigData;
    $config->setDatabase(DatabaseDriver::SQLITE);

    expect(app(StackDownloads::class)->for($config))->toBeEmpty();
});
