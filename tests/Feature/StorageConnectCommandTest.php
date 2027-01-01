<?php

use App\Data\ConfigData;
use App\Exceptions\MissingFlagException;
use App\Services\Storage\OutsideBucket;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;

const CONNECT_R2 = 'https://0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com';

/** @param array<string, mixed> $production */
function inStorageProject(array $production, string $env, Closure $fn, string $framework = 'laravel', ?string $storage = 'seaweedfs'): void
{
    $temp = TemporaryDirectory::make()->deleteWhenDestroyed();
    $dir = $temp->path();
    file_put_contents("{$dir}/.larakube.json", json_encode(array_filter([
        'id' => 'shop-id', 'name' => 'shop', 'framework' => $framework, 'database' => 'postgres', 'cacheDriver' => 'redis', 'objectStorage' => $storage,
        'environments' => ['local' => ['hosts' => ['web' => 'shop.test']], 'production' => ['hosts' => ['web' => 'shop.example.com'], ...$production]],
    ])));
    file_put_contents("{$dir}/.env.production", $env);
    $original = (string) getcwd();
    chdir($dir);
    putenv('LARAKUBE_STORAGE_SECRET_KEY=new-secret');

    try {
        $fn($dir);
    } finally {
        putenv('LARAKUBE_STORAGE_SECRET_KEY');
        chdir($original);
        $temp->delete();
    }
}

/** @param array<string, mixed> $options */
function connectStorage(array $options = []): int
{
    return Artisan::call('storage:connect', ['environment' => 'production', '--endpoint' => CONNECT_R2, '--bucket' => 'shop-files', '--access-key' => 'new-key', '--context' => 'prod', '--no-interaction' => true, ...$options]);
}

function fakeStorageServer(string $check = 'CHECKED=yes', string $copy = 'SIZE={"count":12,"bytes":2048}', int $copyExit = 0): void
{
    Process::fake([
        '*get secret plex-s3-keys*shop*access*' => Process::result(output: base64_encode('old-key')),
        '*get secret plex-s3-keys*shop*.secret}*' => Process::result(output: base64_encode('old-secret')),
        '*rclone rcat*' => Process::result(output: $check),
        '*rclone copy*' => Process::result(output: $copy, exitCode: $copyExit),
        '*' => Process::result(),
    ]);
}

const SHARED_STORAGE = ['managed' => ['postgres', 'redis', 'seaweedfs'], 'plex' => ['postgres', 'redis', 'seaweedfs']];
const SHARED_ENV = "APP_NAME=Shop\nFILESYSTEM_DISK=s3\nAWS_BUCKET=shop\nAWS_ENDPOINT=http://seaweedfs.larakube-plex.svc.cluster.local:8333\nAWS_URL=https://storage.example.com/shop\nAWS_TEMPORARY_URL=https://storage.example.com/shop\n";

test('files on the shared storage are copied, then the project points at the outside bucket', function (string $framework): void {
    fakeStorageServer();

    inStorageProject(SHARED_STORAGE, SHARED_ENV, function (string $dir): void {
        expect(connectStorage())->toBe(0);

        $config = ConfigData::loadFromFile($dir);
        expect($config->getPlex('production'))->toBe(['postgres', 'redis'])
            ->and($config->getManaged('production'))->toBe(['postgres', 'redis', 'seaweedfs'])
            ->and($config->storesFilesOutside('production'))->toBeTrue()
            ->and((string) file_get_contents("{$dir}/.env.production"))->toContain('APP_NAME=Shop', 'AWS_ENDPOINT='.CONNECT_R2, 'AWS_BUCKET=shop-files', 'AWS_DEFAULT_REGION=auto', 'AWS_ACCESS_KEY_ID=new-key', 'AWS_SECRET_ACCESS_KEY=new-secret', 'AWS_USE_PATH_STYLE_ENDPOINT=true')->not->toContain('storage.example.com');
    }, $framework);

    // Keys reach the pod on stdin, never in its spec.
    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'rclone copy') && str_contains((string) $p->input, "old-secret\n") && str_contains((string) $p->input, "new-secret\n"));
    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->command, 'new-secret') || str_contains((string) $p->command, 'old-secret'));
})->with(['laravel', 'statamic', 'nextjs', 'django', 'fastapi', 'springboot', 'dotnet', 'laravel-go', 'laravel-rust', 'nestjs', 'adonisjs']);

