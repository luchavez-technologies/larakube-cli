<?php

namespace App\Apps;

use App\Apps\Commons\BrowserHandler;
use App\Apps\Commons\CommonsHandler;
use App\Apps\Commons\CommonsRequest;
use App\Apps\Commons\DatabaseHandler;
use App\Apps\Commons\RedisHandler;
use App\Apps\Commons\StorageHandler;
use App\Enums\RenderDriver;
use App\Enums\StorageDriver;
use App\Services\Kubectl;
use App\Services\PlexService;
use Closure;
use LaraKube\AppSchema\AppSpec;
use LaraKube\AppSchema\ExpressionEvaluator;
use LaraKube\AppSchema\Vocabulary;
use RuntimeException;

/**
 * Gives a data app what it declares under `requires` on the Plex Commons: for each service its
 * own resource and its own login (ADR 0048 amendment). This class only picks the Commons service
 * for each requirement and hands it to that kind's CommonsHandler. Safe to run any number of times.
 */
final class CommonsAllocator
{
    /** Each `requires` key and the kind of Commons service it asks for. */
    public const KINDS = [
        'database' => 'database',
        'postgres' => 'database',
        'mysql' => 'database',
        'mariadb' => 'database',
        'redis' => 'redis',
        's3' => 's3',
        'search' => 'search',
        'meilisearch' => 'search',
        'headless_chrome' => 'browser',
    ];

    /** The engines `requires.database.engines` may list. SQLite is a file, not a Commons service. */
    public const DATABASE_ENGINES = Vocabulary::DATABASE_ENGINES;

    /** @var Closure(Kubectl): PlexService */
    private readonly Closure $plexFor;

    /** @var array<string, CommonsHandler> */
    private readonly array $handlers;

    /**
     * @param  (Closure(Kubectl): PlexService)|null  $plexFor
     * @param  array<string, CommonsHandler>  $handlers  Per kind, to replace a default (tests).
     */
    public function __construct(?Closure $plexFor = null, array $handlers = [])
    {
        $this->plexFor = $plexFor ?? static fn (Kubectl $kubectl): PlexService => new PlexService($kubectl->context);
        $this->handlers = $handlers + [
            'database' => new DatabaseHandler,
            'redis' => new RedisHandler,
            's3' => new StorageHandler,
            'browser' => new BrowserHandler,
        ];
    }

    /**
     * The bindings with every Commons service the app requires filled in. Services bound to an
     * external provider, and bindings the caller already supplied, are left as they are.
     *
     * @param  array<string, array<string, mixed>>  $bindings
     * @param  array<string, mixed>  $inputs  The install's inputs, defaults included, for each requirement's `when`.
     * @return array<string, array<string, mixed>>
     */
    public function allocate(Kubectl $kubectl, AppSpec $spec, string $namespace, string $instance, array $bindings, bool $localCluster, array $inputs = []): array
    {
        $wanted = $this->wanted($spec, $bindings, $inputs);
        if ($wanted === []) {
            return $bindings;
        }

        $plex = ($this->plexFor)($kubectl);
        $commons = $plex->commonsSpec();
        $offered = $commons === null ? [] : $plex->enabledCommonsServices($commons);

        foreach ($wanted as $key => [$kind, $candidates, $optional]) {
            $bound = $bindings[$key]['database'] ?? null;
            if ($bound !== null && $bound !== $spec->commonsTenant($instance)) {
                throw new RuntimeException("{$spec->name} needs another database, and can't get one beside '{$bound}', a name LaraKube didn't choose. Nothing was changed.");
            }

            $service = $this->firstOffered($candidates, $offered);

            if ($service === null) {
                if ($optional) {
                    continue;
                }

                $what = $kind === 'database' ? implode(' or ', $candidates) : $key;

                throw new RuntimeException($commons === null
                    ? "{$spec->name} needs the Plex Commons ({$what}). Install Plex Commons on this server first."
                    : "{$spec->name} needs {$what} on the Plex Commons, which doesn't offer it yet. Add it on the Plex Commons page first.");
            }

            if ($service === 'sqlite') {
                $bindings[$key] = ['source' => 'sqlite', 'engine' => 'sqlite'] + ($bindings[$key] ?? []);

                continue;
            }

            $handler = $this->handlers[$kind] ?? null;
            if ($handler === null) {
                if ($optional) {
                    continue;
                }

                throw new RuntimeException("{$spec->name} needs {$key} from the Plex Commons, which this LaraKube CLI can't give apps yet.");
            }

            $bindings[$key] = $handler->allocate(new CommonsRequest($plex, $spec, $key, $service, $namespace, $instance, $localCluster)) + ($bindings[$key] ?? []);
        }

        return $bindings;
    }

