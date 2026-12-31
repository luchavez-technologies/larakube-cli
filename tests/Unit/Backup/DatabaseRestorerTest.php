<?php

use App\Enums\DatabaseDriver;
use App\Services\Backup\DatabaseRestorer;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;

test('shadowName respects PostgreSQL 63-byte identifier limit', function (): void {
    $long = str_repeat('a', 60);
    $shadow = DatabaseRestorer::shadowName($long, 'lk_restore', 'ab12cd');

    expect(strlen($shadow))->toBeLessThanOrEqual(63)
        ->and($shadow)->toEndWith('__lk_restore_ab12cd');
});

test('filterPostgresDumpStream drops only pre-created extension schemas and extensions while keeping user schemas and tables', function (): void {
    $restorer = new DatabaseRestorer(fn (): array => ['ok' => true, 'output' => '', 'error' => '']);

    $dump = <<<'SQL'
SET statement_timeout = 0;
CREATE SCHEMA extensions;
CREATE SCHEMA eventstore;
CREATE EXTENSION IF NOT EXISTS vector WITH SCHEMA public;
COMMENT ON EXTENSION vector IS 'vector data type';
CREATE EXTENSION IF NOT EXISTS pgcrypto WITH SCHEMA extensions;
CREATE EXTENSION IF NOT EXISTS citext WITH SCHEMA public;
CREATE TABLE eventstore.events (id bigint);
GRANT SELECT ON eventstore.events TO reader_role;
SQL;

    $filtered = $restorer->filterPostgresDumpStream($dump, ['extensions'], ['vector', 'pgcrypto']);

    expect($filtered)
        ->not->toContain('CREATE SCHEMA extensions;')
        ->toContain('CREATE SCHEMA eventstore;')
        ->not->toContain('CREATE EXTENSION IF NOT EXISTS vector')
        ->not->toContain('COMMENT ON EXTENSION vector')
        ->not->toContain('CREATE EXTENSION IF NOT EXISTS pgcrypto')
        ->toContain('CREATE EXTENSION IF NOT EXISTS citext')
        ->toContain('CREATE TABLE eventstore.events (id bigint);')
        ->toContain('GRANT SELECT ON eventstore.events TO reader_role;');
});

test('filterMysqlDumpStream strips database creation and USE statements', function (): void {
    $restorer = new DatabaseRestorer(fn (): array => ['ok' => true, 'output' => '', 'error' => '']);

    $dump = <<<'SQL'
CREATE DATABASE `app_db`;
USE `app_db`;
CREATE TABLE `users` (`id` INT PRIMARY KEY);
INSERT INTO `users` VALUES (1);
SQL;

    $filtered = $restorer->filterMysqlDumpStream($dump);

    expect($filtered)
        ->not->toContain('CREATE DATABASE')
        ->not->toContain('USE `app_db`')
        ->toContain('CREATE TABLE `users`')
        ->toContain('INSERT INTO `users` VALUES (1);');
});

test('failed Postgres replay drops only the shadow DB and never renames or drops the live DB', function (): void {
    $tmp = TemporaryDirectory::make()->deleteWhenDestroyed();
    $dump = $tmp->path('db.sql');
    file_put_contents($dump, "CREATE TABLE items (id int);\n");

    $executed = [];
    $restorer = new DatabaseRestorer(function (array $cmd, mixed $stdin) use (&$executed): array {
        $stdin = $stdin instanceof Traversable ? implode('', iterator_to_array($stdin, false)) : $stdin;
        $executed[] = ['cmd' => $cmd, 'stdin' => $stdin];
        $joined = implode(' ', $cmd);

        if ($stdin !== null && str_contains($joined, '--single-transaction')) {
            return ['ok' => false, 'output' => '', 'error' => 'syntax error at or near "BAD"'];
        }

        return ['ok' => true, 'output' => '', 'error' => ''];
    });

    $ok = $restorer->restore(DatabaseDriver::POSTGRESQL, 'app_prod', $dump);

    expect($ok)->toBeFalse()
        ->and($restorer->lastError())->toContain('shadow DB');

    $allSql = implode("\n", array_map(fn (array $e): string => (string) ($e['stdin'] ?? ''), $executed));

    expect($allSql)
        ->not->toContain('ALTER DATABASE "app_prod" RENAME TO')
        ->not->toContain('DROP DATABASE IF EXISTS "app_prod"');

    $dropCount = substr_count($allSql, 'DROP DATABASE IF EXISTS "app_prod__lk_restore_');
    expect($dropCount)->toBeGreaterThanOrEqual(2);
});

