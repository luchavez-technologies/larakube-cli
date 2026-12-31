<?php

namespace App\Enums;

use App\Contracts\AsDependency;
use App\Contracts\HasArtisanCommands;
use App\Contracts\HasCommandOptions;
use App\Contracts\HasComposerDependencies;
use App\Contracts\HasDockerImage;
use App\Contracts\HasEnvironmentVariables;
use App\Contracts\HasHiddenComponents;
use App\Contracts\HasHosts;
use App\Contracts\HasKubernetesFiles;
use App\Contracts\HasLabel;
use App\Contracts\HasLifecycleHooks;
use App\Contracts\HasPodName;
use App\Contracts\HasSelectOptions;
use App\Contracts\PlexProvisionable;
use App\Contracts\RemovableWhenManaged;
use App\Contracts\RequiresPhpExtensions;
use App\Data\ConfigData;
use App\Traits\GeneratesProjectInfrastructure;
use App\Traits\ProvidesCommandOptions;
use App\Traits\ProvidesSelectOptions;

enum DatabaseDriver: string implements AsDependency, HasArtisanCommands, HasCommandOptions, HasComposerDependencies, HasDockerImage, HasEnvironmentVariables, HasHiddenComponents, HasHosts, HasKubernetesFiles, HasLabel, HasLifecycleHooks, HasPodName, HasSelectOptions, PlexProvisionable, RemovableWhenManaged, RequiresPhpExtensions
{
    use GeneratesProjectInfrastructure, ProvidesCommandOptions, ProvidesSelectOptions;

    /** What a tenant allocation prints when the Commons Postgres has no pgvector to turn on. */
    public const PGVECTOR_MISSING = 'larakube: pgvector is not available on this Postgres';

    /** Plain Postgres. Debian trixie, like the pgvector image below. */
    public const POSTGRES_IMAGE = 'postgres:17.12';

    /**
     * Postgres with the pgvector extension's files added (built FROM
     * postgres:17-trixie). Pinned to the same major and Debian release as
     * POSTGRES_IMAGE, so a data folder moves between the two with no dump and
     * no reindex. The extension does nothing until `CREATE EXTENSION vector`.
     */
    public const PGVECTOR_IMAGE = 'pgvector/pgvector:0.8.7-pg17-trixie';

    private const SELF_HOSTED_PASSWORD = 'larakubesecretpassword';

    public function getPodName(?ConfigData $config = null): string
    {
        return $this->value;
    }

    public function getLabel(): ?string
    {
        return match ($this) {
            self::MYSQL => 'MySQL',
            self::MARIADB => 'MariaDB',
            self::POSTGRESQL => 'PostgreSQL',
            self::MONGODB => 'MongoDB',
            self::SQLITE => 'SQLite (Local File)',
        };
    }

    public function isHidden(?ConfigData $config = null): bool
    {
        return $this === self::SQLITE && $config?->getServerVariation() === ServerVariation::FRANKENPHP;
    }

    public static function getCommandOptionArrays(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[] = [
                'name' => $case->value,
                'description' => "Use {$case->getLabel()} database",
            ];
        }