    /**
     * Stops a new install whose files people's browsers load straight from the storage
     * (`requires.s3.public_url: required`) when that storage would be the Commons one and it has
     * no public address: every file link the app hands out would point inside the server.
     *
     * @param  array<string, array<string, mixed>>  $bindings
     * @param  array<string, mixed>  $inputs
     */
    public function assertFilesReachable(Kubectl $kubectl, AppSpec $spec, array $bindings, array $inputs = []): void
    {
        if (! $spec->requiresPublicFileAddress()) {
            return;
        }

        $wanted = $this->wanted($spec, $bindings, $inputs)['s3'] ?? null;
        if ($wanted === null) {
            return;
        }

        $plex = ($this->plexFor)($kubectl);
        $commons = $plex->commonsSpec();
        $service = $commons === null ? null : $this->firstOffered($wanted[1], $plex->enabledCommonsServices($commons));
        // A Commons without object storage is the allocator's to report.
        if ($service === null || $plex->s3Endpoints(StorageDriver::from($service))['publicHost'] !== null) {
            return;
        }

        throw new RuntimeException("{$spec->name} hands people links to its files, and this server's file storage has no public address yet. Set a file address on Plex Commons first (`larakube plex:init --s3-host=<address>`), or keep the app's files outside the server. Nothing was changed.");
    }

    /**
     * Whether the install would take the Commons browser: the app asks for one and nothing has bound it yet.
     *
     * @param  array<string, array<string, mixed>>  $bindings
     * @param  array<string, mixed>  $inputs
     */
    public function wantsBrowser(AppSpec $spec, array $bindings, array $inputs = []): bool
    {
        return isset($this->wanted($spec, $bindings, $inputs)[OwnBrowser::KEY]);
    }

    /**
     * What the allocator will create on the Plex Commons for this install, in words, such as
     * ['database', 'Valkey']. Empty when the app needs nothing there.
     *
     * @param  array<string, array<string, mixed>>  $bindings
     * @param  array<string, mixed>  $inputs
     * @return list<string>
     */
    public function needs(AppSpec $spec, array $bindings, array $inputs = []): array
    {
        $words = [];

        foreach ($this->wanted($spec, $bindings, $inputs) as [$kind, $candidates]) {
            if ($candidates === ['sqlite']) {
                continue;
            }

            $words[] = match ($kind) {
                'database' => 'database',
                'redis' => 'Valkey',
                's3' => 'storage',
                'search' => 'search',
                'browser' => 'headless browser',
                default => $kind,
            };
        }

        return array_values(array_unique($words));
    }

    /**
     * The requirements to allocate, as key => [kind, Commons services in order of preference, optional].
     *
     * @param  array<string, array<string, mixed>>  $bindings
     * @param  array<string, mixed>  $inputs
     * @return array<string, array{0: string, 1: list<string>, 2: bool}>
     */
    private function wanted(AppSpec $spec, array $bindings, array $inputs): array
    {
        $wanted = [];
        $evaluator = new ExpressionEvaluator;

        foreach ($spec->requires as $key => $requirement) {
            // A requirement the inputs turn off, such as Postgres for an app installed on SQLite.
            $when = $requirement['when'] ?? null;
            if (is_string($when) && $when !== '' && ! $evaluator->evaluate($when, $inputs)) {
                continue;
            }

            $kind = self::KINDS[$key] ?? null;
            $binding = $bindings[$key] ?? [];
            $source = (string) ($binding['source'] ?? $requirement['source'] ?? 'commons');

            if ($kind === null || $source !== 'commons') {
                continue;
            }

            // The caller already chose where this lives (for example Cloud adopting a live install).
            // A newer package can add a database to one already bound: allocating again creates only that.
            $lacksDatabase = $key === 'database' && array_diff($spec->extraDatabases(), array_keys((array) ($binding['extra'] ?? []))) !== [];
            if ((isset($binding['database']) && ! $lacksDatabase) || isset($binding['db_index']) || isset($binding['bucket']) || isset($binding['index_prefix'])) {
                continue;
            }

            $wanted[$key] = [$kind, $this->candidates($key, $kind, $requirement, $binding), (bool) ($requirement['optional'] ?? false)];
        }

        return $wanted;
    }

    /**
     * The Commons services that can meet a requirement, best first. A database lists its engines
     * (the caller's `engine` wins); object storage takes whichever backend the Commons runs.
     *
     * @param  array<string, mixed>  $requirement
     * @param  array<string, mixed>  $binding
     * @return list<string>
     */
    private function candidates(string $key, string $kind, array $requirement, array $binding): array
    {
        if (isset($binding['engine']) && is_string($binding['engine']) && $binding['engine'] !== '') {
            return [$binding['engine']];
        }

        return match ($kind) {
            'database' => $key === 'database'
                ? array_values(array_map(strval(...), (array) ($requirement['engines'] ?? ['postgres'])))
                : [$key],
            's3' => array_map(static fn (StorageDriver $driver): string => $driver->value, StorageDriver::cases()),
            'search' => ['meilisearch'],
            'browser' => [RenderDriver::HEADLESS_CHROME->value],
            default => [$key],
        };
    }

    /**
     * @param  list<string>  $candidates
     * @param  list<string>  $offered
     */
    private function firstOffered(array $candidates, array $offered): ?string
    {
        foreach ($candidates as $candidate) {
            if ($candidate === 'sqlite' || in_array($candidate, $offered, true)) {
                return $candidate;
            }
        }

        return null;
    }
}