test('a bucket that does not work changes nothing and says why', function (): void {
    Process::fake([
        '*rclone rcat*' => Process::result(errorOutput: 'ERROR : AccessDenied: new-secret', exitCode: 1),
        '*' => Process::result(),
    ]);

    inStorageProject(SHARED_STORAGE, SHARED_ENV, function (string $dir): void {
        $before = (string) file_get_contents("{$dir}/.larakube.json");

        expect(connectStorage())->toBe(1)
            ->and(Artisan::output())->toContain('may not read, write and delete')->not->toContain('new-secret')
            ->and((string) file_get_contents("{$dir}/.env.production"))->toBe(SHARED_ENV)
            ->and((string) file_get_contents("{$dir}/.larakube.json"))->toBe($before);
    });

    Process::assertDidntRun(fn ($p): bool => str_contains((string) $p->command, 'rclone copy'));
});

test('a copy that stops halfway leaves the app on its old storage', function (): void {
    fakeStorageServer(copy: '', copyExit: 1);

    inStorageProject(SHARED_STORAGE, SHARED_ENV, function (string $dir): void {
        expect(connectStorage())->toBe(1)
            ->and((string) file_get_contents("{$dir}/.env.production"))->toBe(SHARED_ENV)
            ->and(ConfigData::loadFromFile($dir)->getPlex('production'))->toContain('seaweedfs');
    });
});

test('running it again picks up files saved on the shared storage during the change', function (): void {
    fakeStorageServer();

    inStorageProject(SHARED_STORAGE, SHARED_ENV, function (): void {
        expect(connectStorage())->toBe(0)->and(connectStorage())->toBe(0);
    });

    Process::assertRanTimes(fn ($p): bool => str_contains((string) $p->command, 'rclone copy') && str_contains((string) $p->input, "old-key\n"), 2);
});

test('files can move from one outside bucket to another', function (): void {
    fakeStorageServer();

    inStorageProject(['managed' => ['seaweedfs']], "AWS_ENDPOINT=https://s3.eu-west-1.amazonaws.com\nAWS_BUCKET=old-files\nAWS_ACCESS_KEY_ID=aws-key\nAWS_SECRET_ACCESS_KEY=aws-secret\nAWS_DEFAULT_REGION=eu-west-1\n", function (): void {
        expect(connectStorage())->toBe(0);
    });

    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 'rclone copy') && str_contains((string) $p->command, 'old-files') && str_contains((string) $p->input, "aws-secret\n"));
});

test('a public address is written for file links, and a closed one is pointed out', function (): void {
    fakeStorageServer(check: "PUBLIC=no\nCHECKED=yes");

    inStorageProject(SHARED_STORAGE, SHARED_ENV, function (string $dir): void {
        expect(connectStorage(['--public-url' => 'https://files.example.com/']))->toBe(0)
            ->and((string) file_get_contents("{$dir}/.env.production"))->toContain("AWS_URL=https://files.example.com\n")->not->toContain('AWS_TEMPORARY_URL');
    });
});

test('it refuses an address on the server, a local environment and a project without object storage', function (): void {
    fakeStorageServer();

    inStorageProject(SHARED_STORAGE, SHARED_ENV, function (): void {
        expect(connectStorage(['--endpoint' => 'http://seaweedfs.larakube-plex.svc.cluster.local:8333']))->toBe(1)
            ->and(connectStorage(['--endpoint' => CONNECT_R2.'/shop-files']))->toBe(1)
            ->and(connectStorage(['environment' => 'local']))->toBe(1);
    });
    inStorageProject([], SHARED_ENV, function (): void {
        expect(connectStorage())->toBe(1)->and(Artisan::output())->toContain('feature:add seaweedfs');
    }, storage: null);
});

