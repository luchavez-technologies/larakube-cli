<?php

namespace App\Enums;

use App\Contracts\HasLabel;
use App\Contracts\RequiresPhpExtensions;
use App\Data\ConfigData;
use App\Services\Scaffolding\BuilderImage;
use App\Support\HostNodeModules;
use LaraKube\AppSchema\Env\StoreEnv;
use LaraKube\Frameworks\Framework;
use LaraKube\Frameworks\Frameworks;
use LogicException;

enum AppFramework: string implements HasLabel, RequiresPhpExtensions
{
    public function getLabel(): string
    {
        if ($framework = $this->definition()) {
            return $framework->label;
        }

        return match ($this) {
            self::LARAVEL => 'Laravel',
            self::STATAMIC => 'Statamic',
            self::WORDPRESS => 'WordPress (Bedrock)',
            self::NEXTJS => 'Next.js',
            self::DJANGO => 'Django',
            self::FASTAPI => 'FastAPI',
            self::SPRINGBOOT => 'Spring Boot',
            self::DOTNET => '.NET Core',
            self::LARAVEL_GO => 'Laravel Go',
            self::NESTJS => 'NestJS',
            self::ADONISJS => 'AdonisJS',
            self::ASTRO => 'Astro',
            self::VITE => 'Vite',
            self::DOCUSAURUS => 'Docusaurus',
        };
    }

    /** One line on what the framework is for, shown on its card. */
    public function description(): string
    {
        if ($framework = $this->definition()) {
            return $framework->description;
        }

        return match ($this) {
            self::LARAVEL => 'A full PHP web app with a database and background queue.',
            self::STATAMIC => 'A flat-file or database CMS built on top of Laravel.',
            self::WORDPRESS => 'Modern WordPress with Composer and 12-factor configuration.',
            self::NEXTJS => 'A React app with server rendering and API routes.',
            self::DJANGO => 'High-level Python web framework with batteries included.',
            self::FASTAPI => 'Modern, fast (high-performance) Python API framework.',
            self::NESTJS => 'Progressive Node.js framework with TypeScript and architecture.',
            self::ADONISJS => 'TypeScript-first MVC web framework for Node.js.',
            self::SPRINGBOOT => 'Production-ready Java application framework.',
            self::DOTNET => 'Cross-platform, high-performance .NET web application.',
            self::LARAVEL_GO => 'A Laravel application built with Go (Inertia, Vite, queues, scheduler).',
            self::VITE => 'A single-page app, served as static files.',
            self::ASTRO => 'A content site, served as static files.',
            self::DOCUSAURUS => 'A documentation site, served as static files.',
        };
    }

    /** Where it sits in a picker: fullstack, cms, frontend or docs. */
    public function category(): string
    {
        if ($framework = $this->definition()) {
            return $framework->category;
        }

        return match ($this) {
            self::STATAMIC, self::WORDPRESS => 'cms',
            self::VITE, self::ASTRO => 'frontend',
            self::DOCUSAURUS => 'docs',
            default => 'fullstack',
        };
    }

    /** The language or runtime, as a badge. */
    public function tech(): string
    {
        if ($framework = $this->definition()) {
            return $framework->tech;
        }

        return match ($this) {
            self::LARAVEL, self::STATAMIC, self::WORDPRESS => 'PHP',
            self::NEXTJS, self::VITE => 'React',
            self::DJANGO, self::FASTAPI => 'Python',
            self::NESTJS, self::ADONISJS => 'Node',
            self::SPRINGBOOT => 'Java',
            self::DOTNET => '.NET',
            self::LARAVEL_GO => 'Go',
            self::ASTRO => 'Astro',
            self::DOCUSAURUS => 'Docs',
            default => $this->packaged(),
        };
    }

    /** The artisan command that scaffolds a new app. */
    public function scaffoldCommand(): string
    {
        if ($framework = $this->definition()) {
            return $framework->scaffoldCommand;
        }

        return match ($this) {
            self::LARAVEL, self::LARAVEL_GO => 'new',
            self::DOCUSAURUS => 'docs:new',
            default => "{$this->value}:new",
        };
    }

    /**
     * What every scaffold run is given besides the answers: the scripted defaults
     * for anything unanswered.
     *
     * @return list<string>
     */
    public function scaffoldArgs(): array
    {
        // `new` scaffolds all three Laravel languages, and a headless run
        // refuses to guess which one.
        $language = $this->laravelCliLanguageFlag();

        return $language === null ? ['--fast'] : [$language, '--fast'];
    }

