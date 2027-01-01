<?php

use App\Apps\Commons\CommonsCache;
use App\Services\PlexService;
use Illuminate\Support\Facades\Process;

test('a restored database empties its own app\'s cache, and never another\'s', function (string $database, ?int $emptied, array $kept): void {
    $flushed = [];
    Process::fake([
        '*configmap plex-registry*' => Process::result(output: (string) json_encode(['tenants' => [
            'first' => ['db' => 'first_db', 'redis_index' => 0],
            'cms' => ['db' => 'cms_db', 'redis_index' => 4],
            'flow' => ['db' => 'flow_db', 'redis_index' => 5],
            'vault' => ['db' => 'vault_db', 'redis_index' => null],
            'cms-storage' => ['s3_bucket' => 'cms-storage'],
        ]])),
        '*' => function ($process) use (&$flushed) {
            if (preg_match('/SELECT (\d+)\nFLUSHDB/', (string) $process->input, $found) === 1) {
                $flushed[] = (int) $found[1];
            }

            return Process::result(output: '');
        },
    ]);

    expect((new CommonsCache(new PlexService('kiri')))->clearFor([$database]))->toBe($kept)
        ->and($flushed)->toBe($emptied === null ? [] : [$emptied]);
})->with([
    'its own index' => ['cms_db', 4, []],
    'an index others may use' => ['first_db', null, ['first_db']],
    'an app without a cache' => ['vault_db', null, []],
    'a database nobody registered' => ['other_db', null, []],
]);
