<?php

namespace App\Services\Onboarding;

use App\Enums\AppFramework;
use App\Enums\Blueprint;
use App\Enums\CacheDriver;
use App\Enums\DatabaseDriver;
use App\Enums\FrontendStack;
use App\Enums\LaravelFeature;
use App\Enums\OperatingSystem;
use App\Enums\PackageManager;
use App\Enums\PhpVersion;
use App\Enums\SearchDriver;
use App\Enums\ServerVariation;
use App\Enums\StorageDriver;
use App\Services\Scaffolding\LaravelQuestions;
use BackedEnum;

/**
 * The questions `larakube init` asks about an existing app, answered as far as its files allow.
 *
 * A pull request can't run `composer require`, so a choice whose package the app doesn't have is listed
 * with the reason it can't be picked yet.
 *
 * @phpstan-type Option array{value: string, label: string, unavailable: ?string, unavailableWith: list<string>}
 * @phpstan-type Question array{key: string, label: string, multiple: bool, nullable: bool, value: string|list<string>|null, reason: ?string, options: list<Option>, requiresFeature?: string, conflicts?: list<list<string>>, forcedWhen?: list<array<string, mixed>>}
 */
final class RepoQuestions
{
    /** PHP extensions the base image already has. */
    private const array BUNDLED_EXTENSIONS = [
        'ctype', 'curl', 'dom', 'fileinfo', 'filter', 'hash', 'iconv', 'json', 'libxml', 'mbstring', 'mysqli', 'mysqlnd', 'opcache', 'openssl',
        'pcntl', 'pcre', 'pdo', 'pdo_mysql', 'pdo_pgsql', 'pdo_sqlite', 'phar', 'posix', 'readline', 'redis', 'session', 'simplexml', 'sodium',
        'sqlite3', 'tokenizer', 'xml', 'xmlreader', 'xmlwriter', 'zip', 'zlib',
    ];

    /** Extensions apps often need, offered whether or not composer.json names them. */
    private const array COMMON_EXTENSIONS = ['bcmath', 'exif', 'gd', 'gmp', 'imagick', 'intl', 'soap'];

    /** Packages that need extensions composer.json doesn't have to name. */
    private const array PACKAGE_EXTENSIONS = [
        'intervention/image' => ['gd'],
        'intervention/image-laravel' => ['gd'],
        'spatie/laravel-medialibrary' => ['gd', 'exif'],
    ];

    private const array COVERED = [
        AppFramework::LARAVEL, AppFramework::STATAMIC, AppFramework::LARAVEL_GO, AppFramework::LARAVEL_RUST,
        AppFramework::NESTJS, AppFramework::DOCUSAURUS, AppFramework::ASTRO, AppFramework::VITE,
    ];

    /** @var array<string, string> */
    private array $require;

    /** @var array<string, string> */
    private array $env;

    public function __construct(private readonly string $path, private readonly AppFramework $framework)
    {
        $composer = json_decode($this->read('composer.json'), true);
        $this->require = is_array($composer) && is_array($composer['require'] ?? null) ? array_map(strval(...), $composer['require']) : [];
        $this->env = $this->envExample();
    }

    /** Whether these questions cover the framework. */
    public static function covers(AppFramework $framework): bool
    {
        return in_array($framework, self::COVERED, true);
    }

    /** The frameworks these questions cover, in words. */
    public static function coveredLabels(): string
    {
        return implode(', ', array_map(fn (AppFramework $framework): string => $framework->getLabel(), self::COVERED));
    }

    /** @return list<Question> */
    public function all(): array
    {
        return match (true) {
            $this->framework->isPhp() => $this->phpQuestions(),
            // A site of plain files has nothing to choose: no database, cache or storage.
            $this->framework->isStaticSpa() => [],
            $this->framework === AppFramework::NESTJS => $this->nodeQuestions(),
            default => $this->compiledQuestions(),
        };
    }