    /**
     * Whether a new app of this kind joins the shared Plex Commons by default
     * (and takes `--no-plex` to opt out). Server apps run on their own.
     */
    public function joinsCommons(): bool
    {
        return $this->definition()?->has('joins_commons')
            ?? in_array($this, [self::LARAVEL, self::LARAVEL_GO, self::STATAMIC, self::WORDPRESS, self::NEXTJS], true);
    }

    public function isLaravel(): bool
    {
        return in_array($this, [self::LARAVEL, self::STATAMIC], true);
    }

    /** Laravel-family apps (PHP, Go, Rust) that share Laravel app semantics (DB/queue/scheduler/migrations). */
    public function isLaravelApp(): bool
    {
        return $this->definition()?->has('laravel_app')
            ?? in_array($this, [self::LARAVEL, self::LARAVEL_GO, self::STATAMIC], true);
    }

    /**
     * What an app store package sets for this framework's own keys: `forced` values every install gets,
     * and `suggested` values for a key the publisher leaves alone. The table lives in app-schema, which
     * LaraKube Cloud reads for its store form (ADR 0042, amendment "Shared store rules").
     *
     * @return array{forced: array<string, string>, suggested: array<string, string>}
     */
    public function storeEnv(): array
    {
        $env = StoreEnv::framework($this->value);

        return ['forced' => $env['forced'], 'suggested' => $env['suggested']];
    }

    public function isLaravelCliFramework(): bool
    {
        return $this->definition()?->has('laravel_cli')
            ?? in_array($this, [self::LARAVEL, self::LARAVEL_GO], true);
    }

    public function usesDatabaseUrl(): bool
    {
        return $this->definition()?->has('uses_database_url') ?? $this === self::LARAVEL_GO;
    }

    public function consoleCommand(string $command): ?string
    {
        if ($framework = $this->definition()) {
            return $framework->console($command);
        }

        return match ($this) {
            self::LARAVEL_GO => './app '.$command,
            self::LARAVEL, self::STATAMIC => 'php artisan '.$command,
            default => null,
        };
    }

    /**
     * The package scripts that rebuild the app on save, when the framework's starter has them. A project with
     * all of them runs from its own folder in local; see ConfigData::runsFromSource().
     *
     * @return list<string>
     */
    public function rebuildScripts(): array
    {
        return $this->definition()?->rebuildScripts ?? ($this === self::LARAVEL_GO ? ['dev:server', 'dev:queue', 'dev:vite'] : []);
    }

    /** Runs a console command from source, compiling first when the code changed. */
    public function sourceConsoleCommand(string $command): ?string
    {
        if ($framework = $this->definition()) {
            return $framework->sourceConsole($command);
        }

        return match ($this) {
            self::LARAVEL_GO => 'go run . '.$command,
            default => null,
        };
    }

    /** Extra arguments the rebuild scripts need to notice edits made outside the container. */
    public function rebuildScriptFlags(): string
    {
        return $this->definition()?->rebuildScriptFlags ?? ($this === self::LARAVEL_GO ? '-build.poll true -build.poll_interval 500' : '');
    }

    /** The image with the language's toolchain and Node that local development pods run in. */
    public function developmentImage(): ?string
    {
        if ($framework = $this->definition()) {
            return match ($framework->developmentBuilder) {
                'go' => BuilderImage::go(BuilderImage::GO_VERSIONS[0]),
                'rust' => BuilderImage::rust(BuilderImage::RUST_VERSIONS[0]),
                default => null,
            };
        }

        return match ($this) {
            self::LARAVEL_GO => BuilderImage::go(BuilderImage::GO_VERSIONS[0]),
            default => null,
        };
    }

    /**
     * Environment for local development pods. Events from the developer's computer don't reliably cross the
     * mount, so watchers poll, and compiled files stay on the pod's own volume, away from the project's folder.
     *
     * @return array<string, string>
     */
    public function developmentEnvironment(): array
    {
        $cache = $this->definition()?->developmentEnvironment ?? match ($this) {
            self::LARAVEL_GO => ['GOMODCACHE' => '/dev-cache/mod', 'GOCACHE' => '/dev-cache/build'],
            default => [],
        };

        return [
            'SERVER_HOST' => '0.0.0.0',
            'SERVER_PORT' => (string) $this->containerPort(),
            'CHOKIDAR_USEPOLLING' => 'true',
            'CHOKIDAR_INTERVAL' => '500',
            'npm_config_cache' => '/dev-cache/npm',
            ...$cache,
        ];
    }

