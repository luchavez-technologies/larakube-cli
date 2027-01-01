<?php

namespace App\Commands\Plex;

use App\Contracts\PlexProvisionable;
use App\Data\ConfigData;
use App\Enums\RenderDriver;
use App\Enums\StorageDriver;
use App\Services\Databases\DatabaseLogins;
use App\Services\Kubectl;
use App\Services\PlexService;
use App\Traits\InteractsWithPlex;
use App\Traits\InteractsWithProjectConfig;
use App\Traits\LaraKubeOutput;
use App\Traits\ResolvesEnvironmentContext;
use App\Traits\SyncsClusterSecrets;
use App\Traits\WiresTenantDbSecrets;
use Illuminate\Support\Facades\Process;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\multiselect;

use Laravel\Prompts\Prompt;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

class PlexJoinCommand extends Command
{
    use InteractsWithPlex, InteractsWithProjectConfig, LaraKubeOutput, ResolvesEnvironmentContext, SyncsClusterSecrets, WiresTenantDbSecrets;

    protected $signature = 'plex:join
        {environment? : Environment to join to the Commons — "local" (default) or a cloud environment. Omit to be prompted.}
        {--context= : Target a specific kube-context (defaults to the environment\'s saved target, or the current context for local)}
        {--service=* : Specific service(s) to join (e.g. postgres, redis). Omit to join all eligible services.}
        {--migrate : Auto-migrate existing self-hosted data into the Commons instead of refusing to join}
        {--fresh : Discard existing self-hosted data instead of migrating it — deletes the self-hosted deployment/PVC and joins Commons empty}
        {--private-storage : Keep this app\'s bucket private: files then load only through signed links (temporaryUrl), not Storage::url()}';

    protected $description = 'Join this project to the shared Commons as a Tenant';

    public function handle(): int
    {
        $this->renderHeader();
        $this->laraKubeInfo('LaraKube Plex — Join the Commons');

        // --no-interaction here is a Symfony console OPTION, but confirm()/
        // multiselect() below are raw Laravel\Prompts calls, which decide
        // interactivity from whether STDIN is a real TTY — completely
        // unaware of that option. Without this, plex:migrate's own nested
        // `$this->call('plex:join', ['--no-interaction' => true, ...])`
        // (its documented "forced non-interactive regardless of how THIS
        // command was run") silently failed to suppress re-prompting on a
        // real terminal — confirmed live 2026-07-31: the finalize call
        // re-asked "Continue anyway?" instead of resolving to its default.
        if ($this->option('no-interaction')) {
            Prompt::interactive(false);
        }

        if (! $this->isLaraKubeProject()) {
            return 1;
        }

        $projectPath = getcwd();
        $config = $this->getProjectConfig($projectPath);

        if (! $config) {
            return 1;
        }

        $env = $this->resolvePlexEnvironment($config);

        if ($env === 'local') {
            $this->laraKubeWarn('You are joining Plex in a local environment.');
            $this->line('  <fg=gray>Its Commons data outlives <fg=yellow>larakube down</>; <fg=yellow>larakube down --full</> or <fg=yellow>--vols</> evicts it.</>');
            $this->newLine();

            // The warning still prints, but the question is only asked of a
            // human. Prompt::interactive(false) above resolves confirm() to its
            // default — and this default is "abort" — so every programmatic
            // local join (new's post-scaffold join, plex:migrate's nested
            // finalize call) returned 0 having done absolutely nothing, which
            // callers correctly read as success.
            if (! $this->option('no-interaction') && ! confirm('Continue anyway?', false)) {
                return 0;
            }
        }

        // 1. Which of this app's services are Commons-eligible?
        $services = $this->resolveTenantServices($config);

        $serviceOption = array_filter((array) $this->option('service'));

        // Files kept in an outside bucket stay there: joining again for another service must not bring
        // them back to this server. Naming the storage with --service does.
        if ($serviceOption === [] && $config->storesFilesOutside($env)) {
            $services = array_values(array_diff($services, [$config->getObjectStorage()?->commonsServiceName()]));
        }

        if (! empty($serviceOption)) {
            $filtered = [];
            foreach ($serviceOption as $svc) {
                $normalized = strtolower(trim((string) $svc));
                $normalized = match ($normalized) {
                    'database', 'db', 'postgresql' => 'postgres',
                    'cache' => 'redis',
                    'storage', 's3' => 'seaweedfs',
                    'search' => 'meilisearch',
                    'browser' => 'headless-shell',
                    default => $normalized,
                };
                if (in_array($normalized, $services, true)) {
                    $filtered[] = $normalized;
                }
            }
            if (! empty($filtered)) {
                $services = array_values(array_unique($filtered));
            }
        }

        if (empty($services)) {
            $this->laraKubeError('No Commons-eligible services found. Plex shares a database (Postgres/MySQL/MariaDB), Valkey, Meilisearch or S3;');
            $this->laraKubeLine('  this app declares none that are shareable (SQLite / Memcached / database-cache are not shared).');

            return 1;
        }

        // 2. Target the environment's OWN context (never the current/global one) —
        //    recording the deploy target once if it isn't saved yet. No switching.
        //    For local: skip cloud-capture; null context = current kubectl context.
        //    --context always wins over either — the only way to avoid silently
        //    targeting whatever kubectl's current context happens to be, which a
        //    concurrently-running tool can flip out from under you. Found live
        //    2026-08-01: a "local" join landed on the production droplet this way.
        $override = (string) ($this->option('context') ?: '');

        if ($override !== '') {
            $context = $override;
        } elseif ($env === 'local') {
            $context = null;
        } else {
            [$config, $context] = $this->resolveEnvironmentContext($config, $env, $projectPath);

            if (! $context) {
                $this->laraKubeError("No deploy target for '{$env}'. Run `larakube cloud:init` (or set environments.{$env}.cloud).");

                return 1;
            }
        }

        // Every Commons call below goes through this one service, so they all
        // target the context resolved above.
        $plex = new PlexService($context);
        $tenant = $plex->plexTenantIdentifier($config->getName(), $env);

        if (! $this->environmentContextReachable($context)) {
            $this->laraKubeError("Cluster context '{$context}' is unreachable. Check the server / re-run cloud:init.");

            return 1;
        }

        $this->line("  <fg=gray>Tenant:</> <fg=cyan>{$tenant}</>  <fg=gray>env:</> <fg=cyan>{$env}</>  <fg=gray>context:</> <fg=cyan>".($context ?: 'current').'</>');
        $this->laraKubeNewLine();

        // Pick which eligible services to share on the Commons — you can join a
        // SUBSET (e.g. Redis but keep MySQL self-hosted). Everything downstream
        // (bootstrap, allocation, .env) is driven by this list.
        if (! $this->option('no-interaction') && empty($serviceOption)) {
            $services = multiselect(
                label: "Which services should '{$tenant}' join on the Commons?",
                options: array_combine($services, $services),
                default: $services,
                hint: 'Space to toggle · deselect any you want to keep self-hosted.',
            );
        }

        if (empty($services)) {
            $this->laraKubeInfo('No services selected — nothing to join.');

            return 0;
        }

        // 3. Re-running this for an already-joined tenant is always safe —
        //    no flag needed. Allocation below (registerStaticRole, redis
        //    index reuse, allocateDatabase) is idempotent for services
        //    already joined, so this doubles as "add a new service" (pick
        //    more in the multiselect below) with zero risk of resetting an
        //    unrelated credential as a side effect. A dedicated --rotate
        //    flag used to live here and force a credential reset as part of
        //    this same run — removed 2026-08-01: a flag on plex:join for
        //    "actually reset the password" was exactly the kind of hidden,
        //    easy-to-miss distinct operation this CLI avoids elsewhere
        //    (sso:grant/sso:revoke, cluster:grant/cluster:revoke). Resetting
        //    a tenant's credentials is plex:rotate's job now, exclusively.
        $registry = $plex->registry();

        if (isset($registry['tenants'][$tenant])) {
            $this->line("  <fg=gray>'{$tenant}' is already a tenant — reviewing its Commons services.</>");
        }

        // 4. Existing-data guard: never silently strand a self-hosted DB or
        //    object storage bucket — detect it and either delegate to
        //    plex:migrate (copy first) or drop that service to mixed mode.
        $existingData = $this->detectExistingData($config, $env, $services, $plex);

        if (! empty($existingData)) {
            $labels = array_map(fn (array $d) => $d['label'], $existingData);
            $plural = count($labels) > 1;
            $this->laraKubeWarn('Existing self-hosted data found for: '.implode(', ', $labels).'.');

            if ($this->option('fresh')) {
                // Discard instead of migrate: delete the self-hosted PVC(s)
                // and let every originally-selected service (these included)
                // join Commons empty — the opposite of "mixed mode" below,
                // which instead keeps them self-hosted untouched.
                $this->laraKubeLine('  <fg=gray>--fresh: discarding it instead of migrating — joining Commons empty.</>');
                $namespace = $config->getNamespace($env);
                $kubectl = $plex->kubectl();

                foreach ($existingData as $service => $target) {
                    $released = false;
                    $this->withSpin("Releasing self-hosted '{$target['label']}' ({$target['pvc']})...", function () use ($kubectl, $namespace, $service, $target, &$released): void {
                        $released = $this->releaseSelfHostedPvc($kubectl, $namespace, $target['pvc'], $service);
                    });

                    if (! $released) {
                        $this->laraKubeWarn("'{$target['pvc']}' is still Terminating — run `larakube up` afterward to fully remove it.");
                    } else {
                        $this->line("  <fg=gray>Deleted:</> {$target['pvc']}");
                    }
                }
            } else {
                $this->laraKubeLine('  Joining now would point '.($plural ? 'them' : 'it').' at an EMPTY Commons '.($plural ? 'services' : 'service').' and strand that data.');

                // --migrate is the explicit shortcut for "yes, migrate now" —
                // skips the question entirely. Otherwise ALWAYS ask: this decision
                // (copy real data now vs. do your own backup and run plex:migrate
                // later) deserves its own explicit answer every time.
                $shouldMigrate = $this->option('migrate')
                    || (! $this->option('no-interaction') && confirm('Migrate this data into the Commons now instead of refusing to join?', false));

                if ($shouldMigrate) {
                    $this->laraKubeNewLine();
                    $this->laraKubeInfo('Delegating to plex:migrate to copy the existing data first…');
                    $this->laraKubeNewLine();

                    // No --yes to forward — --no-interaction (if this run has it)
                    // propagates to the nested call automatically. --context is
                    // forwarded explicitly so migrate targets the same cluster
                    // this run resolved to, rather than re-resolving it.
                    return $this->call('plex:migrate', array_filter([
                        'environment' => $env,
                        '--context' => $context,
                    ]));
                }

                // Declined — mixed mode: drop those specific services, keep the rest.
                $services = array_values(array_diff($services, array_keys($existingData)));

                if (empty($services)) {
                    $this->laraKubeInfo('No services left to join — nothing to do.');

                    return 0;
                }
            }
        }

        // 5. Ensure the Commons exists and offers what we need.
        if (! $this->ensureCommons($services, $plex)) {
            return 1;
        }

        // A paused service (ADR 0030) has no pod to set this app up on: start it first, like
        // `larakube up` does, before anything here changes.
        foreach ($services as $service) {
            if (! $this->ensurePlexServiceRunning($service, $plex->kubectl())) {
                continue;
            }

            $started = $this->withSpin("Starting the paused Commons {$service}...", fn (): bool => Kubectl::fromPrefix($plex->kubectl())->rolloutStatus(PlexService::NAMESPACE, $service)->ok);
            if (! $started) {
                $this->laraKubeError("The Commons {$service} is paused and didn't start.");
                $this->laraKubeLine("  <fg=gray>Fix:</> larakube plex:start {$env} --service={$service}, then run this command again.");

                return 1;
            }
        }

        // 6. Allocate this tenant in the Commons ($registry, $tenant already
        //    resolved in step 3 above).
        $redisIndex = null;
        if (in_array('redis', $services, true)) {
            $redisIndex = $registry['tenants'][$tenant]['redis_index']
                ?? $plex->allocateRedisDbIndex($plex->registryUsedRedisIndexes($registry));

            if ($redisIndex === null) {
                // Drop only Redis: .env, the managed/plex markers and heal's
                // delete-patches all read $services, so Redis keeps its own pod.
                $this->laraKubeWarn('The Commons Valkey is full (16 logical DBs) — this app keeps its own Valkey pod.');
                $this->laraKubeLine('  <fg=gray>Free a slot with</> <fg=cyan>larakube plex:evict '.$env.' --tenant=…</><fg=gray>, then re-run</> <fg=cyan>larakube plex:join '.$env.'</><fg=gray>.</>');
                $this->laraKubeNewLine();

                $services = array_values(array_diff($services, ['redis']));

                if ($services === []) {
                    $this->laraKubeError('Valkey was the only service to join — nothing left to do.');

                    return 1;
                }
            }
        }

        // Redis: a login of the app's own, allowed on its index only, delivered to its
        // redis-login Secret and checked by logging in (ADR 0052).
        if ($redisIndex !== null) {
            $redisLogin = $this->projectRedisLogin($config, $env, $plex, $services, (int) $redisIndex);

            if ($redisLogin === null || ! $this->ensureRedisLogin($redisLogin, $plex)) {
                return 1;
            }
        }

        // Database: the tenant's declared engine (Postgres/MySQL/MariaDB) maps to its own Commons
        // service. DatabaseLogins creates the login, has its owner (OpenBao, or a cluster Secret
        // without it) set the password, delivers it to the app's database-login Secret and logs in
        // with it (ADR 0052). The password never goes into .env.
        $dbDriver = $config->getDatabase();
        $dbService = $dbDriver?->commonsServiceName();
        $databaseJoined = $dbDriver !== null && $dbService !== null && in_array($dbService, $services, true);
        if ($databaseJoined) {
            $login = $this->projectDatabaseLogin($config, $env, $plex, $services);

            if ($login === null || ! $this->ensureDatabaseLogin($login, $plex)) {
                return 1;
            }

            $plex->registerTenantDatabase($tenant, $dbDriver);
        }

        // Object storage: a bucket of the app's own on the Commons backend the app declared
        // (its StorageDriver's service and port), and a key allowed on that bucket only. The
        // key goes to the app's storage-login Secret, never into .env (ADR 0052).
        $s3 = null;
        $storage = $config->getObjectStorage();
        if ($storage !== null && in_array($storage->commonsServiceName(), $services, true)) {
            $svc = $storage->commonsServiceName();
            $bucket = $plex->plexBucketName($tenant);
            $s3 = [
                'service' => $svc,
                'port' => $storage->port(),
                'host' => $plex->commonsSpec()['services'][$svc]['host'] ?? null,  // public host for AWS_URL
            ];

            if (! $this->allocateStorageBucket($storage, $bucket, $plex)) {
                return 1;
            }

            if (! $this->option('private-storage') && ! $this->allowPublicReads($storage, $bucket, $plex)) {
                return 1;
            }

            $storageLogin = $this->projectStorageLogin($config, $env, $plex, $services);
            if ($storageLogin === null || ! $this->ensureStorageLogin($storageLogin, $plex)) {
                return 1;
            }
        }

        // Search: nothing to allocate (Meilisearch isolates by index name, not by
        // per-tenant credentials) — we only need the shared Commons master key so
        // the tenant's MEILISEARCH_* can be repointed off its own deleted pod.
        $search = null;
        $scout = $config->getScoutDriver();
        $scoutService = $scout?->commonsServiceName();
        if ($scout !== null && $scoutService !== null && in_array($scoutService, $services, true)) {
            $meiliKey = $plex->meiliKey();

            if ($meiliKey === null) {
                $this->laraKubeError('Commons Meilisearch master key (plex-admin) not found. Re-run `larakube plex:init`.');

                return 1;
            }

            $search = ['service' => $scoutService, 'port' => $scout->port(), 'key' => $meiliKey];
        }

        // 7. Record the allocation (db + redis index + s3 bucket/backend; never
        //    secrets). namespace lets plex:rotate — which can target any
        //    tenant by name via --tenant, without that tenant's project
        //    checked out locally — force a reconcile/restart after resetting
        //    an OpenBao-wired tenant's credential, instead of just hoping
        //    ESO's refreshInterval eventually notices. Added 2026-08-01.
        $registry = $plex->registryAdd($registry, $tenant, [
            'db' => $dbService !== null ? $tenant : null,
            'db_service' => $dbService,            // which engine holds this tenant's DB (Postgres/MySQL/MariaDB)
            'redis_index' => $redisIndex,
            's3_bucket' => $s3 !== null ? $plex->plexBucketName($tenant) : null,
            's3_service' => $s3['service'] ?? null,
            'namespace' => $config->getNamespace($env),
        ]);
        $plex->saveRegistry($registry);

        // Nothing from this join goes into OpenBao's environment-wide keys: those are shared by
        // every project on the cluster, so one project's join would overwrite another's. The
        // database password and the app's own S3 key were delivered above, to Secrets of their own.

        // 8. Write tenant config (.env + managed). The database password stays out of .env: it
        //    lives only in the database-login Secret, so nothing can go stale (ADR 0052).
        $this->writeTenantConfig($projectPath, $config, $env, $tenant, '', $redisIndex, $services, $s3, $search, $databaseJoined);

        // 9. Regenerate manifests so this env's overlay DROPS the now-managed
        //    services (heal writes their delete-patches) instead of shipping
        //    duplicates next to the Commons — the deploy applies committed
        //    manifests, so this can't be left to the user to remember. --force
        //    keeps it non-interactive; the .plex markers stop heal from
        //    clobbering the Commons .env values written above.
        $this->laraKubeNewLine();
        if ($this->callSilent('heal', ['--force' => true]) === 0) {
            $this->laraKubeInfo("Regenerated manifests — '{$env}' now deploys against the Commons (no duplicate pods).");
        } else {
            $this->laraKubeWarn('Could not auto-regenerate manifests. Run `larakube heal --force` before deploying,');
            $this->laraKubeLine("  or '{$env}' will ship its own ".implode('/', $services).' pods alongside the Commons.');
        }

        $this->printNext($env);

        return 0;
    }

    /**
     * Map the app's declared drivers to Commons service names. MVP: Postgres +
     * Redis (their enum values are 'postgres' / 'redis', which match both the
     * Commons service name and the `managed` value the deploy-skip checks).
     *
     * @return array<int, string>
     */
    protected function resolveTenantServices(ConfigData $config): array
    {
        // Enum-driven via PlexProvisionable: each driver declares its Commons
        // service + whether it's wired yet. Warn about drivers that map to a
        // Commons service but aren't ready (they stay self-hosted), then return
        // the plex-ready set.
        $drivers = array_filter([
            $config->getDatabase(),
            ...$config->getCacheDrivers(),
            $config->getScoutDriver(),
            $config->getObjectStorage(),
            $config->getBrowser(),
        ]);

        foreach ($drivers as $driver) {
            if ($driver instanceof PlexProvisionable
                && ! $driver->isPlexReady()
                && $driver->commonsServiceName() !== null) {
                $this->laraKubeWarn("Commons sharing for '{$driver->commonsServiceName()}' isn't available yet — it stays self-hosted in this env.");
            }
        }

        return $this->projectCommonsServices($config);
    }

    /**
     * Detect which of the services about to be joined still hold real
     * self-hosted data — an existing PVC, not yet Commons-managed — for
     * BOTH the database and object storage (either would silently strand
     * real data if we just repointed .env at an empty Commons service).
     *
     * @param  array<int, string>  $services
     * @return array<string, array{label: string, pvc: string}>
     */
    protected function detectExistingData(ConfigData $config, string $env, array $services, PlexService $plex): array
    {
        $namespace = $config->getNamespace($env);
        // getManaged(), NOT getExternallyHosted(): a config can claim `plex`
        // without having joined, and treating that as joined would skip this
        // check and strand a live volume.
        $managed = $config->getManaged($env);
        $found = [];

        $dbDriver = $config->getDatabase();
        $dbService = $dbDriver?->commonsServiceName();
        if ($dbDriver !== null && $dbService !== null && in_array($dbService, $services, true) && ! in_array($dbService, $managed, true)) {
            $pvc = $config->getName().'-'.$dbService.'-pvc';
            if ($this->pvcExists($pvc, $namespace, $plex)) {
                $found[$dbService] = ['label' => $dbDriver->getLabel(), 'pvc' => $pvc];
            }
        }

        $storage = $config->getObjectStorage();
        $storageService = $storage?->commonsServiceName();
        if ($storage !== null && $storageService !== null && in_array($storageService, $services, true) && ! in_array($storageService, $managed, true)) {
            $pvc = $config->getName().'-'.$storage->value.'-pvc';
            if ($this->pvcExists($pvc, $namespace, $plex)) {
                $found[$storageService] = ['label' => $storage->getLabel(), 'pvc' => $pvc];
            }
        }

        return $found;
    }

    /** Whether a PVC exists in the given namespace, on the Commons' target cluster. */
    protected function pvcExists(string $pvc, string $namespace, PlexService $plex): bool
    {
        return trim(Process::run(
            $plex->kubectl().' get pvc '.escapeshellarg($pvc).' -n '.escapeshellarg($namespace).' -o name',
        )->output()) !== '';
    }

    /**
     * Write the Commons connection values into .env.{env} (lock-aware) and add
     * the services to environments.{env}.managed so the app stops deploying its
     * own pods.
     */
    protected function writeTenantConfig(string $projectPath, ConfigData $config, string $env, string $tenant, string $password, ?int $redisIndex, array $services, ?array $s3 = null, ?array $search = null, bool $dbHandledByOpenBao = false): void
    {
        $values = $this->commonsEnvValues(
            $tenant,
            $password,
            $redisIndex,
            $services,
            $s3,
            $search,
            $config->framework?->usesDatabaseUrl() ?? false,
        );
        $database = $config->getDatabase();
        if ($config->framework?->usesDatabaseUrl()
            && $database !== null
            && in_array($database->commonsServiceName(), $services, true)
            && isset($values['DB_HOST'], $values['DB_DATABASE'], $values['DB_USERNAME'], $values['DB_PASSWORD'])) {
            $values['DATABASE_URL'] = $database->connectionUrl(
                (string) $values['DB_USERNAME'],
                (string) $values['DB_PASSWORD'],
                (string) $values['DB_HOST'],
                (string) $values['DB_DATABASE'],
            ) ?? '';
        }

        // Chrome answers only requests addressed to an IP address, so the app gets the Commons Service's.
        $browser = $config->getBrowser();
        if ($browser !== null && in_array($browser->value, $services, true)) {
            $ip = $this->plex()->serviceClusterIp($browser->value);
            if ($ip === null) {
                throw new RuntimeException('The Plex Commons has no headless browser to share yet. Run `larakube plex:init` again, then join.');
            }
            $values += RenderDriver::connection($ip, $browser->port());
        }

        // Not just omitted from what's WRITTEN — actively stripped from what's
        // already there. Omission alone leaves a stale DB_PASSWORD line from
        // before this tenant became OpenBao-managed sitting in the file
        // forever, silently diverging from the real (rotating) value.
        $removeKeys = [];
        if ($s3 !== null && ! isset($s3['access'])) {
            // The app's own S3 key lives in its storage-login Secret.
            $removeKeys[] = 'AWS_ACCESS_KEY_ID';
            $removeKeys[] = 'AWS_SECRET_ACCESS_KEY';
        }
        if ($dbHandledByOpenBao) {
            unset($values['DB_PASSWORD']);
            $removeKeys[] = 'DB_PASSWORD';
            if ($config->framework?->usesDatabaseUrl()) {
                unset($values['DATABASE_URL']);
                $removeKeys[] = 'DATABASE_URL';
            }
        }

        // Local reads .env (what the hostPath-mounted pod loads); cloud envs use
        // .env.{env}. The old production special-case was a no-op and missed local.
        $envFile = $env === 'local' ? '.env' : ".env.{$env}";

        if ($config->isLocked($envFile)) {
            $this->laraKubeWarn("{$envFile} is locked — add these manually:");
            foreach ($values as $key => $value) {
                $this->laraKubeLine("    {$key}={$value}");
            }
        } else {
            $envPath = $projectPath.'/'.$envFile;
            $content = file_exists($envPath)
                ? (string) file_get_contents($envPath)
                : (file_exists($projectPath.'/.env') ? (string) file_get_contents($projectPath.'/.env') : '');
            file_put_contents($envPath, $this->applyEnvValues($content, $values, $removeKeys));
            $this->line("  <fg=gray>Wrote Commons connection to</> {$envFile}");
        }

        // environments.{env}.managed += services (so the deploy skips their pods),
        // and .plex += services so env-sync (heal/regenerate) never recomputes
        // their connection and clobbers the Commons values we just wrote to .env.
        $data = $config->toArray();
        $data['environments'][$env]['managed'] = array_values(array_unique(array_merge(
            $data['environments'][$env]['managed'] ?? [],
            $services,
        )));
        $data['environments'][$env]['plex'] = array_values(array_unique(array_merge(
            $data['environments'][$env]['plex'] ?? [],
            $services,
        )));
        ConfigData::from($data)->saveToFile($projectPath);
        $this->line('  <fg=gray>Marked managed + plex in .larakube.json:</> '.implode(', ', $services));
    }

    /**
     * A Laravel app's Storage::url() links load in the browser only if the bucket serves unsigned
     * reads, which the Commons refuses by default. Re-running for a bucket that is already public
     * changes nothing.
     */
    protected function allowPublicReads(StorageDriver $storage, string $bucket, PlexService $plex): bool
    {
        if ($storage !== StorageDriver::SEAWEEDFS) {
            $this->laraKubeWarn("Public file links aren't available on the Commons {$storage->getLabel()} yet: '{$bucket}' stays private, so files load only through signed links (temporaryUrl).");

            return true;
        }

        if (! $plex->servesPublicBuckets()) {
            $this->laraKubeError("This Commons predates public file links, so '{$bucket}' can't be made public-read yet and Storage::url() links won't load.");
            $this->laraKubeLine('    Run `larakube plex:init` to update the Commons (it keeps existing data), then re-run this command.');

            return false;
        }

        if (in_array($bucket, $plex->publicBuckets(), true)) {
            return true;
        }

        $this->laraKubeStep("Letting browsers load files from {$bucket}");

        $error = null;
        $this->withSpin("Making '{$bucket}' public-read (SeaweedFS restarts for a few seconds)...", function () use ($plex, $bucket, &$error): bool {
            $error = $plex->makeBucketPublic($bucket);

            return $error === null;
        });

        if ($error !== null) {
            $this->laraKubeError("Could not make '{$bucket}' public-read, so Storage::url() links won't load. Re-run this command to retry.");
            foreach (array_slice(explode("\n", $error), -4) as $line) {
                $this->laraKubeLine('    '.$line);
            }

            return false;
        }

        return true;
    }

    protected function printNext(string $env): void
    {
        $this->laraKubeNewLine();
        $this->laraKubeInfo('✅ Joined the Commons.');
        $this->line('  Next:');

        // Local joins write straight to .env and apply via `larakube up` — the
        // git-commit + cloud:configure --only=ci steps are cloud-only ceremony.
        if ($env === 'local') {
            $this->line('    1. <fg=yellow>larakube up</> — apply the Commons connection to your local cluster.');
            $this->line('    2. The app now uses the Commons, not its own pods.');

            return;
        }

        $this->line('    1. <fg=yellow>git add . && git commit</> (blueprint + regenerated manifests now target the Commons)');
        $this->line("    2. <fg=yellow>larakube dotenv:push {$env}</> (send the new Commons connection to the cluster)");
        $this->line('    3. Deploy as usual — the app now uses the Commons, not its own pods.');
    }
}
