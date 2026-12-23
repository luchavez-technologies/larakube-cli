<?php

use App\Enums\DatabaseDriver;

test('a postgres restore empties only what the app login owns, in one transaction with the load', function (): void {
    $reset = DatabaseDriver::POSTGRESQL->tenantResetSql();

    expect(DatabaseDriver::POSTGRESQL->tenantRestoreCommand())->toContain('--single-transaction')->toContain('ON_ERROR_STOP=1')
        ->and(substr_count($reset, '= current_user'))->toBe(5)
        ->and($reset)->not->toContain('DROP OWNED')
        ->not->toContain('DROP DATABASE')
        ->toContain("n.nspname <> 'public'");
});

test('a mysql restore empties the app database before loading it', function (DatabaseDriver $driver): void {
    $reset = $driver->tenantResetSql();

    expect($reset)->toContain('table_schema = DATABASE()')
        ->toContain('DROP VIEW IF EXISTS ')
        ->toContain('DROP TABLE IF EXISTS ')
        ->toStartWith('SET FOREIGN_KEY_CHECKS = 0;')
        ->not->toContain('DROP DATABASE');
})->with([DatabaseDriver::MYSQL, DatabaseDriver::MARIADB]);