    /** Prepares the cache volume before local development pods start. */
    public function developmentSetupCommand(): ?string
    {
        if ($framework = $this->definition()) {
            return $framework->developmentSetupCommand;
        }

        return match ($this) {
            default => null,
        };
    }

    /**
     * Where the development cache volume is mounted, as mount path => folder in the volume.
     *
     * @return array<string, string>
     */
    public function developmentCacheMounts(): array
    {
        return [
            '/dev-cache' => 'cache',
            ...($this->definition()?->developmentCacheMounts ?? []),
        ];
    }

    public function runsQueueWorkers(?ConfigData $config = null): bool
    {
        return ($this->definition()?->has('runs_queue_workers') ?? $this === self::LARAVEL_GO)
            && $config?->hasFeature(LaravelFeature::QUEUES);
    }

    public function runsScheduler(?ConfigData $config = null): bool
    {
        return ($this->definition()?->has('runs_scheduler') ?? $this === self::LARAVEL_GO)
            && $config?->hasFeature(LaravelFeature::TASK_SCHEDULING);
    }

    public function isBeta(): bool
    {
        return $this->definition()?->beta ?? $this === self::LARAVEL_GO;
    }

    /** Offered in the CLI but kept out of pickers, for now. */
    public function isHidden(): bool
    {
        return $this->definition()?->has('hidden') ?? $this === self::WORDPRESS;
    }

    public function comingSoon(): bool
    {
        return false;
    }

    /** The Laravel CLI language flag for scaffolding, or null for non-Laravel-CLI frameworks. */
    public function laravelCliLanguageFlag(): ?string
    {
        if ($framework = $this->definition()) {
            return $framework->laravelCliFlag;
        }

        return match ($this) {
            self::LARAVEL => '--php',
            self::LARAVEL_GO => '--go',
            default => null,
        };
    }

    /** What a UI draws for it: an id a renderer knows, or later a URL. */
    public function logo(): string
    {
        return $this->value;
    }

    /**
     * @return list<DatabaseDriver>
     */
    public function supportedDatabaseDrivers(): array
    {
        if ($framework = $this->definition()) {
            return array_map(DatabaseDriver::from(...), $framework->databaseDrivers);
        }

        return match ($this) {
            self::LARAVEL, self::STATAMIC => [
                DatabaseDriver::POSTGRESQL,
                DatabaseDriver::MYSQL,
                DatabaseDriver::MARIADB,
                DatabaseDriver::SQLITE,
            ],
            self::WORDPRESS => [
                DatabaseDriver::MYSQL,
                DatabaseDriver::MARIADB,
            ],
            self::ASTRO, self::VITE, self::DOCUSAURUS => [],
            default => [
                DatabaseDriver::POSTGRESQL,
                DatabaseDriver::MYSQL,
                DatabaseDriver::SQLITE,
            ],
        };
    }

    /**
     * @return list<CacheDriver>
     */
    public function supportedCacheDrivers(): array
    {
        if ($framework = $this->definition()) {
            return array_map(CacheDriver::from(...), $framework->cacheDrivers);
        }

        return match ($this) {
            self::LARAVEL, self::LARAVEL_GO, self::STATAMIC => [
                CacheDriver::REDIS,
                CacheDriver::MEMCACHED,
                CacheDriver::DATABASE,
            ],
            default => [
                CacheDriver::REDIS,
                CacheDriver::MEMCACHED,
            ],
        };
    }

    /**
     * @return list<StorageDriver>
     */
    public function supportedStorageDrivers(): array
    {
        return [
            StorageDriver::SEAWEEDFS,
            StorageDriver::GARAGE,
        ];
    }

    /**
     * @return list<SearchDriver>
     */
    public function supportedSearchDrivers(): array
    {
        return [
            SearchDriver::MEILISEARCH,
            SearchDriver::DATABASE,
        ];
    }

    /**
     * Path used for liveness / readiness / startup probes.
     */
    public function healthProbePath(): string
    {
        if ($framework = $this->definition()) {
            return $framework->healthProbePath;
        }

        return match ($this) {
            self::LARAVEL, self::STATAMIC => '/up',
            // Bedrock serves WordPress core from web/wp; no database needed to answer.
            self::WORDPRESS => '/wp/wp-includes/version.php',
            self::NEXTJS => '/api/health',
            self::SPRINGBOOT => '/actuator/health',
            self::LARAVEL_GO => '/up',
            self::DJANGO, self::FASTAPI, self::DOTNET, self::NESTJS, self::ADONISJS => '/healthz',
            self::ASTRO, self::VITE, self::DOCUSAURUS => '/',
            default => $this->packaged(),
        };
    }

