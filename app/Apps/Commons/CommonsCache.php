<?php

namespace App\Apps\Commons;

use App\Services\PlexService;
use App\Services\Redis\RedisLogins;

/**
 * Empties what an app keeps in the shared Valkey after its database came back from a backup. Those
 * answers, sessions and queued jobs are about the data that was replaced, and they outlive a
 * restart, so the app would go on showing them.
 */
final class CommonsCache
{
    public function __construct(private readonly PlexService $plex) {}

    /**
     * @param  list<string>  $databases
     * @return list<string> the databases whose app still has its old cache
     */
    public function clearFor(array $databases): array
    {
        $redis = new RedisLogins($this->plex);
        $kept = [];

        foreach ($this->plex->registry()['tenants'] ?? [] as $entry) {
            $database = is_array($entry) ? ($entry['db'] ?? null) : null;
            $index = is_array($entry) ? ($entry['redis_index'] ?? null) : null;
            if (! is_int($index) || ! in_array($database, $databases, true)) {
                continue;
            }

            // Index 0 is where a client that never selects an index lands, so another app may
            // write there too.
            if ($index === 0 || ! $redis->run("SELECT {$index}\nFLUSHDB\n")->ok) {
                $kept[] = $database;
            }
        }

        return $kept;
    }
}
