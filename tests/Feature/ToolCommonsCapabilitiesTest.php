<?php

use App\Enums\ClusterTool;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;

test('every tool declares standardized commons capabilities', function (): void {
    foreach (ClusterTool::cases() as $tool) {
        $caps = $tool->commonsCapabilities();

        expect($caps)->toBeArray()
            ->toHaveKeys(['databases', 'cache', 'storage', 'auth', 'mail'])
            ->and($caps['databases'])->toBeArray()
            ->and($caps['cache'])->toBeArray()
            ->and($caps['storage'])->toBeArray()
            ->and($caps['auth'])->toBeArray()
            ->and($caps['mail'])->toBeArray();
    }
});

test('specific tools report accurate commons capabilities', function (): void {
    $zitadel = ClusterTool::ZITADEL->commonsCapabilities();
    expect($zitadel['databases'])->toBe(['postgresql'])
        ->and($zitadel['cache'])->toBeEmpty()
        ->and($zitadel['storage'])->toBeEmpty()
        ->and($zitadel['auth'])->toBeEmpty()
        ->and($zitadel['mail'])->toBe(['smtp']);
});

test('tool:list includes commonsCapabilities in json output', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: ''),
        '*' => Process::result(output: ''),
    ]);

    $exit = Artisan::call('tool:list local --json');
    expect($exit)->toBe(0);

    $rows = json_decode(Artisan::output(), true);
    expect($rows)->toBeArray()->not->toBeEmpty();

    foreach ($rows as $row) {
        expect($row)->toHaveKeys(['commonsCapabilities', 'supportsNoPlex'])
            ->and($row['supportsNoPlex'])->toBeBool()
            ->and($row['commonsCapabilities'])->toBeArray()
            ->toHaveKeys(['databases', 'plexDatabases', 'supportsSqlite', 'cache', 'storage', 'auth', 'mail']);
    }
});

test('plexDatabases excludes sqlite while supportsSqlite accurately reflects standalone sqlite support', function (): void {
    expect(ClusterTool::OPENBAO->plexDatabases())->toBeEmpty()
        ->and(ClusterTool::OPENBAO->supportsSqlite())->toBeFalse()
        ->and(ClusterTool::OPENBAO->supportsNoPlex())->toBeFalse()
        ->and(ClusterTool::ZITADEL->plexDatabases())->toBe(['postgresql'])
        ->and(ClusterTool::ZITADEL->supportsSqlite())->toBeFalse()
        ->and(ClusterTool::ZITADEL->supportsNoPlex())->toBeTrue();
});
