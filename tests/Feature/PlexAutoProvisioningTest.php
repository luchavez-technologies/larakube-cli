<?php

use App\Enums\AppFramework;
use App\Enums\ClusterTool;
use App\Enums\DatabaseDriver;
use App\Traits\SupportedDriversTrait;

test('correctly maps supported database drivers for AppFramework', function (): void {
    expect(AppFramework::LARAVEL->supportedDatabaseDrivers())
        ->toContain(DatabaseDriver::POSTGRESQL, DatabaseDriver::MYSQL, DatabaseDriver::MARIADB, DatabaseDriver::SQLITE)
        ->and(AppFramework::STATAMIC->supportedDatabaseDrivers())->toContain(DatabaseDriver::POSTGRESQL, DatabaseDriver::MYSQL, DatabaseDriver::MARIADB, DatabaseDriver::SQLITE)
        ->and(AppFramework::WORDPRESS->supportedDatabaseDrivers())->toContain(DatabaseDriver::MYSQL, DatabaseDriver::MARIADB)->not->toContain(DatabaseDriver::SQLITE);
});

test('correctly maps supported database drivers for ClusterTool', function (): void {
    $traitObject = new class
    {
        use SupportedDriversTrait;
    };

    expect($traitObject->getSupportedDatabaseDrivers(ClusterTool::ZITADEL))
        ->toEqual([DatabaseDriver::POSTGRESQL, DatabaseDriver::MYSQL])
        ->and($traitObject->getSupportedDatabaseDrivers(ClusterTool::STALWART))->toContain(DatabaseDriver::POSTGRESQL, DatabaseDriver::MYSQL);
});
