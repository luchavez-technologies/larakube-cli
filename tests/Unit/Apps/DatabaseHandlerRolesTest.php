<?php

use LaraKube\AppSchema\AppSchema;
use LaraKube\AppSchema\AppSpec;
use App\Apps\Commons\CommonsRequest;
use App\Apps\Commons\DatabaseHandler;
use App\Services\Databases\LoginOwner;
use App\Services\Databases\LoginResult;
use App\Services\PlexService;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

function databaseRolesSpec(string $database): AppSpec
{
    $digest = 'sha256:'.str_repeat('b', 64);

    return AppSpec::fromYaml(<<<YAML
schema: 1
name: Windmill
slug: windmill
version: 1.0.0
category: development
description: Roles
namespace: larakube-shared
images:
  windmill:
    repository: example/windmill
    tag: 1.0.0
    digest: {$digest}
requires:
{$database}
manifests:
  - file: manifests/windmill.yaml
YAML);
}

function databaseRolesRequest(AppSpec $spec, string $service = 'postgres'): CommonsRequest
{
    return new CommonsRequest(new PlexService, $spec, 'database', $service, 'larakube-shared', 'jobs-example-com', false);
}

function databaseRolesHandler(): DatabaseHandler
{
    return new DatabaseHandler(fn (): LoginResult => LoginResult::ok(LoginOwner::CLUSTER));
}

function databaseRolesErrors(string $database): array
{
    return app(AppSchema::class)->validate(databaseRolesSpec($database), requireDigests: false)->errors;
}

test('declared roles are created without login when missing and granted to the app\'s own login', function (): void {
    Process::fake(['*' => Process::result()]);

    databaseRolesHandler()->allocate(databaseRolesRequest(databaseRolesSpec("  database:\n    engines: [postgres]\n    roles: [windmill_admin, windmill_user]")));

    Process::assertRan(function (PendingProcess $process): bool {
        $sql = (string) $process->input;

        return str_contains($process->command, "exec -i -n larakube-plex deploy/postgres -- sh -c 'psql -U postgres -v ON_ERROR_STOP=1'")
            && str_contains($sql, 'CREATE ROLE "windmill_admin" NOLOGIN')
            && str_contains($sql, "IF (SELECT rolcanlogin OR rolsuper FROM pg_roles WHERE rolname = 'windmill_admin') THEN RAISE EXCEPTION")
            && str_contains($sql, 'GRANT "windmill_admin" TO "windmill_jobs_example_com";')
            && str_contains($sql, 'GRANT "windmill_user" TO "windmill_jobs_example_com";');
    });
});

test('an app without roles runs no SQL of its own', function (): void {
    Process::fake(['*' => Process::result()]);

    databaseRolesHandler()->allocate(databaseRolesRequest(databaseRolesSpec("  database:\n    engines: [postgres]")));

    Process::assertNotRan(fn (PendingProcess $process): bool => str_contains($process->command, 'psql'));
});

test('a refused grant stops the install and says which roles', function (): void {
    Process::fake([
        '*psql*' => Process::result(errorOutput: 'ERROR:  role windmill_admin can log in, so it is not granted', exitCode: 3),
        '*' => Process::result(),
    ]);

    databaseRolesHandler()->allocate(databaseRolesRequest(databaseRolesSpec("  database:\n    engines: [postgres]\n    roles: [windmill_admin]")));
})->throws(RuntimeException::class, "Granting the Postgres roles windmill_admin to 'windmill_jobs_example_com' failed: ERROR:  role windmill_admin can log in");

test('roles need Postgres only, and every name must start with the app\'s slug', function (): void {
    expect(databaseRolesErrors("  database:\n    engines: [postgres, mysql]\n    roles: [windmill_admin]"))
        ->toContain('requires.database.roles needs Postgres only: use requires.database with engines: [postgres].')
        ->and(databaseRolesErrors("  database:\n    engines: [postgres]\n    roles: [pg_read_all_data, windmill_ok]"))
        ->toContain("requires.database.roles names are lower-case letters, digits and _, starting with 'windmill_': \"pg_read_all_data\".")
        ->not->toContain("requires.database.roles names are lower-case letters, digits and _, starting with 'windmill_': \"windmill_ok\".")
        ->and(databaseRolesErrors("  database:\n    engines: [postgres]\n    roles: []"))
        ->toContain('requires.database.roles must be a non-empty list of role names.');
});