    /**
     * What stops the app's image from building, whatever the answers are.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];
        $needed = $this->framework->definition()?->repoFiles ?? [];

        if (! $this->has('package-lock.json')) {
            $other = PackageManager::detect($this->path);

            // A new app has no lock file yet. A framework whose image installs without one lets it
            // through; another package manager's lock file still stops it, since the image uses npm.
            if ($other !== PackageManager::NPM) {
                $problems[] = "The image build uses npm and this repo uses {$other->getLabel()}. Add a package-lock.json to build it.";
            } elseif (! $this->framework->definition()?->has('npm_lock_optional')) {
                $problems[] = 'The image build runs `npm ci`, so the repo needs a package.json and a package-lock.json.';
            }
        }

        if ($this->buildScript() === null) {
            $problems[] = 'The image build runs `npm run build`, so package.json needs a build script.';
        }

        foreach ($needed as $file) {
            if (! $this->has($file)) {
                $problems[] = "The image build needs {$file} in the repo.";
            }
        }

        $php = $this->require['php'] ?? null;
        if ($this->framework->isPhp() && $php !== null && $this->phpVersion()[0] === null) {
            $problems[] = "composer.json asks for PHP {$php}, which no supported version matches.";
        }

        return $problems;
    }

    /** @return list<Blueprint> */
    public function blueprints(): array
    {
        return array_values(array_filter(Blueprint::cases(), fn (Blueprint $blueprint): bool => $blueprint !== Blueprint::LARAVEL
            && $blueprint->getComposerDependencies() !== []
            && $this->missing($blueprint->getComposerDependencies()) === []));
    }

    public function packageManager(): PackageManager
    {
        return PackageManager::detect($this->path);
    }

    /** @return list<Question> */
    private function phpQuestions(): array
    {
        $catalog = array_column((new LaravelQuestions)->all(), null, 'key');
        $questions = [];

        foreach (['php', 'server', 'os', 'frontend', 'features', 'search', 'database', 'cache', 'sessions', 'queueBackend', 'schedulerBackend', 'storage'] as $key) {
            $questions[] = $this->question($catalog[$key]);
        }

        $extensions = array_values(array_unique([...self::COMMON_EXTENSIONS, ...(array) $this->extensions()[0]]));
        $questions[] = $this->question([
            'key' => 'extensions',
            'label' => 'Extra PHP extensions',
            'multiple' => true,
            'nullable' => false,
            'default' => null,
            'options' => array_map(fn (string $name): array => ['value' => $name, 'label' => $name], $extensions),
        ]);

        return $questions;
    }

    /** @return list<Question> */
    private function compiledQuestions(): array
    {
        $backends = LaravelQuestions::backendQuestions(schedulerUsesCache: true, only: [CacheDriver::DATABASE, CacheDriver::REDIS]);
        $catalog = [
            $this->choices('features', 'Runtime features', [LaravelFeature::QUEUES, LaravelFeature::TASK_SCHEDULING], multiple: true),
            $this->choices('database', 'Database', [DatabaseDriver::POSTGRESQL, DatabaseDriver::MYSQL], default: DatabaseDriver::POSTGRESQL),
            ...$backends,
            $this->choices('storage', 'Object storage', StorageDriver::cases(), nullable: true),
        ];

        return array_map($this->question(...), $catalog);
    }

    /**
     * A Node server names no drivers in its settings: it reads one address for its database and one
     * for Redis. So each is asked only as whether the app has one.
     *
     * @return list<Question>
     */
    private function nodeQuestions(): array
    {
        return array_map($this->question(...), [
            $this->choices('database', 'Database', [DatabaseDriver::POSTGRESQL, DatabaseDriver::MYSQL], nullable: true),
            $this->choices('cache', 'Cache', [CacheDriver::REDIS], nullable: true),
            $this->choices('storage', 'Object storage', StorageDriver::cases(), nullable: true),
        ]);
    }