    /**
     * Whether the LaraKube CLI can take this framework to a running cloud
     * deployment. `init` only offers these; the rest can be scaffolded by their
     * `:new` command but have no image or manifests yet.
     */
    public function isDeployable(): bool
    {
        return $this->definition()?->has('deployable') ?? in_array($this, [
            self::LARAVEL, self::LARAVEL_GO, self::STATAMIC, self::WORDPRESS,
            self::NEXTJS, self::NESTJS,
            self::SPRINGBOOT, self::DOTNET,
            self::ASTRO, self::VITE, self::DOCUSAURUS,
        ], true);
    }

    /** The Dockerfile that builds this framework's production image, relative to the project root. */
    public function dockerfile(): string
    {
        return match (true) {
            $this->isStaticSpa() => 'Dockerfile.static',
            $this->isPhp() => 'Dockerfile.php',
            default => "Dockerfile.{$this->value}",
        };
    }

    /** The Dockerfile stage to build, or null when the image has a single final stage. */
    public function buildTarget(): ?string
    {
        return $this->isStaticSpa() ? null : 'deploy';
    }

    /** The cloud Deployment a rollout waits on. */
    public function workloadName(string $appName): string
    {
        return $this->isStaticSpa() || $this->isPhp() ? 'web' : "{$appName}-{$this->value}";
    }

    /**
     * A long-running server that is neither PHP nor a static bundle, deployed
     * through the shared server-app engine. Next.js predates the engine and
     * keeps its own manifests.
     */
    public function isServerApp(): bool
    {
        return ! $this->isPhp() && ! $this->isStaticSpa() && $this !== self::NEXTJS;
    }

    /** The port the production server listens on inside its container. */
    public function containerPort(): int
    {
        if ($framework = $this->definition()) {
            return $framework->containerPort;
        }

        return match ($this) {
            self::NESTJS, self::NEXTJS => 3000,
            self::ADONISJS => 3333,
            self::DJANGO, self::FASTAPI => 8000,
            self::LARAVEL_GO => 8000,
            self::SPRINGBOOT, self::DOTNET => 8080,
            default => 80,
        };
    }

    /** The toolchain a workspace for this framework runs on. */
    public function workspaceRuntime(): WorkspaceRuntime
    {
        if ($framework = $this->definition()) {
            return WorkspaceRuntime::from($framework->workspaceRuntime);
        }

        return match ($this) {
            self::LARAVEL, self::STATAMIC, self::WORDPRESS => WorkspaceRuntime::PHP,
            self::NEXTJS, self::NESTJS, self::ADONISJS, self::ASTRO, self::VITE, self::DOCUSAURUS => WorkspaceRuntime::NODE,
            self::DJANGO, self::FASTAPI => WorkspaceRuntime::PYTHON,
            self::SPRINGBOOT => WorkspaceRuntime::JAVA,
            self::DOTNET => WorkspaceRuntime::DOTNET,
            self::LARAVEL_GO => WorkspaceRuntime::GO,
            default => $this->packaged(),
        };
    }

    /**
     * What the dev server listens on inside a workspace, so the tunnel can forward it.
     * 8080 belongs to the editor, so frameworks that default to it move to 8081.
     *
     * @return list<array{name: string, port: int}>
     */
    public function devPorts(): array
    {
        if ($framework = $this->definition()) {
            return $framework->devPorts;
        }

        return match ($this) {
            self::LARAVEL, self::STATAMIC, self::LARAVEL_GO => [['name' => 'App', 'port' => 8000], ['name' => 'Vite', 'port' => 5173]],
            self::WORDPRESS, self::DJANGO, self::FASTAPI => [['name' => 'App', 'port' => 8000]],
            self::NEXTJS, self::NESTJS, self::DOCUSAURUS => [['name' => 'App', 'port' => 3000]],
            self::ADONISJS => [['name' => 'App', 'port' => 3333]],
            self::ASTRO => [['name' => 'App', 'port' => 4321]],
            self::VITE => [['name' => 'App', 'port' => 5173]],
            self::SPRINGBOOT => [['name' => 'App', 'port' => 8081]],
            self::DOTNET => [['name' => 'App', 'port' => 5000]],
            default => $this->packaged(),
        };
    }