test('failed MySQL import drops shadow DBs and never drops or renames live tables', function (): void {
    $tmp = TemporaryDirectory::make()->deleteWhenDestroyed();
    $dump = $tmp->path('db.sql');
    file_put_contents($dump, "CREATE TABLE broken (id int);\n");

    $executed = [];
    $restorer = new DatabaseRestorer(function (array $cmd, ?string $stdin) use (&$executed): array {
        $executed[] = ['cmd' => $cmd, 'stdin' => $stdin];
        $joined = implode(' ', $cmd);

        if (str_contains($joined, 'mysqldump')) {
            return ['ok' => true, 'output' => "CREATE TABLE live_tbl (id int);\n", 'error' => ''];
        }
        if ($stdin !== null && str_contains($stdin, 'DEFAULT_CHARACTER_SET_NAME')) {
            return ['ok' => true, 'output' => "utf8mb4\tutf8mb4_unicode_ci\n", 'error' => ''];
        }
        if ($stdin !== null && str_contains($stdin, 'CREATE TABLE broken')) {
            return ['ok' => false, 'output' => '', 'error' => 'ERROR 1064'];
        }

        return ['ok' => true, 'output' => '', 'error' => ''];
    });

    $ok = $restorer->restore(DatabaseDriver::MYSQL, 'app_prod', $dump);

    expect($ok)->toBeFalse()
        ->and($restorer->lastError())->toContain('Failed importing dump into shadow DB');

    $allSql = implode("\n", array_map(fn (array $e): string => (string) ($e['stdin'] ?? ''), $executed));

    expect($allSql)
        ->not->toContain('RENAME TABLE')
        ->not->toContain('DROP DATABASE IF EXISTS `app_prod`')
        ->toContain('DROP DATABASE IF EXISTS `app_prod__lk_restore_');
});

it('replays a large Postgres dump in small parts, never holding it in memory or unpacking it to disk', function (): void {
    $dump = tempnam(sys_get_temp_dir(), 'lk-big-').'.sql.gz';
    $out = gzopen($dump, 'wb');
    gzwrite($out, "CREATE TABLE public.events (id text, payload text);\nCOPY public.events (id, payload) FROM stdin;\n");
    $row = str_repeat('x', 200);
    for ($i = 0; $i < 60000; $i++) {
        gzwrite($out, "{$i}\t{$row}\n");
    }
    gzwrite($out, "1\t".str_repeat('y', 2_000_000)."\n\\.\n");
    gzclose($out);

    $replayed = ['bytes' => 0, 'lines' => 0, 'first' => '', 'last' => '', 'parts' => 0];
    $restorer = new DatabaseRestorer(function (array $cmd, mixed $stdin) use (&$replayed): array {
        foreach ($stdin instanceof Traversable ? $stdin : [] as $part) {
            $lines = explode("\n", rtrim($part, "\n"));
            $replayed['parts']++;
            $replayed['bytes'] += strlen($part);
            $replayed['lines'] += count($lines);
            $replayed['first'] = $replayed['first'] ?: $lines[0];
            $replayed['last'] = end($lines);
        }

        return ['ok' => true, 'output' => in_array('-tAc', $cmd, true) ? '0' : '', 'error' => ''];
    });

    $before = memory_get_peak_usage();
    $ok = $restorer->restorePostgres('app_db', $dump);
    $grew = memory_get_peak_usage() - $before;
    @unlink($dump);

    expect($ok)->toBeTrue()
        ->and($replayed['parts'])->toBeGreaterThan(10)
        ->and($replayed['first'])->toBe('SET ROLE "app_db";')
        ->and($replayed['last'])->toBe('RESET ROLE;')
        ->and($replayed['lines'])->toBe(60006)
        ->and($replayed['bytes'])->toBeGreaterThan(14_000_000)
        ->and($grew)->toBeLessThan(10 * 1024 * 1024);
});