        return $options;
    }

    public static function getDatabases(bool $asValues = false): array
    {
        $databases = [];

        foreach (self::cases() as $case) {
            $databases[] = $asValues ? $case->value : $case;
        }

        return $databases;
    }

    public function updateK8s(ConfigData $config): void
    {
        if ($this === self::SQLITE) {
            return;
        }

        $k8sPath = $config->getK8sPath();

        // Write workload
        $viewName = $this->getWorkloadViewName();
        $dest = $this->getWorkloadYamlDestination();
        if (! $config->isLocked(".infrastructure/k8s/{$dest}")) {
            $content = view($viewName, ['config' => $config, 'driver' => $this])->render();
            file_put_contents("$k8sPath/{$dest}", $content);
        }

        // Write volumes
        if ($viewName = $this->getStorageViewName()) {
            $storageDest = $this->getStorageYamlDestination();

            foreach ($config->getEnvironments() as $env) {
                // Skip envs where this service is externally managed — it has
                // no in-cluster volumes there (a delete-patch removes the
                // workload instead).
                if (in_array($this->value, $config->getExternallyHosted($env), true)) {
                    continue;
                }
                $dest = "overlays/$env/{$storageDest}";
                if (! $config->isLocked(".infrastructure/k8s/{$dest}")) {
                    $vols = view($viewName, ['config' => $config, 'driver' => $this, 'environment' => $env])->render();
                    file_put_contents("$k8sPath/{$dest}", $vols);
                }
            }
        }

        // Write for local only
        if ($viewName = $this->getPatchViewName()) {
            $dest = $this->getPatchYamlDestination();
            if (! $config->isLocked(".infrastructure/k8s/{$dest}")) {
                $patch = view($viewName, ['config' => $config, 'driver' => $this])->render();
                file_put_contents("$k8sPath/{$dest}", $patch);
            }
        }
    }

    public function getWorkloadViewName(): ?string
    {
        return match ($this) {
            self::MYSQL => 'k8s.mysql.deployment',
            self::MARIADB => 'k8s.mariadb.deployment',
            self::POSTGRESQL => 'k8s.postgres.deployment',
            self::MONGODB => 'k8s.mongodb.deployment',
            self::SQLITE => null,
        };
    }

    public function getWorkloadYamlDestination(): ?string
    {
        return match ($this) {
            self::MYSQL => 'base/mysql-deployment.yaml',
            self::MARIADB => 'base/mariadb-deployment.yaml',
            self::POSTGRESQL => 'base/postgres-deployment.yaml',
            self::MONGODB => 'base/mongodb-deployment.yaml',
            self::SQLITE => null,
        };
    }

    public function getNetworkViewName(): ?string
    {
        return null;
    }

    public function getNetworkYamlDestination(): ?string
    {
        return null;
    }

    public function getStorageViewName(): ?string
    {
        return match ($this) {
            self::MYSQL => 'k8s.mysql.volumes',
            self::MARIADB => 'k8s.mariadb.volumes',
            self::POSTGRESQL => 'k8s.postgres.volumes',
            self::MONGODB => 'k8s.mongodb.volumes',
            default => null,
        };
    }

    public function getStorageYamlDestination(): ?string
    {
        return match ($this) {
            self::MYSQL => 'mysql-volumes.yaml',
            self::MARIADB => 'mariadb-volumes.yaml',
            self::POSTGRESQL => 'postgres-volumes.yaml',
            self::MONGODB => 'mongodb-volumes.yaml',
            default => null,
        };
    }

    public function getPatchViewName(): ?string
    {
        return match ($this) {
            self::MYSQL => 'k8s.mysql.patch',
            self::MARIADB => 'k8s.mariadb.patch',
            self::POSTGRESQL => 'k8s.postgres.patch',
            default => null,
        };
    }

    public function getPatchYamlDestination(): ?string
    {
        return match ($this) {
            self::MYSQL => 'overlays/local/mysql-patch.yaml',
            self::MARIADB => 'overlays/local/mariadb-patch.yaml',
            self::POSTGRESQL => 'overlays/local/postgres-patch.yaml',
            default => null,
        };
    }

    public function getK8sDeploymentArgs(): string
    {
        return '';
    }

    public function getManifestFiles(?ConfigData $config = null): array
    {
        $manifests = match ($this) {
            self::MYSQL => [
                'base' => ['mysql-deployment.yaml'],
                'local' => ['mysql-volumes.yaml'],
                'cloud' => ['mysql-volumes.yaml'],
                'patches' => ['mysql-patch.yaml'],
            ],
            self::MARIADB => [
                'base' => ['mariadb-deployment.yaml'],
                'local' => ['mariadb-volumes.yaml'],
                'cloud' => ['mariadb-volumes.yaml'],
                'patches' => ['mariadb-patch.yaml'],
            ],
            self::POSTGRESQL => [
                'base' => ['postgres-deployment.yaml'],
                'local' => ['postgres-volumes.yaml'],
                'cloud' => ['postgres-volumes.yaml'],
                'patches' => ['postgres-patch.yaml'],
            ],
            self::MONGODB => [
                'base' => ['mongodb-deployment.yaml'],
                'local' => ['mongodb-volumes.yaml'],
                'cloud' => ['mongodb-volumes.yaml'],
            ],
            self::SQLITE => [],
        };

        return $manifests;
    }

    public function getManagedResources(ConfigData $config): array
    {
        if ($this === self::SQLITE) {
            return [];
        }

        $name = $this->getPodName($config);

        return [
            ['kind' => 'Deployment', 'name' => $name],
            ['kind' => 'Service', 'name' => $name],
        ];
    }

    public function getDockerImage(?ConfigData $config = null): string
    {
        return match ($this) {
            self::MYSQL => 'mysql:8.4',
            self::MARIADB => 'mariadb:11.8',
            self::POSTGRESQL => ($config?->hasFeature(LaravelFeature::AI)) ? self::PGVECTOR_IMAGE : self::POSTGRES_IMAGE,
            self::MONGODB => 'mongo:7.0',
            self::SQLITE => '',
        };
    }

    public function getEnvironmentVariables(?ConfigData $config = null, string $environment = 'local'): array
    {
        return array_merge(
            $this->getPublicEnvironmentVariables($config, $environment),
            $this->getSecretEnvironmentVariables($config, $environment),
        );
    }

    public function getPublicEnvironmentVariables(?ConfigData $config = null, string $environment = 'local'): array
    {
        if ($this === self::SQLITE) {
            return [
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => '/var/lib/larakube/database.sqlite',
                'AUTORUN_LARAVEL_MIGRATION_SKIP_DB_CHECK' => 'true',
            ];
        }

        $envs = [
            'DB_CONNECTION' => $this->dbConnection(),
            'DB_HOST' => $config ? $config->getInternalFqdn($this, $environment) : $this->dbHost(),
            'DB_PORT' => (string) $this->dbPort(),
            'DB_DATABASE' => 'laravel',
            'DB_USERNAME' => $this->dbUsername(),
        ];

        if ($this === self::MONGODB) {
            $envs['AUTORUN_LARAVEL_MIGRATION_SKIP_DB_CHECK'] = 'true';
        }

        return $envs;
    }

    public function getSecretEnvironmentVariables(?ConfigData $config = null, string $environment = 'local'): array
    {
        if ($this === self::SQLITE) {
            return $config?->framework?->usesDatabaseUrl()
                ? ['DATABASE_URL' => $this->connectionUrl('', '', '', '')]
                : [];
        }

        $envs = [
            'DB_PASSWORD' => self::SELF_HOSTED_PASSWORD,
        ];

        if ($config?->framework?->usesDatabaseUrl()) {
            $public = $this->getPublicEnvironmentVariables($config, $environment);
            $envs['DATABASE_URL'] = $this->connectionUrl(
                (string) ($public['DB_USERNAME'] ?? ''),
                self::SELF_HOSTED_PASSWORD,
                (string) ($public['DB_HOST'] ?? $this->dbHost()),
                (string) ($public['DB_DATABASE'] ?? 'laravel'),
            ) ?? '';
        }

        if ($this === self::MONGODB) {
            $host = $config ? $config->getInternalFqdn($this, $environment) : 'mongodb';
            $envs['DB_URI'] = "mongodb://root:larakubesecretpassword@{$host}:27017/laravel?authSource=admin";
        }

        return $envs;
    }

    public function getHosts(ConfigData $config, string $environment = 'local'): array
    {
        // Databases publish no ingress host of their own. Admin consoles are no
        // longer per-project — they're the shared CompanionDriver apps in
        // larakube-companions (phpmyadmin.kube, etc.), surfaced via ManagesCompanions,
        // not a `mariadb.<project>.kube` route here. See showCompanionAccess().
        return [];
    }

    /**
     * Database consoles aren't user-overrideable — they're either the
     * baked-in local .kube domains or absent (in cloud envs).
     */
    public function getHostServices(): array
    {
        return [];
    }

    public function getDependencyConfig(ConfigData $config): array
    {
        if ($this === self::SQLITE) {
            return [];
        }

        return [$this->dbHost() => $this->dbPort()];
    }

    public function dbConnection(): string
    {
        return match ($this) {
            self::MYSQL, self::MARIADB => 'mysql',
            self::POSTGRESQL => 'pgsql',
            self::MONGODB => 'mongodb',
            self::SQLITE => 'sqlite',
        };
    }

    public function dbHost(): string
    {
        return $this->getPodName();
    }

    public function dbPort(): int
    {
        return match ($this) {
            self::MYSQL, self::MARIADB => 3306,
            self::POSTGRESQL => 5432,
            self::MONGODB => 27017,
            self::SQLITE => 0,
        };
    }

    public function dbUsername(): ?string
    {
        return match ($this) {
            self::MYSQL, self::MARIADB => 'laravel',
            self::POSTGRESQL => 'postgres',
            self::MONGODB => 'root',
            self::SQLITE => null,
            default => null,
        };
    }

    public function databaseUrlScheme(): ?string
    {
        return match ($this) {
            self::MYSQL, self::MARIADB => 'mysql',
            self::POSTGRESQL => 'postgresql',
            default => null,
        };
    }

    public function connectionUrl(string $username, string $password, string $host, string $database): ?string
    {
        if ($this === self::SQLITE) {
            return 'file:./storage/database.sqlite';
        }

        $scheme = $this->databaseUrlScheme();
        if ($scheme === null) {
            return null;
        }

        return sprintf(
            '%s://%s:%s@%s:%d/%s',
            $scheme,
            rawurlencode($username),
            rawurlencode($password),
            $host,
            $this->dbPort(),
            rawurlencode($database),
        );
    }

    public function connectionUrlTemplate(string $host, string $database): ?string
    {
        $scheme = $this->databaseUrlScheme();
        if ($scheme === null) {
            return null;
        }

        return sprintf(
            '%s://{{ .username }}:{{ .password }}@%s:%d/%s',
            $scheme,
            $host,
            $this->dbPort(),
            rawurlencode($database),
        );
    }

    public function isExternal(): bool
    {
        return $this !== self::SQLITE;
    }

    /**
     * Shell command (intended to run inside this driver's pod via kubectl exec)
     * that idempotently creates a test database. Returns null for drivers where
     * `larakube test --with-db` doesn't apply (SQLite uses :memory:; MongoDB
     * auto-creates collections on first write).
     *
     * Returned command uses the DB pod's own credentials env vars
     * (POSTGRES_USER for Postgres superuser, MYSQL_ROOT_PASSWORD for MySQL root).
     * Wrap with `sh -c "..."` when invoking — relies on shell pipe/||/$VAR.
     */
    public function getTestDatabaseProvisionCommand(string $testDbName): ?string
    {
        return match ($this) {
            self::MYSQL, self::MARIADB => sprintf(
                'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e \'CREATE DATABASE IF NOT EXISTS `%s`\'',
                $testDbName,
            ),
            self::POSTGRESQL => sprintf(
                'PGPASSWORD="$POSTGRES_PASSWORD" psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -tAc "SELECT 1 FROM pg_database WHERE datname=\'%s\'" | grep -q 1 || PGPASSWORD="$POSTGRES_PASSWORD" createdb -U "$POSTGRES_USER" "%s"',
                $testDbName,
                $testDbName,
            ),
            default => null,
        };
    }

    public function getComposerDependencies(?ConfigData $context = null): array
    {
        return match ($this) {
            self::MONGODB => ['mongodb/laravel-mongodb'],
            default => [],
        };
    }

    public function getPhpExtensions(): array
    {
        return match ($this) {
            self::MONGODB => ['mongodb'],
            default => [],
        };
    }

    public function onPostInstall(string $projectPath, ?ConfigData $context = null): void
    {
        // Skipped when the Commons owns this driver: plex:join already wrote the
        // tenant values, and this would overwrite them with a project-namespace
        // pod that the overlay's delete-patch has removed. The rest of this hook
        // still runs — it is not env wiring.
        if (! $context?->isPlexBacked($this, 'local')) {
            $this->syncEnvFile($projectPath, $this->getEnvironmentVariables($context));
        }

        if ($this === self::MONGODB) {
            $configPath = "$projectPath/config/database.php";
            if (file_exists($configPath)) {
                $content = file_get_contents($configPath);

                if (! str_contains($content, "'mongodb'")) {
                    $stub = "
        'mongodb' => [
            'driver' => 'mongodb',
            'dsn' => env('DB_URI', 'mongodb://127.0.0.1:27017/laravel'),
            'database' => env('DB_DATABASE', 'laravel'),
        ],\n";

                    // Inject before sqlsrv or before the end of the connections array
                    if (str_contains($content, "'sqlsrv' => [")) {
                        $content = str_replace("'sqlsrv' => [", $stub."\n        'sqlsrv' => [", $content);
                    } else {
                        // Fallback: search for the end of the connections array
                        $content = preg_replace("/('connections' => \[.*?)(\n\s+\])/s", "$1$stub$2", $content);
                    }

                    file_put_contents($configPath, $content);
                }
            }
        }
    }

    public function getPostInstallInstructions(?ConfigData $config = null): array
    {
        return match ($this) {
            self::MONGODB => [
                'MongoDB is a schema-less document store. Integration with Laravel requires specific code changes:',
                '1. IMPORTANT: Follow the Official Guide: https://www.mongodb.com/docs/drivers/php/laravel-mongodb/current/',
                '2. Remove positional methods like "->after(\'column\')" from all migration files.',
                '3. Update your Models (including User.php) to extend "MongoDB\Laravel\Eloquent\Model".',
                '4. Ensure your Authenticatable models (User.php) use "MongoDB\Laravel\Auth\User" as a base.',
            ],
            default => [],
        };
    }

    public function getCommandOption(): ?string
    {
        return match ($this) {
            self::MYSQL => 'mysql',
            self::MARIADB => 'mariadb',
            self::POSTGRESQL => 'postgres',
            self::MONGODB => 'mongodb',
            self::SQLITE => 'sqlite',
        };
    }

    public function getArtisanCommands(?ConfigData $context = null): array
    {
        return [];
    }

    public function isPlexReady(): bool
    {
        // Relational engines wired as Commons database backends (per-tenant
        // database + login via commonsTenantSql). MongoDB is mapped but not wired.
        return match ($this) {
            self::POSTGRESQL, self::MYSQL, self::MARIADB => true,
            default => false,
        };
    }

    /**
     * SQL that idempotently provisions a tenant's database + login in the shared
     * Commons, piped to this engine's admin client (commonsAdminClient). $db/$user
     * are pre-sanitized identifiers; the password is engine-escaped. Null for
     * engines that aren't a relational Commons backend (SQLite is a local file;
     * MongoDB auto-creates and isn't wired). `$withVector` also turns on
     * pgvector in a Postgres tenant's database (Laravel AI): the extension is not
     * trusted, so the tenant cannot create it and the admin does it here. Pure.
     */
    public function commonsTenantSql(string $db, string $user, ?string $password, bool $withVector = false): ?string
    {
        return match ($this) {
            self::POSTGRESQL => $this->postgresCommonsCreateSql($db, $user, $password, $withVector),
            self::MYSQL, self::MARIADB => $this->mysqlCommonsCreateSql($db, $user, $password),
            default => null,
        };
    }

    /**
     * SQL that drops a tenant's database + login (the plex:leave teardown).
     * Mirrors commonsTenantSql. Null for non-relational engines. Pure.
     */
    public function commonsDropSql(string $db, string $user): ?string
    {
        return match ($this) {
            self::POSTGRESQL => implode("\n", [
                // FORCE closes connections and drops in one step: a pooled
                // app can't reconnect in between and block the drop.
                "DROP DATABASE IF EXISTS \"{$db}\" WITH (FORCE);",
                "DROP ROLE IF EXISTS \"{$user}\";",
            ]),
            self::MYSQL, self::MARIADB => implode("\n", [
                "DROP DATABASE IF EXISTS `{$db}`;",
                "DROP USER IF EXISTS '{$user}'@'%';",
                'FLUSH PRIVILEGES;',
            ]),
            default => null,
        };
    }

    /**
     * The in-pod client that reads tenant SQL on stdin. Intended to be invoked as
     * `kubectl exec -i deploy/<value> -- sh -c '<this>' < tenant.sql` so the pod's
     * shell expands the password env var. Postgres connects as the local-socket
     * superuser (trust), so it needs no password.
     */
    public function commonsAdminClient(): string
    {
        return match ($this) {
            self::POSTGRESQL => 'psql -U postgres -v ON_ERROR_STOP=1',
            self::MYSQL => 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD"',
            self::MARIADB => 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD"',
            default => '',
        };
    }

    /**
     * Dump the self-hosted pod's application database to stdout (used by
     * plex:migrate). The self-hosted app DB is always named "laravel"; env vars
     * (MYSQL_ROOT_PASSWORD / POSTGRES_PASSWORD) are expanded by the pod's shell.
     */
    public function selfHostedDumpCommand(): string
    {
        return match ($this) {
            self::POSTGRESQL => 'pg_dump -U postgres --no-owner --clean --if-exists laravel',
            self::MYSQL => 'mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" laravel',
            self::MARIADB => 'mariadb-dump -uroot -p"$MYSQL_ROOT_PASSWORD" laravel',
            default => '',
        };
    }

    /**
     * Restore a SQL dump (piped on stdin) into a specific database in the Commons
     * pod. $targetDb is the tenant identifier (already created via commonsTenantSql).
     * $password authenticates AS that tenant for Postgres — restoring as the
     * admin superuser would leave every table the dump creates owned by
     * "postgres" instead of the tenant role, even though
     * postgresCommonsCreateSql() already makes the tenant own the database and
     * public schema: schema ownership doesn't extend to objects a DIFFERENT
     * role's CREATE TABLE statement produces inside it. The tenant's own app
     * connection (a different role again) would then get "permission denied"
     * on its own tables. MySQL/MariaDB have no such gap — GRANT-based
     * privileges apply to any table in the database regardless of who
     * created it, so those two ignore $password and keep using root.
     */
    public function commonsRestoreCommand(string $targetDb, string $password): string
    {
        $db = escapeshellarg($targetDb);
        $role = escapeshellarg($targetDb); // db name === tenant login role, see postgresCommonsCreateSql()

        return match ($this) {
            // -h forces TCP/password auth — the local socket's peer auth would
            // try to match the container's OS user (postgres), not this role.
            self::POSTGRESQL => 'PGPASSWORD='.escapeshellarg($password)." psql -U {$role} -h 127.0.0.1 -v ON_ERROR_STOP=1 -d {$db}",
            self::MYSQL => "mysql -uroot -p\"\$MYSQL_ROOT_PASSWORD\" {$db}",
            self::MARIADB => "mariadb -uroot -p\"\$MYSQL_ROOT_PASSWORD\" {$db}",
            default => '',
        };
    }

    /**
     * Restore a SQL dump (piped on stdin) into the SELF-HOSTED pod's own
     * "laravel" database — the inverse of selfHostedDumpCommand(), used by
     * plex:leave --restore to copy Commons data back after rejoining a
     * self-hosted pod. Same fixed db name selfHostedDumpCommand assumes.
     */
    public function selfHostedRestoreCommand(): string
    {
        return match ($this) {
            self::POSTGRESQL => 'psql -U postgres -v ON_ERROR_STOP=1 -d laravel',
            self::MYSQL => 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" laravel',
            self::MARIADB => 'mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" laravel',
            default => '',
        };
    }

    /**
     * SQL prepended to a dump before it is replayed into an EXISTING database.
     *
     * Two problems, one preamble, Postgres only:
     *
     * 1. `pg_dump --no-owner` emits no DROP statements, so replaying it into a
     *    populated database fails on the first CREATE TABLE ("already exists").
     *    Clearing the schema is the only way to make an already-taken archive
     *    restorable — adding --clean to the dump would only help future ones.
     *
     * 2. Objects are owned by whoever creates them, and Commons tenants own
     *    their own schema (see postgresCommonsCreateSql). Restoring as the
     *    superuser would leave every table owned by `postgres`, and the app —
     *    which logs in as the tenant role — would get "permission denied" on
     *    its own data. SET ROLE hands the session to the tenant for the rest of
     *    the replay, without needing the tenant's password.
     *
     * MySQL and MariaDB need neither: mysqldump emits DROP TABLE IF EXISTS by
     * default, and their privileges are GRANT-based on the database rather than
     * per-object ownership.
     *
     * The database name IS the tenant role name — see postgresCommonsCreateSql.
     */
    public function commonsRestorePreamble(string $db): string
    {
        return match ($this) {
            self::POSTGRESQL => implode("\n", [
                'DROP SCHEMA IF EXISTS public CASCADE;',
                "CREATE SCHEMA public AUTHORIZATION \"{$db}\";",
                "SET ROLE \"{$db}\";",
                '',
            ]),
            default => '',
        };
    }

    /**
     * The in-pod command that loads a SQL dump (piped on stdin) back into an
     * existing Commons database, as the admin — the exact inverse of
     * commonsBackupCommand(), which dumps as the admin too.
     *
     * Distinct from commonsRestoreCommand() above: that one connects as the
     * tenant role so Postgres object ownership lands on the tenant, which is
     * what plex:join needs. A backup dump is taken with --no-owner and restored
     * by an operator during an incident, when the tenant password is exactly
     * the sort of thing that may not be to hand.
     */
    public function commonsAdminRestoreCommand(string $db): string
    {
        return match ($this) {
            // ON_ERROR_STOP is load-bearing: without it psql prints errors,
            // continues, and still exits 0 — a failed restore reporting success.
            //
            // --single-transaction matters just as much, because the preamble
            // DROPs the schema before the dump repopulates it. Statement-level
            // autocommit would leave a failure halfway through as an emptied
            // database with no way back; inside one transaction the DROP rolls
            // back too, so a failed restore leaves the app exactly as it was.
            self::POSTGRESQL => "psql -U postgres -v ON_ERROR_STOP=1 --single-transaction -d {$db}",
            self::MYSQL => "mysql -uroot -p\"\$MYSQL_ROOT_PASSWORD\" {$db}",
            self::MARIADB => "mariadb -uroot -p\"\$MYSQL_ROOT_PASSWORD\" {$db}",
            default => '',
        };
    }

    /**
     * The in-pod command that dumps a tenant database to stdout (the plex:leave
     * safety backup). $db is a sanitized identifier. Same sh -c invocation as
     * commonsAdminClient so the password env var expands in the pod.
     */
    /**
     * Dump one tenant's database as that tenant's own login, over the network: how a renter's
     * backup reads its apps' databases without any access to the Commons pod. Reads DB_HOST,
     * DB_PORT, DB_USER, DB_NAME and DB_PASSWORD from the environment; writes SQL to stdout.
     * Postgres drops and recreates what it restores and leaves owners and grants out, so the
     * same login can restore it into its own database.
     */
    public function tenantDumpCommand(): string
    {
        return match ($this) {
            self::POSTGRESQL => 'PGPASSWORD="$DB_PASSWORD" pg_dump -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$DB_NAME" --clean --if-exists --no-owner --no-privileges',
            self::MYSQL => 'MYSQL_PWD="$DB_PASSWORD" mysqldump -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" --single-transaction --routines --no-tablespaces "$DB_NAME"',
            self::MARIADB => 'MYSQL_PWD="$DB_PASSWORD" mariadb-dump -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" --single-transaction --routines --no-tablespaces "$DB_NAME"',
            default => '',
        };
    }

    /**
     * SQL that empties an app's database before its dump is loaded, so a restore leaves it as
     * it was at backup time rather than the backup plus whatever was created since. It drops
     * only what the app's own login owns. On Postgres it runs in the same transaction as the
     * load, so a failed restore changes nothing.
     */
    public function tenantResetSql(): string
    {
        $owned = 'pg_get_userbyid(%s) = current_user';

        return match ($this) {
            self::POSTGRESQL => implode("\n", [
                'DO $larakube$ DECLARE r record; BEGIN',
                "  FOR r IN SELECT n.nspname FROM pg_namespace n WHERE n.nspname <> 'public' AND ".sprintf($owned, 'n.nspowner').' LOOP',
                "    EXECUTE format('DROP SCHEMA %I CASCADE', r.nspname);",
                '  END LOOP;',
                "  FOR r IN SELECT c.relname, c.relkind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p', 'v', 'm', 'f') AND ".sprintf($owned, 'c.relowner').' LOOP',
                "    EXECUTE format('DROP %s IF EXISTS public.%I CASCADE', CASE r.relkind WHEN 'v' THEN 'VIEW' WHEN 'm' THEN 'MATERIALIZED VIEW' WHEN 'f' THEN 'FOREIGN TABLE' ELSE 'TABLE' END, r.relname);",
                '  END LOOP;',
                "  FOR r IN SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relkind = 'S' AND ".sprintf($owned, 'c.relowner').' LOOP',
                "    EXECUTE format('DROP SEQUENCE IF EXISTS public.%I CASCADE', r.relname);",
                '  END LOOP;',
                "  FOR r IN SELECT p.oid::regprocedure AS routine FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'public' AND ".sprintf($owned, 'p.proowner').' LOOP',
                "    EXECUTE format('DROP ROUTINE IF EXISTS %s CASCADE', r.routine);",
                '  END LOOP;',
                "  FOR r IN SELECT t.typname FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace WHERE n.nspname = 'public' AND t.typtype IN ('e', 'c', 'd', 'r') AND ".sprintf($owned, 't.typowner').' AND NOT EXISTS (SELECT 1 FROM pg_class c WHERE c.reltype = t.oid) LOOP',
                "    EXECUTE format('DROP TYPE IF EXISTS public.%I CASCADE', r.typname);",
                '  END LOOP;',
                'END $larakube$;',
            ])."\n",
            self::MYSQL, self::MARIADB => implode("\n", [
                'SET FOREIGN_KEY_CHECKS = 0;',
                'SET SESSION group_concat_max_len = 1048576;',
                ...array_merge(...array_map(fn (string $kind): array => [
                    "SELECT GROUP_CONCAT(CONCAT('`', REPLACE(table_name, '`', '``'), '`')) INTO @larakube_drop FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = '".($kind === 'VIEW' ? 'VIEW' : 'BASE TABLE')."';",
                    "SET @larakube_drop = IF(@larakube_drop IS NULL, 'DO 0', CONCAT('DROP {$kind} IF EXISTS ', @larakube_drop));",
                    'PREPARE larakube_drop FROM @larakube_drop;',
                    'EXECUTE larakube_drop;',
                    'DEALLOCATE PREPARE larakube_drop;',
                ], ['VIEW', 'TABLE'])),
                'SET FOREIGN_KEY_CHECKS = 1;',
            ])."\n",
            default => '',
        };
    }

    /** Load SQL from stdin into one tenant's database as its own login. Same environment as tenantDumpCommand(). */
    public function tenantRestoreCommand(): string
    {
        return match ($this) {
            self::POSTGRESQL => 'PGPASSWORD="$DB_PASSWORD" psql -v ON_ERROR_STOP=1 -q --single-transaction -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$DB_NAME"',
            self::MYSQL => 'MYSQL_PWD="$DB_PASSWORD" mysql -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" "$DB_NAME"',
            self::MARIADB => 'MYSQL_PWD="$DB_PASSWORD" mariadb -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" "$DB_NAME"',
            default => '',
        };
    }

    public function commonsBackupCommand(string $db): string
    {
        return match ($this) {
            self::POSTGRESQL => "pg_dump -U postgres --no-owner {$db}",
            self::MYSQL => "mysqldump -uroot -p\"\$MYSQL_ROOT_PASSWORD\" {$db}",
            self::MARIADB => "mariadb-dump -uroot -p\"\$MYSQL_ROOT_PASSWORD\" {$db}",
            default => '',
        };
    }

    /** Lists each database in the Commons pod with the bytes it holds, one per line. */
    public function commonsDatabaseSizesCommand(): string
    {
        return match ($this) {
            self::POSTGRESQL => <<<'SQL'
                psql -U postgres -tAc "select datname, pg_database_size(datname) from pg_database where datistemplate = false"
                SQL,
            self::MYSQL => <<<'SQL'
                mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -N -B -e "select table_schema, sum(data_length) from information_schema.tables group by table_schema"
                SQL,
            self::MARIADB => <<<'SQL'
                mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" -N -B -e "select table_schema, sum(data_length) from information_schema.tables group by table_schema"
                SQL,
            default => '',
        };
    }

    /**
     * List every non-system database in the Commons pod, one per line.
     *
     * The companion to commonsBackupCommand(): a backup that knows how to dump
     * a database but not how to find one is only useful on the driver whose
     * catalogue query happens to be hardcoded.
     */
    public function commonsListDatabasesCommand(): string
    {
        // Nowdocs: these carry both quote styles and a literal $VAR the pod's
        // shell must expand, so nothing here may be interpolated by PHP.
        return match ($this) {
            self::POSTGRESQL => <<<'SQL'
                psql -U postgres -tAc "select datname from pg_database where datistemplate = false and datname <> 'postgres'"
                SQL,
            self::MYSQL => <<<'SQL'
                mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -N -B -e "select schema_name from information_schema.schemata where schema_name not in ('mysql','information_schema','performance_schema','sys')"
                SQL,
            self::MARIADB => <<<'SQL'
                mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" -N -B -e "select schema_name from information_schema.schemata where schema_name not in ('mysql','information_schema','performance_schema','sys')"
                SQL,
            default => '',
        };
    }

    /**
     * Whether this engine ships a Commons dump/list pair the backup job can run.
     *
     * Not a claim that the others are un-backupable: SQLite is a file the volume
     * archive already captures, and MongoDB has mongodump. Neither is a Commons
     * engine (see isPlexReady()), so neither has a command defined here.
     */
    public function hasCommonsDumpCommand(): bool
    {
        return $this->commonsBackupCommand('x') !== '' && $this->commonsListDatabasesCommand() !== '';
    }

    public function commonsServiceName(): ?string
    {
        // The Commons service name IS the driver value — no remapping. SQLite is
        // a local file, never a shared service.
        return $this === self::SQLITE ? null : $this->value;
    }

    public function exporterImage(): ?string
    {
        return match ($this) {
            self::MYSQL, self::MARIADB => 'prom/mysqld-exporter:v0.15.1',
            self::POSTGRESQL => 'prometheuscommunity/postgres-exporter:v0.15.0',
            default => null,
        };
    }

    public function exporterPort(): int
    {
        return match ($this) {
            self::MYSQL, self::MARIADB => 9104,
            self::POSTGRESQL => 9187,
            default => 0,
        };
    }

    /**
     * Whether this engine has a connection pooler wired into the Commons.
     * See plans/active/commons-connection-pooling.md — MongoDB drivers pool
     * client-side (max_connections isn't the same constraint there) and
     * SQLite is a local file, so both are permanently false rather than a
     * future TODO.
     */
    public function supportsPooling(): bool
    {
        return match ($this) {
            self::POSTGRESQL => true,
            // MySQL/MariaDB: ProxySQL is the pick (MaxScale is BSL — see
            // oss-tools-licensing-audit.md), not wired until a MySQL/MariaDB
            // Commons actually exists.
            self::MYSQL, self::MARIADB, self::MONGODB, self::SQLITE => false,
        };
    }

    public function poolerImage(): ?string
    {
        return match ($this) {
            self::POSTGRESQL => 'edoburu/pgbouncer:v1.25.2-p0',
            default => null,
        };
    }

    public function poolerPort(): int
    {
        return match ($this) {
            self::POSTGRESQL => 6432,
            default => 0,
        };
    }

    /**
     * The Service name the pooler's own upstream connection (and any admin
     * tooling that must bypass the pool) targets — never the tenant-facing
     * `postgres` Service name, which the pooler occupies once enabled.
     */
    public function poolerPrimaryServiceName(): ?string
    {
        return match ($this) {
            self::POSTGRESQL => 'postgres-primary',
            default => null,
        };
    }

    public function poolerConfigView(): ?string
    {
        return match ($this) {
            self::POSTGRESQL => 'k8s.plex.pgbouncer-config',
            default => null,
        };
    }

    /**
     * Postgres: role first (the db is created OWNED BY it); the tenant owns its
     * database + the public schema so migrations can create tables (PG 15+ locks
     * `public` down for non-owners) — full per-tenant isolation, no shared grants.
     */
    private function postgresCommonsCreateSql(string $db, string $role, ?string $password, bool $withVector = false): string
    {
        // A null password means OpenBao owns it: create the role without one and never change it.
        $pw = $password === null ? null : str_replace("'", "''", $password);
        $create = $pw === null ? "CREATE ROLE \"{$role}\" LOGIN" : "CREATE ROLE \"{$role}\" LOGIN PASSWORD '{$pw}'";

        return implode("\n", array_filter([
            "DO \$\$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = '{$role}') THEN {$create}; END IF; END \$\$;",
            $pw === null ? null : "ALTER ROLE \"{$role}\" PASSWORD '{$pw}';",
            "SELECT 'CREATE DATABASE \"{$db}\" OWNER \"{$role}\"' WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = '{$db}')\\gexec",
            "ALTER DATABASE \"{$db}\" OWNER TO \"{$role}\";",
            "GRANT ALL PRIVILEGES ON DATABASE \"{$db}\" TO \"{$role}\";",
            "\\connect \"{$db}\"",
            "ALTER SCHEMA public OWNER TO \"{$role}\";",
            // Only when this Postgres ships pgvector: a Commons still on the
            // plain image would otherwise fail the whole allocation. The
            // notice tells the caller to update the Commons.
            $withVector
                ? "DO \$\$ BEGIN IF EXISTS (SELECT 1 FROM pg_available_extensions WHERE name = 'vector') THEN CREATE EXTENSION IF NOT EXISTS vector; ELSE RAISE NOTICE '".self::PGVECTOR_MISSING."'; END IF; END \$\$;"
                : null,
        ]));
    }

    /**
     * MySQL/MariaDB: create the database + a '%'-host login scoped to it
     * (GRANT ... ON `db`.*). Idempotent and re-asserts the password on re-run.
     * utf8mb4 for full Unicode. The engine caps user names at 32 chars — tenant
     * identifiers (app names) are short, but we truncate to stay valid.
     */
    private function mysqlCommonsCreateSql(string $db, string $user, ?string $password): string
    {
        // A null password means OpenBao owns it: a new user gets a throwaway password that
        // OpenBao replaces straight away, and an existing user's password is left alone.
        $owned = $password === null;
        $pw = addslashes($password ?? bin2hex(random_bytes(24)));
        $user = substr($user, 0, 32);

        return implode("\n", array_filter([
            "CREATE DATABASE IF NOT EXISTS `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;",
            "CREATE USER IF NOT EXISTS '{$user}'@'%' IDENTIFIED BY '{$pw}';",
            $owned ? null : "ALTER USER '{$user}'@'%' IDENTIFIED BY '{$pw}';",
            "GRANT ALL PRIVILEGES ON `{$db}`.* TO '{$user}'@'%';",
            'FLUSH PRIVILEGES;',
        ]));
    }

    case MYSQL = 'mysql';
    case MARIADB = 'mariadb';
    case POSTGRESQL = 'postgres';
    case MONGODB = 'mongodb';
    case SQLITE = 'sqlite';
}