    /** The command that starts the app for development, run in the workspace's terminal. */
    public function devCommand(): string
    {
        if ($framework = $this->definition()) {
            return $framework->devCommand;
        }

        return match ($this) {
            self::LARAVEL, self::STATAMIC => 'composer run dev',
            self::LARAVEL_GO => 'go run .',
            self::WORDPRESS => 'php -S 0.0.0.0:8000 -t web',
            self::NEXTJS, self::ASTRO, self::VITE => 'npm run dev',
            self::NESTJS => 'npm run start:dev',
            self::ADONISJS => 'node ace serve --hmr',
            self::DOCUSAURUS => 'npm start',
            self::DJANGO => 'python manage.py runserver 0.0.0.0:8000',
            self::FASTAPI => 'fastapi dev --host 0.0.0.0',
            self::SPRINGBOOT => "./gradlew bootRun --args='--server.port=8081'",
            self::DOTNET => 'dotnet watch run --urls http://0.0.0.0:5000',
            default => $this->packaged(),
        };
    }

    /**
     * The command a migration init container runs before the server starts,
     * or null when there is nothing to migrate. $hasPrisma: the project ships
     * a prisma/schema.prisma.
     */
    public function migrateCommand(bool $hasPrisma): ?string
    {
        if ($framework = $this->definition()) {
            return $framework->migrateCommand();
        }

        return match ($this) {
            self::LARAVEL_GO => $this->consoleCommand('migrate --force'),
            self::NESTJS => $hasPrisma ? 'npx --yes prisma@6 migrate deploy' : null,
            default => null,
        };
    }

    /** Whether dependencies come from npm, so CI audits them with `npm audit`. */
    public function usesNpm(): bool
    {
        return $this->isStaticSpa()
            || ($this->definition()?->has('uses_npm') ?? in_array($this, [self::NEXTJS, self::NESTJS, self::ADONISJS, self::LARAVEL_GO], true));
    }

    public function isStaticSpa(): bool
    {
        return in_array($this, [self::ASTRO, self::VITE, self::DOCUSAURUS], true);
    }

    /** Whether components may add composer packages, artisan commands or Laravel JS. */
    public function isPhp(): bool
    {
        return in_array($this, [self::LARAVEL, self::STATAMIC, self::WORDPRESS], true);
    }

    /**
     * Package scripts, most-preferred first, that produce the deployable
     * bundle. A HINT, not an assertion: the resolver picks the first that
     * actually exists in the project's package.json, so a renamed script is a
     * loud generation-time error instead of a wrong command baked into an
     * image. Empty for frameworks that ship a running server, so a caller that
     * assumes "static" fails loudly rather than guessing.
     *
     * @return list<string>
     */
    public function buildScriptCandidates(): array
    {
        // Every create-* scaffolder emits `build`; the list leaves room for a
        // framework that diverges without another code path.
        return $this->isStaticSpa() ? ['build'] : [];
    }

    /**
     * Whether the static build writes one HTML file per page (Astro,
     * Docusaurus) rather than a single app shell that routes in the browser
     * (Vite). A multi-page site must serve each page's own HTML and a real 404.
     */
    public function isMultiPageSite(): bool
    {
        return in_array($this, [self::ASTRO, self::DOCUSAURUS], true);
    }

    /**
     * The folder copied verbatim into a static build, where a Netlify/Pages
     * style `_redirects` file lives.
     */
    public function staticPublicDir(): ?string
    {
        return match ($this) {
            self::VITE, self::ASTRO => 'public',
            self::DOCUSAURUS => 'static',
            default => null,
        };
    }

    /**
     * Whether the production build reads `.env.{environment}` and compiles its
     * public values into the bundle (Vite's VITE_*, Astro's PUBLIC_*).
     * Docusaurus reads no env file, so its bundle has no configured hosts to
     * check, and a docs site legitimately mentions local URLs in its content.
     */
    public function bakesEnvIntoBuild(): bool
    {
        return in_array($this, [self::VITE, self::ASTRO], true);
    }

    /**
     * The paths `larakube watch` follows for a static site, or null for the
     * blueprint's defaults (Laravel's).
     *
     * @return list<string>|null
     */
    public function staticWatchPaths(): ?array
    {
        return match ($this) {
            self::VITE => ['src', 'public', 'index.html', 'package.json', 'vite.config.js', 'vite.config.ts'],
            self::ASTRO => ['src', 'public', 'package.json', 'astro.config.mjs', 'astro.config.ts'],
            self::DOCUSAURUS => ['docs', 'blog', 'src', 'static', 'package.json', 'docusaurus.config.ts', 'docusaurus.config.js', 'sidebars.ts', 'sidebars.js'],
            default => null,
        };
    }

