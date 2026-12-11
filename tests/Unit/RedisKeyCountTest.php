<?php

use App\Services\PlexService;
use App\Traits\RemovesPlexTenants;
use Illuminate\Support\Facades\Process;

function redisKeyCounter(): object
{
    return new class
    {
        use RemovesPlexTenants;

        public function count(int $index): int
        {
            return $this->redisKeyCount('larakube-plex', $index);
        }

        protected function plexKubectl(): string
        {
            return 'kubectl';
        }

        protected function plex(): PlexService
        {
            return new PlexService;
        }
    };
}

test('an empty index reports zero', function (): void {
    // The commands go on stdin (SELECT, then DBSIZE), so the reply is the last line.
    Process::fake(['*exec -i*deploy/redis*' => Process::result(output: "OK\n0\n"), '*' => Process::result(output: '')]);

    expect(redisKeyCounter()->count(3))->toBe(0);
});

test('a populated index reports its key count', function (): void {
    Process::fake(['*exec -i*deploy/redis*' => Process::result(output: "OK\n13\n"), '*' => Process::result(output: '')]);

    expect(redisKeyCounter()->count(0))->toBe(13);
});

test('an unreadable index reports -1 rather than zero', function (): void {
    // -1 and 0 must not collapse: 0 means "safe to flush", -1 means "we could
    // not find out", and only the first may authorise a FLUSHDB.
    Process::fake(['*exec -i*deploy/redis*' => Process::result(output: "OK\nERR wrong number of arguments\n"), '*' => Process::result(output: '')]);

    expect(redisKeyCounter()->count(3))->toBe(-1);
});