it('refuses new sessions during the Postgres swap and tries a rename again while a session is ending', function (): void {
    $tmp = TemporaryDirectory::make()->deleteWhenDestroyed();
    $dump = $tmp->path('db.sql');
    file_put_contents($dump, "CREATE TABLE items (id int);\n");

    $sent = [];
    $refusals = 2;
    $restorer = new DatabaseRestorer(function (array $cmd, mixed $stdin) use (&$sent, &$refusals): array {
        $stdin = $stdin instanceof Traversable ? implode('', iterator_to_array($stdin, false)) : $stdin;
        $sql = (string) ($stdin ?? implode(' ', $cmd));
        $sent[] = $sql;

        if (str_contains($sql, 'SELECT 1 FROM pg_database')) {
            return ['ok' => true, 'output' => '1', 'error' => ''];
        }
        if (str_contains($sql, 'tableowner <>')) {
            return ['ok' => true, 'output' => '0', 'error' => ''];
        }
        if (str_contains($sql, 'ALTER DATABASE "app_prod" RENAME TO') && $refusals-- > 0) {
            return ['ok' => false, 'output' => '', 'error' => 'ERROR: database "app_prod" is being accessed by other users'];
        }

        return ['ok' => true, 'output' => '', 'error' => ''];
    }, renameRetryDelayMicroseconds: 0);

    expect($restorer->restore(DatabaseDriver::POSTGRESQL, 'app_prod', $dump))->toBeTrue();

    $all = implode("\n", $sent);
    $closed = strpos($all, 'ALTER DATABASE "app_prod" WITH ALLOW_CONNECTIONS false;');
    $renamed = strpos($all, 'ALTER DATABASE "app_prod" RENAME TO');

    expect($closed)->not->toBeFalse()
        ->and($closed)->toBeLessThan($renamed)
        ->and(substr_count($all, 'ALTER DATABASE "app_prod" RENAME TO'))->toBe(3)
        ->and($all)->not->toContain('ALLOW_CONNECTIONS true');
});

it('lets sessions back into the live Postgres database when the swap is given up', function (): void {
    $tmp = TemporaryDirectory::make()->deleteWhenDestroyed();
    $dump = $tmp->path('db.sql');
    file_put_contents($dump, "CREATE TABLE items (id int);\n");

    $sent = [];
    $restorer = new DatabaseRestorer(function (array $cmd, mixed $stdin) use (&$sent): array {
        $stdin = $stdin instanceof Traversable ? implode('', iterator_to_array($stdin, false)) : $stdin;
        $sql = (string) ($stdin ?? implode(' ', $cmd));
        $sent[] = $sql;

        if (str_contains($sql, 'SELECT 1 FROM pg_database')) {
            return ['ok' => true, 'output' => '1', 'error' => ''];
        }
        if (str_contains($sql, 'tableowner <>')) {
            return ['ok' => true, 'output' => '0', 'error' => ''];
        }
        if (str_contains($sql, 'ALTER DATABASE "app_prod" RENAME TO')) {
            return ['ok' => false, 'output' => '', 'error' => 'ERROR: database "app_prod" is being accessed by other users'];
        }

        return ['ok' => true, 'output' => '', 'error' => ''];
    }, renameRetryDelayMicroseconds: 0);

    expect($restorer->restore(DatabaseDriver::POSTGRESQL, 'app_prod', $dump))->toBeFalse()
        ->and($restorer->lastError())->toContain('Failed renaming live Postgres DB app_prod')
        ->and(implode("\n", $sent))->toContain('ALTER DATABASE "app_prod" WITH ALLOW_CONNECTIONS true;');
});

it('sends a Postgres replay to the program that loads it, whole and in order', function (): void {
    $folder = (new TemporaryDirectory)->deleteWhenDestroyed()->create();
    $dump = $folder->path('app.sql.gz');
    $rows = implode('', array_map(fn (int $i): string => "{$i}\t".str_repeat('x', 200)."\n", range(1, 20000)));
    file_put_contents($dump, gzencode("COPY public.events (id, payload) FROM stdin;\n{$rows}\\.\n"));

    $loaded = $folder->path('loaded.sql');
    $restorer = new DatabaseRestorer(function (array $cmd, mixed $stdin) use ($loaded): array {
        if ($stdin instanceof Traversable) {
            Process::input($stdin)->run('cat > '.escapeshellarg($loaded))->throw();
        }

        return ['ok' => true, 'output' => in_array('-tAc', $cmd, true) ? '0' : '', 'error' => ''];
    });

    expect($restorer->restorePostgres('app_db', $dump))->toBeTrue()
        ->and(md5_file($loaded))->toBe(md5("SET ROLE \"app_db\";\nCOPY public.events (id, payload) FROM stdin;\n{$rows}\\.\nRESET ROLE;\n"));
});