    /**
     * Directory the build lands in, relative to the project root. Docusaurus is
     * the odd one out — it writes `build/`, not `dist/`.
     */
    public function staticOutputDir(): ?string
    {
        return match ($this) {
            self::VITE, self::ASTRO => 'dist',
            self::DOCUSAURUS => 'build',
            default => null,
        };
    }

    /**
     * Package scripts, most-preferred first, that start this framework's dev
     * server. A HINT the resolver checks against the project's real
     * package.json, not the last word.
     *
     * The whole reason this is a list and package.json-checked: create-*
     * scaffolders own these script names and change them. Docusaurus emits
     * `start` and no `dev` at all, so a hardcoded `dev` gave a CrashLoopBackOff
     * ("Missing script: dev") that no amount of enum-correctness could prevent
     * if the scaffolder ever renamed it — the file states the truth, the enum
     * only guesses. `dev` trails `start` for Docusaurus so a project that adds
     * its own `dev` alias is still honoured.
     *
     * @return list<string>
     */
    public function devServerScriptCandidates(): array
    {
        return match ($this) {
            self::VITE, self::ASTRO, self::NEXTJS => ['dev'],
            self::NESTJS => ['start:dev'],
            self::DOCUSAURUS => ['start', 'dev'],
            default => [],
        };
    }

    /**
     * Flags the dev server needs to be reachable from inside a Pod.
     *
     * Astro and Docusaurus both bind to localhost by default, so the container
     * listens only on its own loopback, the Service reaches nothing, and the
     * readiness probe never passes. Vite needs none of this because its own
     * config file carries host, port, allowedHosts and polling — which is also
     * why only Vite gets an empty string here rather than a duplicate.
     */
    public function devServerFlags(): string
    {
        return match ($this) {
            self::VITE => '',
            self::ASTRO => '--host 0.0.0.0 --port 5173',
            // --poll: inotify does not reliably cross the hostPath/VirtioFS
            // boundary on macOS, and Docusaurus is webpack, so Vite's
            // watch.usePolling does not apply to it.
            self::DOCUSAURUS => '--host 0.0.0.0 --port 3000 --poll 300',
            // `next dev` binds to localhost by default; -H 0.0.0.0 makes it
            // reachable from the Service, and -p pins the port the probe checks.
            self::NEXTJS => '--hostname 0.0.0.0 --port 3000',
            default => '',
        };
    }

    /**
     * Port this framework's own dev server binds to, used by the local HMR pod.
     */
    public function devServerPort(): ?int
    {
        return match ($this) {
            self::VITE, self::ASTRO => 5173,
            self::DOCUSAURUS, self::NEXTJS, self::NESTJS => 3000,
            default => null,
        };
    }

    /**
     * Prefixes a framework's BROWSER bundle requires for an env var to be
     * exposed to client code. Empty for server-rendered frameworks, which read
     * the environment directly and need no prefix at all — so a caller writing
     * connection URLs emits only what the framework can actually read, instead
     * of four variants of which three are dead.
     *
     * Docusaurus is deliberately empty: it has no standard client-env prefix
     * and exposes build-time values through customFields instead.
     *
     * @return list<string>
     */
    public function publicEnvPrefixes(): array
    {
        if ($framework = $this->definition()) {
            return $framework->publicEnvPrefixes;
        }

        return match ($this) {
            // Laravel and Statamic ship their browser assets through Vite too.
            self::VITE, self::LARAVEL, self::LARAVEL_GO, self::STATAMIC => ['VITE_'],
            self::ASTRO => ['PUBLIC_'],
            self::NEXTJS => ['NEXT_PUBLIC_'],
            default => [],
        };
    }

    /**
     * The runtime proxy verb for `larakube art` / `larakube run`.
     */
    public function proxyCommand(): string
    {
        if ($framework = $this->definition()) {
            return $framework->proxyCommand;
        }

        return match ($this) {
            self::LARAVEL, self::STATAMIC => 'php artisan',
            self::LARAVEL_GO => './app',
            self::WORDPRESS => 'wp',
            self::NEXTJS, self::NESTJS => 'node',
            self::ADONISJS => 'node ace',
            self::DJANGO => 'python manage.py',
            self::FASTAPI => 'python',
            self::SPRINGBOOT => 'java -jar app.jar',
            self::DOTNET => 'dotnet',
            self::ASTRO, self::VITE, self::DOCUSAURUS => 'npm run dev',
            default => $this->packaged(),
        };
    }

