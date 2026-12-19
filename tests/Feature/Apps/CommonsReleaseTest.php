<?php

use App\Apps\Commons\CommonsClaims;
use App\Apps\Commons\CommonsRelease;
use App\Services\PlexService;
use Illuminate\Support\Facades\Process;

/** @param array<string, array<string, mixed>> $tenants */
function commonsReleaseFakes(array $tenants, string $valkeyOutput = "OK\n"): void
{
    Process::fake([
        '*get configmap plex-registry*' => Process::result(output: (string) json_encode(['tenants' => $tenants])),
        '*exec -i*deploy/redis*' => Process::result(output: $valkeyOutput),
        '*' => Process::result(),
    ]);
}

test('a removed app\'s bindings name its database, Valkey login and buckets, and an external service names none', function (): void {
    expect(CommonsClaims::fromBindings([
        'postgres' => ['source' => 'commons', 'database' => 'shop_local'],
        'redis' => ['source' => 'commons', 'user' => 'shop_local', 'db_index' => 3],
        'seaweedfs' => ['source' => 'commons', 'bucket' => 'shop-files', 'buckets' => ['files' => 'shop-files', 'media' => 'shop-media']],
        'mysql' => ['source' => 'external', 'database' => 'elsewhere'],
    ]))->toBe(['shop_local', 'shop-files', 'shop-media']);
});

test('releasing drops the database, flushes and revokes the Valkey login, deletes the bucket and frees the entries', function (): void {
    commonsReleaseFakes([
        'shop_local' => ['db' => 'shop_local', 'db_service' => 'postgres', 'redis_index' => 3],
        'shop-files' => ['s3_bucket' => 'shop-files', 's3_service' => 'seaweedfs'],
        'blog_local' => ['db' => 'blog_local', 'redis_index' => 1],
    ]);

    $result = (new CommonsRelease(new PlexService))->release(['shop_local', 'shop-files', 'gone_already']);

    expect($result)->toBe(['released' => ['shop_local', 'shop-files'], 'failed' => []]);
    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'deploy/postgres') && str_contains((string) $p->input, 'shop_local') && str_contains(strtoupper((string) $p->input), 'DROP DATABASE'));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->input, "SELECT 3\nFLUSHDB"));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->input, 'ACL DELUSER shop_local'));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'deploy/seaweedfs'));
    // Another app's database is untouched.
    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->input, 'blog_local') && str_contains(strtoupper((string) $p->input), 'DROP'));
});

test('a Valkey index 0 that still holds keys is not flushed, since apps without an index write there', function (): void {
    commonsReleaseFakes(['shop_local' => ['redis_index' => 0]], valkeyOutput: "OK\n12\n");

    (new CommonsRelease(new PlexService))->release(['shop_local']);

    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->input, 'FLUSHDB'));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->input, 'ACL DELUSER shop_local'));
});

test('a database that can\'t be dropped keeps its entry, so the release can run again', function (): void {
    Process::fake([
        '*get configmap plex-registry*' => Process::result(output: (string) json_encode(['tenants' => ['shop_local' => ['db' => 'shop_local']]])),
        '*deploy/postgres*' => Process::result(errorOutput: 'ERROR: database is being accessed by other users', exitCode: 1),
        '*' => Process::result(),
    ]);

    $result = (new CommonsRelease(new PlexService))->release(['shop_local']);

    expect($result['released'])->toBeEmpty()
        ->and($result['failed']['shop_local'])->toContain('being accessed by other users');
    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->command, 'plex-registry') && str_contains((string) $p->command, 'apply'));
});

test('removing an app whose install never finished succeeds and frees what it left on the Commons', function (): void {
    Tests\Support\FakeToolRegistry::install();
    commonsReleaseFakes(['chatwoot_support_example_com' => ['db' => 'chatwoot_support_example_com', 'db_service' => 'postgres', 'redis_index' => 4]]);

    $this->artisan('app:remove', ['environment' => 'production', '--app' => 'chatwoot', '--domain' => 'support.example.com', '--context' => 'kiri', '--force' => true])
        ->expectsOutputToContain("chatwoot isn't installed on this cluster")
        ->expectsOutputToContain('Released from the Plex Commons: chatwoot_support_example_com')
        ->assertExitCode(0);

    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'deploy/postgres') && str_contains((string) $p->input, 'chatwoot_support_example_com'));
    Process::assertRan(fn ($p): bool => str_contains((string) $p->input, "SELECT 4\nFLUSHDB"));
});

test('removing an unrecorded app with its data kept touches nothing on the Commons', function (): void {
    Tests\Support\FakeToolRegistry::install();
    commonsReleaseFakes(['chatwoot_support_example_com' => ['db' => 'chatwoot_support_example_com']]);

    $this->artisan('app:remove', ['environment' => 'production', '--app' => 'chatwoot', '--domain' => 'support.example.com', '--context' => 'kiri', '--keep-data' => true, '--force' => true])
        ->assertExitCode(0);

    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->command, 'deploy/postgres'));
});