    /**
     * What a Node server's files say about its database: Prisma's schema names the engine, and so
     * does the start of DATABASE_URL in .env.example.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function nodeDatabase(): array
    {
        $engines = ['postgresql' => 'postgres', 'postgres' => 'postgres', 'mysql' => 'mysql'];

        if (preg_match('/datasource\s+\w+\s*\{[^}]*provider\s*=\s*"(\w+)"/s', $this->read('prisma/schema.prisma'), $found) === 1 && isset($engines[$found[1]])) {
            return [$engines[$found[1]], "prisma/schema.prisma uses {$found[1]}"];
        }

        $scheme = strtolower((string) parse_url($this->env['DATABASE_URL'] ?? '', PHP_URL_SCHEME));

        return isset($engines[$scheme]) ? [$engines[$scheme], ".env.example's DATABASE_URL starts with {$scheme}://"] : [null, null];
    }

    /**
     * @param  array<string, mixed>  $source
     * @return Question
     */
    private function question(array $source): array
    {
        $options = [];
        foreach ($source['options'] as $option) {
            if ($source['key'] === 'features' && $this->leftOut($option['value'])) {
                continue;
            }

            $options[] = [
                'value' => $option['value'],
                'label' => $option['label'],
                'unavailable' => $this->unavailable($source['key'], $option['value']),
                'unavailableWith' => $option['unavailableWith'] ?? [],
            ];
        }

        $server = $this->framework->isPhp() ? (string) $this->detected('server')[0] : '';
        $usable = array_column(array_filter($options, fn (array $option): bool => $option['unavailable'] === null
            && ! in_array($server, $option['unavailableWith'], true)), 'value');
        [$value, $reason] = $this->detected($source['key']);

        if ($source['multiple']) {
            $value = array_values(array_intersect((array) $value, $usable));
        } elseif (! in_array($value, $usable, true)) {
            $reason = null;
            $value = match (true) {
                $source['nullable'] => null,
                in_array($source['default'], $usable, true) => $source['default'],
                default => $usable[0] ?? null,
            };
        }

        return [
            'key' => $source['key'],
            'label' => $source['label'],
            'multiple' => $source['multiple'],
            'nullable' => $source['nullable'],
            'value' => $value,
            'reason' => $value === [] || $value === null ? null : $reason,
            'options' => $options,
            ...array_intersect_key($source, ['requiresFeature' => true, 'conflicts' => true, 'forcedWhen' => true]),
        ];
    }

    /** Features a published app doesn't choose: tools for local development, and what another answer decides. */
    private function leftOut(string $feature): bool
    {
        // Octane comes with the FrankenPHP server; Meet needs its own service on the server.
        return in_array(LaravelFeature::tryFrom($feature), [LaravelFeature::AI, LaravelFeature::MCP, LaravelFeature::BOOST, LaravelFeature::OCTANE, LaravelFeature::MEET], true);
    }

    /** Why an option can't be picked for this repo, or null when it can. */
    private function unavailable(string $key, string $value): ?string
    {
        if (! $this->framework->isPhp()) {
            return null;
        }

        if ($key === 'php' && isset($this->require['php']) && ! PhpConstraint::allows($this->require['php'], $value)) {
            return "composer.json asks for PHP {$this->require['php']}.";
        }

        if ($key === 'features' && $value === LaravelFeature::SSR->value) {
            return $this->buildsSsr() ? null : 'package.json has no script that builds SSR.';
        }

        $packages = match ($key) {
            'server' => $value === ServerVariation::FRANKENPHP->value ? LaravelFeature::OCTANE->getComposerDependencies() : [],
            'features' => LaravelFeature::from($value)->getComposerDependencies(),
            'search' => SearchDriver::from($value)->getComposerDependencies(),
            'database' => DatabaseDriver::from($value)->getComposerDependencies(),
            'storage' => StorageDriver::from($value)->getComposerDependencies(),
            default => [],
        };
        $missing = $this->missing($packages);

        return $missing === [] ? null : 'Add '.implode(' and ', $missing).' to the app first.';
    }