    /**
     * Whether this framework requires a runtime .env file.
     * Static SPAs (Vite, Astro, Docusaurus) don't require .env for serving,
     * whereas all server/backend frameworks depend on environment configuration.
     */
    public function requiresEnvFile(): bool
    {
        return ! $this->isStaticSpa();
    }

    /**
     * Optional CLI command to run immediately after .env is created from .env.example
     * (e.g. generating an application encryption key for Laravel/Statamic).
     */
    public function postEnvSetupCommand(): ?string
    {
        if ($framework = $this->definition()) {
            return $framework->postEnvSetupCommand;
        }

        return match ($this) {
            self::LARAVEL, self::STATAMIC => 'php artisan key:generate --no-interaction',
            self::LARAVEL_GO => null,
            default => null,
        };
    }

    /**
     * Check if local dependencies for this framework are missing on the host.
     */
    public function hasMissingDependencies(string $projectPath, ConfigData $config): bool
    {
        if ($this->isPhp()) {
            if (! is_dir("{$projectPath}/vendor")) {
                return true;
            }

            $needsNode = $config->getFrontend()?->requiresNodePod()
                || $config->hasFeature(LaravelFeature::SSR);

            if ($needsNode && HostNodeModules::isMissing($projectPath)) {
                return true;
            }

            return false;
        }

        if (in_array($this, [self::NEXTJS, self::NESTJS, self::ADONISJS], true)) {
            return ! is_dir("{$projectPath}/node_modules");
        }

        return false;
    }

    /**
     * Whether this framework project uses a local SQLite database file in .infrastructure/volume_data/database.sqlite.
     */
    public function usesLocalSqlite(ConfigData $config): bool
    {
        return ! $this->isStaticSpa()
            && $config->hasDatabase(DatabaseDriver::SQLITE)
            && in_array(DatabaseDriver::SQLITE, $this->supportedDatabaseDrivers(), true);
    }

    /**
     * Return names of local hostPath PersistentVolumes generated for this framework
     * that should be validated for path consistency when orchestrating locally.
     *
     * @return list<string>
     */
    public function localPersistentVolumeNames(string $appName, ConfigData $config): array
    {
        if (! $this->isPhp()) {
            return [];
        }

        $names = ["{$appName}-laravel-storage-pv"];

        if ($config->hasDatabase(DatabaseDriver::SQLITE)) {
            $names[] = "{$appName}-laravel-data-pv";
        }

        return $names;
    }

    /**
     * Marker files used by `larakube init` to auto-detect the framework in a
     * project directory. Each entry is an array of file paths (relative to the
     * project root) that must ALL exist to match.
     *
     * @return array<int, array<int, string>>
     */
    public function markerFiles(): array
    {
        if ($framework = $this->definition()) {
            return $framework->markerFiles;
        }

        return match ($this) {
            self::LARAVEL => [['artisan', 'composer.json']],
            self::STATAMIC => [['artisan', 'composer.json']],
            self::WORDPRESS => [
                ['composer.json'],
                ['wp-config.php'],
            ],
            self::NEXTJS => [
                ['next.config.js'],
                ['next.config.mjs'],
                ['next.config.ts'],
            ],
            self::DJANGO => [['manage.py']],
            self::FASTAPI => [['main.py']],
            self::SPRINGBOOT => [['build.gradle.kts'], ['pom.xml']],
            self::DOTNET => [['Program.cs']],
            self::LARAVEL_GO => [['go.mod']],
            self::NESTJS => [['nest-cli.json']],
            self::ADONISJS => [['adonisrc.ts'], ['adonisrc.js']],
            self::ASTRO => [['astro.config.mjs'], ['astro.config.ts'], ['astro.config.js']],
            self::DOCUSAURUS => [['docusaurus.config.ts'], ['docusaurus.config.js']],
            self::VITE => [['vite.config.ts'], ['vite.config.js']],
            default => $this->packaged(),
        };
    }

