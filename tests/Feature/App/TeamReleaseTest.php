<?php

use App\Apps\AppReleaseStore;
use App\Http\Integrations\LaraKubeCloud\Requests\ShowRelease;
use App\Http\Integrations\LaraKubeCloud\Requests\SigningKeys;
use App\Support\Templates\TrustedKeys;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

require_once __DIR__.'/../../Support/signed_releases.php';

/**
 * Writes a team release the way LaraKube Cloud hands it to the runner, trusting its key as a team key
 * (or as a store key with $asStoreKey).
 *
 * @param  array<string, mixed>  $signedExtra
 */
function teamReleaseFile(array $signedExtra = ['team' => 'team-7'], bool $asStoreKey = false): string
{
    $fixture = makeSignedDataReleasePayload('blog', '0.1.4', $signedExtra);
    $key = "{$fixture['key_id']}:{$fixture['public_key']}";
    config([
        'templates.trusted_keys' => [],
        'templates.team_keys' => [],
        'templates.dev_key' => $asStoreKey ? $key : null,
        'templates.team_dev_key' => $asStoreKey ? null : $key,
    ]);
    MockClient::global([SigningKeys::class => MockResponse::make(['keys' => []])]);

    $file = tempnam(sys_get_temp_dir(), 'team-release');
    file_put_contents($file, json_encode($fixture['payload']));

    return $file;
}

beforeEach(fn () => TrustedKeys::resolveRunningInPharUsing(static fn (): bool => false));
afterEach(function (): void {
    TrustedKeys::resolveRunningInPharUsing(null);
    MockClient::destroyGlobal();
});

test('a team release installs for the team it was signed for', function (): void {
    [$version, $dir] = app(AppReleaseStore::class)->teamRelease('blog', teamReleaseFile(), 'team-7');

    expect($version)->toBe('0.1.4')
        ->and("{$dir}/app.yaml")->toBeFile()
        ->and(dirname($dir).'/latest')->not->toBeDirectory();
});

test('a team release is refused for another team, without a team, or under a store key', function (array $signed, string $team, bool $storeKey, string $says): void {
    expect(fn () => app(AppReleaseStore::class)->teamRelease('blog', teamReleaseFile($signed, $storeKey), $team))
        ->toThrow(RuntimeException::class, $says);
})->with([
    'another team' => [['team' => 'team-7'], 'team-8', false, 'made for another team'],
    'no team signed' => [[], 'team-7', false, 'made for another team'],
    'signed by a store key' => [['team' => 'team-7'], 'team-7', true, 'Untrusted or revoked signing key'],
    'no installing team' => [['team' => 'team-7'], ' ', false, 'needs the team installing it'],
]);

test('a team release is never installed from the store, and a team key never passes a store release', function (): void {
    $fixture = makeSignedDataReleasePayload('blog', '0.1.4', ['team' => 'team-7']);
    config(['templates.trusted_keys' => [], 'templates.dev_key' => "{$fixture['key_id']}:{$fixture['public_key']}", 'templates.team_dev_key' => null]);
    MockClient::global([ShowRelease::class => MockResponse::make($fixture['payload']), SigningKeys::class => MockResponse::make(['keys' => []])]);

    expect(fn () => app(AppReleaseStore::class)->download('blog', '0.1.4'))->toThrow(RuntimeException::class, "can't be installed from the store");

    $store = makeSignedDataReleasePayload('blog', '0.1.4');
    MockClient::destroyGlobal();
    config(['templates.dev_key' => null, 'templates.team_dev_key' => "{$store['key_id']}:{$store['public_key']}"]);
    MockClient::global([ShowRelease::class => MockResponse::make($store['payload']), SigningKeys::class => MockResponse::make(['keys' => []])]);

    expect(fn () => app(AppReleaseStore::class)->download('blog', '0.1.4'))->toThrow(RuntimeException::class, 'Untrusted or revoked signing key');
});

test('a revoked team key is refused', function (): void {
    $file = teamReleaseFile();
    MockClient::destroyGlobal();
    MockClient::global([SigningKeys::class => MockResponse::make(['keys' => [['key_id' => 'dev-data-app', 'revoked_at' => '2026-12-19T00:00:00Z']]])]);

    expect(fn () => app(AppReleaseStore::class)->teamRelease('blog', $file, 'team-7'))->toThrow(RuntimeException::class, 'Untrusted or revoked');
});

test('templates:keys lists team keys beside store keys', function (): void {
    config(['templates.trusted_keys' => ['production-x' => 'a'], 'templates.team_keys' => ['team-x' => 'b'], 'templates.dev_key' => null, 'templates.team_dev_key' => null]);
    // A stable packaged build, so no staging or dev key joins the list whatever this checkout's version is.
    TrustedKeys::resolveRunningInPharUsing(static fn (): bool => true);
    TrustedKeys::resolveStableReleaseUsing(static fn (): bool => true);

    try {
        $this->artisan('templates:keys', ['--json' => true])->expectsOutputToContain('"keys":["production-x","team-x"]')->assertSuccessful();
    } finally {
        TrustedKeys::resolveRunningInPharUsing(null);
        TrustedKeys::resolveStableReleaseUsing(null);
    }
});

test('cloud:apps:install refuses a team release for another team before touching the cluster', function (): void {
    $this->artisan('cloud:apps:install', [
        'app' => 'blog',
        '--release-file' => teamReleaseFile(),
        '--team' => 'team-8',
        '--kubeconfig' => '/nonexistent',
        '--json' => true,
    ])->expectsOutputToContain('made for another team')->assertFailed();
});