    /**
     * What the repo's files say the answer is, and which file said so.
     *
     * @return array{0: string|list<string>|null, 1: ?string}
     */
    private function detected(string $key): array
    {
        if ($this->framework === AppFramework::NESTJS) {
            return match ($key) {
                'database' => $this->nodeDatabase(),
                'cache' => isset($this->env['REDIS_URL']) || isset($this->env['REDIS_HOST']) ? [CacheDriver::REDIS->value, '.env.example has a Redis address'] : [null, null],
                'storage' => isset($this->env['AWS_BUCKET']) || isset($this->env['S3_BUCKET']) ? [StorageDriver::SEAWEEDFS->value, '.env.example names a bucket'] : [null, null],
                default => [null, null],
            };
        }

        return match ($key) {
            'php' => $this->phpVersion(),
            'server' => $this->missing(LaravelFeature::OCTANE->getComposerDependencies()) === []
                ? [ServerVariation::FRANKENPHP->value, 'laravel/octane is in composer.json']
                : [ServerVariation::FPM_NGINX->value, null],
            'os' => [OperatingSystem::ALPINE->value, null],
            'frontend' => $this->frontend(),
            'features' => $this->features(),
            'extensions' => $this->extensions(),
            'search' => $this->fromEnv(['SCOUT_DRIVER'], SearchDriver::class),
            'database' => $this->fromEnv(['DB_CONNECTION'], DatabaseDriver::class, ['pgsql' => 'postgres', 'postgresql' => 'postgres', 'sqlite3' => 'sqlite']),
            'cache' => $this->fromEnv(['CACHE_STORE', 'CACHE_DRIVER'], CacheDriver::class),
            'sessions' => $this->fromEnv(['SESSION_DRIVER'], CacheDriver::class),
            'queueBackend' => $this->fromEnv(['QUEUE_CONNECTION'], CacheDriver::class),
            'schedulerBackend' => $this->fromEnv(['SCHEDULE_CACHE_DRIVER'], CacheDriver::class),
            'storage' => ($this->env['FILESYSTEM_DISK'] ?? $this->env['FILESYSTEM_DRIVER'] ?? '') === 's3'
                ? [StorageDriver::SEAWEEDFS->value, '.env.example stores files on s3']
                : [null, null],
            default => [null, null],
        };
    }

    /** @return array{0: ?string, 1: ?string} */
    private function phpVersion(): array
    {
        $constraint = $this->require['php'] ?? null;
        $versions = array_map(fn (PhpVersion $version): string => $version->value, array_filter(PhpVersion::cases(), fn (PhpVersion $v): bool => version_compare($v->value, '8.3', '>=')));

        if ($constraint === null) {
            return [PhpVersion::PHP_8_5->value, null];
        }

        // The recommended version when it fits, else the newest one that does.
        rsort($versions, SORT_NATURAL);
        foreach ([PhpVersion::PHP_8_5->value, ...$versions] as $version) {
            if (PhpConstraint::allows($constraint, $version)) {
                return [$version, "composer.json asks for PHP {$constraint}"];
            }
        }

        return [null, null];
    }

    /** @return array{0: ?string, 1: ?string} */
    private function frontend(): array
    {
        if (isset($this->require['livewire/livewire'])) {
            return [FrontendStack::LIVEWIRE->value, 'livewire/livewire is in composer.json'];
        }

        $package = $this->packageJson();
        $packages = [...(array) ($package['dependencies'] ?? []), ...(array) ($package['devDependencies'] ?? [])];
        foreach ([FrontendStack::REACT, FrontendStack::VUE, FrontendStack::SVELTE] as $stack) {
            if (isset($packages["@inertiajs/{$stack->value}"])) {
                return [$stack->value, "@inertiajs/{$stack->value} is in package.json"];
            }
        }

        return [null, null];
    }

    /**
     * Extensions composer.json asks for, or its packages need, that the base image doesn't have.
     *
     * @return array{0: list<string>, 1: ?string}
     */
    private function extensions(): array
    {
        $found = [];
        foreach (array_keys($this->require) as $package) {
            $name = strtolower($package);
            $extensions = preg_match('/^ext-([a-z0-9_]+)$/', $name, $m) === 1 ? [$m[1]] : (self::PACKAGE_EXTENSIONS[$name] ?? []);
            foreach (array_diff($extensions, self::BUNDLED_EXTENSIONS) as $extension) {
                $found[$extension] ??= $name;
            }
        }

        return [array_keys($found), $found === [] ? null : 'Needed by '.implode(', ', array_unique($found)).' in composer.json'];
    }

