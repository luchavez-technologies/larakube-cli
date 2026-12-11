<?php

use App\Services\PlexService;

test('a saved Commons image follows this build\'s pin only when that is safe for its data', function (string $service, string $saved, string $pin, string $expected): void {
    expect(PlexService::followPin($service, $saved, $pin))->toBe($expected);
})->with([
    'Redis moves to a new major' => ['redis', 'valkey/valkey:8.0-alpine', 'valkey/valkey:9.2.2-alpine', 'valkey/valkey:9.2.2-alpine'],
    'a custom Redis image is kept' => ['redis', 'redis:7-alpine', 'valkey/valkey:9.2.2-alpine', 'redis:7-alpine'],
    'Postgres moves within pg17' => ['postgres', 'pgvector/pgvector:0.8.6-pg17-trixie', 'pgvector/pgvector:0.8.7-pg17-trixie', 'pgvector/pgvector:0.8.7-pg17-trixie'],
    'Postgres never jumps a major' => ['postgres', 'pgvector/pgvector:0.8.7-pg17-trixie', 'pgvector/pgvector:0.9.0-pg18-trixie', 'pgvector/pgvector:0.8.7-pg17-trixie'],
    'Postgres keeps its Debian release' => ['postgres', 'pgvector/pgvector:0.8.0-pg17', 'pgvector/pgvector:0.8.7-pg17-trixie', 'pgvector/pgvector:0.8.0-pg17'],
    'MySQL moves within 8' => ['mysql', 'mysql:8.0', 'mysql:8.4', 'mysql:8.4'],
    'MySQL never jumps to 9' => ['mysql', 'mysql:8.4', 'mysql:9.1', 'mysql:8.4'],
    'Garage moves within v2' => ['garage', 'dxflrs/garage:v2.0.0', 'dxflrs/garage:v2.1.0', 'dxflrs/garage:v2.1.0'],
    'Meilisearch never moves on its own' => ['meilisearch', 'getmeili/meilisearch:v1.10', 'getmeili/meilisearch:v1.12', 'getmeili/meilisearch:v1.10'],
    'a docker.io prefix is the same repository' => ['redis', 'docker.io/valkey/valkey:8.0-alpine', 'valkey/valkey:9.2.2-alpine', 'valkey/valkey:9.2.2-alpine'],
]);

test('normalizing a saved Commons spec moves an old Valkey pin to this build\'s pin', function (): void {
    $spec = (new PlexService)->normalizeCommonsSpec(['services' => ['redis' => ['image' => 'valkey/valkey:8.0-alpine', 'enabled' => true]]]);

    expect($spec['services']['redis']['image'])->toBe(App\Enums\CacheDriver::REDIS->getDockerImage());
});