test('a missing value stops a run nobody can answer', function (): void {
    fakeStorageServer();

    inStorageProject(SHARED_STORAGE, SHARED_ENV, function (): void {
        putenv('LARAKUBE_STORAGE_SECRET_KEY');
        connectStorage();
    });
})->throws(MissingFlagException::class);

test('the old files are deleted only when asked, and the outside bucket stays connected', function (): void {
    Process::fake([
        '*get configmap plex-registry*' => Process::result(output: (string) json_encode(['tenants' => ['shop' => ['db' => 'shop', 'db_service' => 'postgres', 's3_bucket' => 'shop', 's3_service' => 'seaweedfs']]])),
        '*' => Process::result(),
    ]);

    inStorageProject(['managed' => ['postgres', 'seaweedfs'], 'plex' => ['postgres']], '', function (string $dir): void {
        expect(Artisan::call('plex:leave', ['environment' => 'production', '--service' => ['storage'], '--context' => 'prod', '--force' => true, '--no-interaction' => true]))->toBe(0)
            ->and(ConfigData::loadFromFile($dir)->storesFilesOutside('production'))->toBeTrue();
    });

    Process::assertRan(fn ($p): bool => str_contains((string) $p->command, 's3.bucket.delete -name shop'));
});

test('sending the settings removes the shared storage login that would hide the new key', function (bool $outside): void {
    Process::fake(['*' => Process::result()]);

    inStorageProject($outside ? ['managed' => ['seaweedfs']] : ['managed' => ['seaweedfs'], 'plex' => ['seaweedfs']], "AWS_BUCKET=shop-files\nAWS_ACCESS_KEY_ID=new-key\nAWS_SECRET_ACCESS_KEY=new-secret\n", function (): void {
        Artisan::call('dotenv:push', ['environment' => 'production', '--context' => 'prod', '--json' => true]);
    });

    $removed = fn ($p): bool => str_contains((string) $p->command, 'delete secret storage-login');
    $outside ? Process::assertRan($removed) : Process::assertDidntRun($removed);
})->with(['outside bucket' => true, 'shared storage' => false]);

test('joining the Commons again leaves files in their outside bucket', function (): void {
    Process::fake(['*' => Process::result()]);

    inStorageProject(['managed' => ['seaweedfs']], 'AWS_ENDPOINT='.CONNECT_R2, function (string $dir): void {
        Artisan::call('plex:join', ['environment' => 'production', '--context' => 'prod', '--no-interaction' => true]);

        expect(ConfigData::loadFromFile($dir)->getPlex('production'))->not->toContain('seaweedfs')
            ->and((string) file_get_contents("{$dir}/.env.production"))->toContain('AWS_ENDPOINT='.CONNECT_R2);
    });
});

test('an app whose S3 client needs a setting for Cloudflare R2 is told so', function (string $framework, ?string $setting): void {
    fakeStorageServer();

    inStorageProject(SHARED_STORAGE, SHARED_ENV, function () use ($setting): void {
        expect(connectStorage())->toBe(0);
        $setting === null
            ? expect(Artisan::output())->not->toContain('Before you send them')
            : expect(Artisan::output())->toContain('Before you send them', $setting);

        connectStorage(['--endpoint' => 'https://s3.eu-west-1.amazonaws.com']);
        expect(Artisan::output())->not->toContain('Before you send them');
    }, $framework);
})->with([
    'Spring Boot' => ['springboot', 'chunkedEncodingEnabled(false)'],
    '.NET' => ['dotnet', 'DisablePayloadSigning'],
    'Laravel' => ['laravel', null],
]);

test('the region follows the provider', function (string $endpoint, string $region): void {
    expect(OutsideBucket::regionFor($endpoint))->toBe($region);
})->with([
    [CONNECT_R2, 'auto'],
    ['https://s3.ap-southeast-1.amazonaws.com', 'ap-southeast-1'],
    ['https://s3.amazonaws.com', 'us-east-1'],
    ['https://s3.us-west-004.backblazeb2.com', 'us-west-004'],
    ['https://sgp1.digitaloceanspaces.com', 'sgp1'],
]);