    /**
     * Attempt to detect the framework from project-root marker files.
     * Returns null when no marker matches.
     */
    public static function detect(string $projectPath): ?self
    {
        // Pure marker-file frameworks: each case's own markerFiles() is the
        // single source of truth, checked in priority order (most specific
        // first — a Next.js/NestJS/Adonis project can also carry a package.json
        // that would otherwise be ambiguous with a plain Node setup).
        foreach ([self::NEXTJS, self::NESTJS, self::ADONISJS, self::DJANGO, self::FASTAPI, self::SPRINGBOOT, self::DOTNET, self::DOCUSAURUS, self::ASTRO, self::VITE] as $case) {
            foreach ($case->markerFiles() as $files) {
                if (self::allFilesExist($projectPath, $files)) {
                    return $case;
                }
            }
        }

        if (self::hasLaravelRuntimeDependency("$projectPath/go.mod", self::LARAVEL_GO)) {
            return self::LARAVEL_GO;
        }

        foreach (self::cases() as $case) {
            if ($case->definition()?->matches($projectPath)) {
                return $case;
            }
        }

        // WordPress: wp-config.php OR composer.json containing roots/bedrock
        if (file_exists("$projectPath/wp-config.php")) {
            return self::WORDPRESS;
        }
        if (file_exists("$projectPath/composer.json")) {
            $composer = (string) file_get_contents("$projectPath/composer.json");
            $data = json_decode($composer, true) ?? [];
            $requires = array_merge($data['require'] ?? [], $data['require-dev'] ?? []);

            if (isset($requires['roots/bedrock']) || str_contains($composer, 'roots/bedrock')) {
                return self::WORDPRESS;
            }

            // Statamic: artisan present AND statamic/cms in composer.json
            if (file_exists("$projectPath/artisan") && (isset($requires['statamic/cms']) || str_contains($composer, 'statamic/cms'))) {
                return self::STATAMIC;
            }

            // Laravel: artisan present AND laravel/framework in composer.json
            if (file_exists("$projectPath/artisan") && (isset($requires['laravel/framework']) || str_contains($composer, 'laravel/framework'))) {
                return self::LARAVEL;
            }
        }

        return null;
    }

    /**
     * Extensions the framework itself needs, regardless of drivers.
     *
     * Statamic's `['gd', 'exif']` lived on Blueprint::STATAMIC until b7d7a10
     * moved Statamic to its own command — the framework is not part of
     * getComponents(), so the declaration was silently lost and both the built
     * image AND `composer create-project` came up without GD. Intervention's GD
     * driver checkHealth() then throws during package:discover.
     */
    public function getPhpExtensions(): array
    {
        return match ($this) {
            self::STATAMIC => ['gd', 'exif'],
            default => [],
        };
    }

    /**
     * The definition from larakube/frameworks, for a framework that has moved there. It is the
     * source for everything below; the cases still listed in this enum's matches are waiting to move.
     */
    public function definition(): ?Framework
    {
        static $frameworks = null;
        $frameworks ??= app()->bound(Frameworks::class) ? app(Frameworks::class) : new Frameworks;

        return $frameworks->find($this->value);
    }

    /** The Blade view that renders this framework's production Dockerfile. */
    public function dockerfileView(): string
    {
        return $this->definition()?->dockerfileView() ?? 'docker.'.$this->value;
    }

    /** Reached only by a framework whose definition lives in larakube/frameworks. */
    private function packaged(): never
    {
        throw new LogicException("{$this->value} is defined by larakube/frameworks; read it through definition().");
    }

    /**
     * @param  array<int, string>  $files
     */
    private static function allFilesExist(string $base, array $files): bool
    {
        foreach ($files as $file) {
            if (! file_exists("$base/$file")) {
                return false;
            }
        }

        return true;
    }

    private static function hasLaravelRuntimeDependency(string $manifestPath, self $framework): bool
    {
        if (! is_file($manifestPath)) {
            return false;
        }

        $manifest = file_get_contents($manifestPath);
        if ($manifest === false) {
            return false;
        }

        return match ($framework) {
            self::LARAVEL_GO => preg_match('/^\s*(?:require\s+)?[^\s()]*laravel[^\s()]*\s+v[^\s]+/im', $manifest) === 1,
            default => false,
        };
    }

    case LARAVEL = 'laravel';    // Default (backwards-compatible when field omitted)
    case STATAMIC = 'statamic';
    case WORDPRESS = 'wordpress';
    case NEXTJS = 'nextjs';
    case DJANGO = 'django';
    case FASTAPI = 'fastapi';
    case SPRINGBOOT = 'springboot';
    case DOTNET = 'dotnet';
    case LARAVEL_GO = 'laravel-go';
    case LARAVEL_RUST = 'laravel-rust';
    case NESTJS = 'nestjs';
    case ADONISJS = 'adonisjs';
    case ASTRO = 'astro';
    case VITE = 'vite';
    case DOCUSAURUS = 'docusaurus';
}