    /** @return array{0: list<string>, 1: ?string} */
    private function features(): array
    {
        $found = [];

        if ($this->schedules()) {
            $found[LaravelFeature::TASK_SCHEDULING->value] = 'the app schedules tasks';
        }

        if ($this->framework->isPhp()) {
            foreach ([LaravelFeature::HORIZON, LaravelFeature::REVERB, LaravelFeature::SCOUT] as $feature) {
                if ($this->missing($feature->getComposerDependencies()) === []) {
                    $found[$feature->value] = implode(' and ', $feature->getComposerDependencies()).' is in composer.json';
                }
            }
            if ($this->buildsSsr()) {
                $found[LaravelFeature::SSR->value] = 'package.json builds SSR';
            }
        }

        // Horizon already runs the queue workers.
        if (! isset($found[LaravelFeature::HORIZON->value]) && in_array($this->env['QUEUE_CONNECTION'] ?? '', ['database', 'redis'], true)) {
            $found[LaravelFeature::QUEUES->value] = ".env.example queues jobs on {$this->env['QUEUE_CONNECTION']}";
        }

        return [array_keys($found), $found === [] ? null : ucfirst(implode('; ', $found))];
    }

    private function schedules(): bool
    {
        return preg_match('/\bSchedule::\w+\(|->withSchedule\(|\$schedule->\w+\(/', $this->withoutComments($this->read('routes/console.php').$this->read('bootstrap/app.php').$this->read('app/Console/Kernel.php'))) === 1;
    }

    /** Laravel's stock Kernel.php shows a commented-out schedule, which isn't one. */
    private function withoutComments(string $php): string
    {
        return (string) preg_replace('#/\*.*?\*/|^\s*(?://|\#(?!\[)).*$#ms', '', $php);
    }

    private function buildsSsr(): bool
    {
        // Only `build` runs in the image, so a separate `build:ssr` doesn't reach it.
        return preg_match('/--ssr\b|build:ssr/', $this->buildScript() ?? '') === 1;
    }

    private function buildScript(): ?string
    {
        $scripts = $this->packageJson()['scripts'] ?? null;

        return is_array($scripts) && is_string($scripts['build'] ?? null) ? $scripts['build'] : null;
    }

    /** @return array<string, mixed> */
    private function packageJson(): array
    {
        $package = json_decode($this->read('package.json'), true);

        return is_array($package) ? $package : [];
    }

    /**
     * @param  list<string>  $keys
     * @param  class-string<BackedEnum>  $enum
     * @param  array<string, string>  $aliases
     * @return array{0: ?string, 1: ?string}
     */
    private function fromEnv(array $keys, string $enum, array $aliases = []): array
    {
        foreach ($keys as $key) {
            $value = strtolower($this->env[$key] ?? '');
            $value = $aliases[$value] ?? $value;
            if ($value !== '' && $enum::tryFrom($value) !== null) {
                return [$value, ".env.example sets {$key}={$this->env[$key]}"];
            }
        }

        return [null, null];
    }

    /**
     * @param  array<int|string, string>  $packages
     * @return list<string>
     */
    private function missing(array $packages): array
    {
        return array_values(array_filter($packages, fn (string $package): bool => ! isset($this->require[$package])));
    }

    /**
     * A question in LaravelQuestions' shape, for frameworks that don't share its list.
     *
     * @param  array<int, BackedEnum>  $cases
     * @return array<string, mixed>
     */
    private function choices(string $key, string $label, array $cases, bool $multiple = false, bool $nullable = false, ?BackedEnum $default = null): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'multiple' => $multiple,
            'nullable' => $nullable,
            'default' => $default?->value,
            'options' => array_map(fn (BackedEnum $case): array => ['value' => (string) $case->value, 'label' => $case->getLabel()], $cases),
        ];
    }

    private function has(string $file): bool
    {
        return is_file("{$this->path}/{$file}");
    }

    private function read(string $file): string
    {
        return $this->has($file) ? (string) file_get_contents("{$this->path}/{$file}") : '';
    }

    /** @return array<string, string> */
    private function envExample(): array
    {
        $values = [];
        foreach (explode("\n", $this->read('.env.example')) as $line) {
            if (preg_match('/^\s*([A-Z][A-Z0-9_]*)\s*=\s*["\']?([^"\'#\s]*)/', $line, $m) === 1) {
                $values[$m[1]] = $m[2];
            }
        }

        return $values;
    }
}
