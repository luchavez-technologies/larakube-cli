<?php

namespace App\Commands\Cloud;

use App\Apps\AppLifecycleManager;
use App\Apps\AppSpecStore;
use App\Enums\ClusterTool;
use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Services\PlexService;
use App\Services\ToolRegistry;
use App\Services\Tools\InitOption;
use App\Services\Tools\ToolInitSpec;
use App\Support\Console\MaskedLogOutput;
use App\Traits\EmitsJsonOutput;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use Illuminate\Support\Facades\Artisan;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * Installs one app for LaraKube Cloud, with a short-lived kubeconfig it hands to the runner. Only
 * the apps listed here can be installed this way, and each gets only the flags its own *:init
 * accepts, so a request can't reach any other command or flag.
 */
class CloudAppsInstallCommand extends Command
{
    use EmitsJsonOutput, InstallsForLaraKubeCloud, LaraKubeOutput;

    /** Apps LaraKube Cloud can install. Each goes through tool:init, Plex Commons through plex:init. */
    public const APPS = [
        'plex',
        'openbao',
        'pocketbase',
        'wordpress',
        'erpnext',
        'vaultwarden',
        'outline',
        'teable',
        'documenso',
        'supabase',
        'directus',
        'windmill',
        'twenty',
        'grafana',
        'forgejo',
        'glitchtip',
        'penpot',
        'sendrec',
        'zitadel',
        'stalwart',
        'bulwark',
        'netbird',
        'headlamp',
        'livekit',
        'ocis',
        'matrix',
    ];

    protected $signature = 'cloud:apps:install
        {app : The app to install}
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--domain= : Host or base domain for the app}
        {--admin-email= : Email for the first admin account, for apps that create one}
        {--db= : Storage choice, for apps that offer one}
        {--plex-services= : Commons services for plex, comma-separated}
        {--no-plex : Bypass Plex Commons for apps that support standalone storage}
        {--vpn-only : Restrict access via NetBird VPN IP whitelisting}
        {--proxied= : Route through Cloudflare Proxy (1 or 0)}
        {--no-realtime : Skip Supabase Realtime}
        {--no-functions : Skip Supabase Edge Functions}
        {--no-imgproxy : Skip Supabase imgproxy}
        {--no-pooler : Skip Supabase connection pooler}
        {--no-logs : Skip Grafana Loki/Promtail}
        {--no-traces : Skip Grafana Tempo}
        {--with-exporter : Include Penpot Exporter}
        {--app-name= : Custom branding name}
        {--logo-url= : Custom logo URL}
        {--allow-registration : Allow public sign-up (Sendrec)}
        {--ignore-capacity : Bypass the cluster capacity check when explicitly confirmed by the user}
        {--guest= : Guest team token for isolated shared-server deployment}
        {--guest-memory= : Guest namespace memory request limit (e.g. 1Gi)}
        {--guest-cpu= : Guest namespace CPU request limit (e.g. 1)}
        {--guest-storage= : Guest namespace storage request limit (e.g. 5Gi)}
        {--guest-pods= : Guest namespace pod limit (e.g. 20)}
        {--release= : Data-app release version when installing a declarative release}
        {--path= : Local app.yaml directory when installing a declarative release}
        {--inputs-file= : Path to JSON or YAML inputs/bindings/oidc file for data-app releases}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Install an app for LaraKube Cloud with a short-lived kubeconfig';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $app = (string) $this->argument('app');
        $result = ['success' => false, 'app' => $app, 'host' => null, 'error' => null];

        try {
            $isDataApp = $this->isDataAppRequest($app);
            in_array($app, self::APPS, true) || $isDataApp || throw new InvalidArgumentException("LaraKube Cloud cannot install {$app}.");
            if ($isDataApp && ! $this->hasDataAppSource($app)) {
                throw new InvalidArgumentException("{$app} has no release to install: pass --release, --path or --inputs-file, or install it from LaraKube Cloud first.");
            }
            $guestRaw = trim((string) ($this->option('guest') ?: ''));
            $guestToken = $guestRaw !== '' ? GuestSpace::validateToken($guestRaw) : null;
            if ($guestToken !== null) {
                if ($app === 'plex' || in_array($app, ['openbao', 'zitadel', 'netbird'], true)) {
                    throw new InvalidArgumentException("{$app} cannot be installed in a guest namespace.");
                }
                $result['namespace'] = GuestSpace::namespace($guestToken);
            }

            if ($isDataApp) {
                $context = $this->useKubeconfig((string) $this->option('kubeconfig'));
                $arguments = $this->dataInstallArguments($app, $context, $guestToken);
                $result['host'] = $arguments['--domain'] ?? null;
                // Which release installed, so Cloud's activity can show where an install came from.
                $result['release'] = $arguments['--release'] ?? null;

                $output = new MaskedLogOutput($this->output);
                $exit = Artisan::call('app:install', $arguments, $output);
                $result['success'] = $exit === 0;
                $result['error'] = $exit === 0 ? null : $this->lastLines($output->fetch());

                if ($result['success']) {
                    $credentials = $this->captureDataAppCredentials(
                        $app,
                        $context,
                        is_string($result['host']) ? $result['host'] : null,
                    );

                    if ($credentials !== null) {
                        $result['credentials'] = $credentials;
                    }
                }
            } else {
                $command = $app === 'plex' ? 'plex:init' : 'tool:init';
                $context = $this->useKubeconfig((string) $this->option('kubeconfig'));
                $arguments = $this->initArguments($app, $context, $guestToken);
                $result['host'] = $arguments['--domain'] ?? null;

                // Streams to the Job log (stderr) as it runs, credentials masked.
                $output = new MaskedLogOutput($this->output);
                $exit = Artisan::call($command, $arguments, $output);
                $result['success'] = $exit === 0;
                $result['error'] = $exit === 0 ? null : $this->lastLines($output->fetch());

                if ($result['success'] && $app !== 'plex') {
                    $credentials = GuestSpace::runAs($guestToken, fn (): ?array => $this->captureCredentials(
                        ClusterTool::from($app),
                        $context,
                        is_string($result['host']) ? $result['host'] : null,
                    ));

                    if ($credentials !== null) {
                        $result['credentials'] = $credentials;
                    }
                }
            }
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        $result['success']
            ? $this->laraKubeInfo("✅ Installed {$app}.")
            : $this->laraKubeError((string) $result['error']);

        if ($json) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }

    /** @return array<string, mixed> */
    private function initArguments(string $app, string $context, ?string $guestToken = null): array
    {
        $arguments = ['environment' => 'production', '--context' => $context, '--no-interaction' => true];

        if ($app === 'plex') {
            // Every Commons engine the LaraKube CLI can provision, from the same catalog plex:show gives Desktop.
            $ready = array_keys(array_filter(app(PlexService::class)->commonsServiceCatalog(), fn (array $meta): bool => $meta['ready']));
            $services = array_values(array_filter(array_map(trim(...), explode(',', (string) $this->option('plex-services')))));
            $unknown = array_diff($services, $ready);
            if ($services === [] || $unknown !== []) {
                throw new InvalidArgumentException('Choose Commons services from: '.implode(', ', $ready).'.');
            }

            return [...$arguments, '--services' => implode(',', $services), '--confirm-commons-restart' => true];
        }

        $specByName = collect(ToolInitSpec::for(ClusterTool::from($app)))->keyBy('name');
        $accepted = $specByName->keys()->all();
        $arguments['--tool'] = $app;
        // The Install click in LaraKube Cloud is the user's confirmation, as Desktop's is: a runner
        // cannot answer the prompt, so an app that adds a service to a running Commons would fail.
        $arguments['--confirm-commons-restart'] = true;
        if (in_array('force', $accepted, true)) {
            $arguments['--force'] = true;
        }
        if ($this->option('ignore-capacity')) {
            $arguments['--ignore-capacity'] = true;
        }
        if ($guestToken !== null) {
            $arguments['--guest'] = $guestToken;
            foreach (['guest-memory', 'guest-cpu', 'guest-storage', 'guest-pods'] as $quotaOption) {
                $val = trim((string) ($this->option($quotaOption) ?: ''));
                if ($val !== '') {
                    $arguments["--{$quotaOption}"] = $val;
                }
            }
        }

        $domain = strtolower(trim((string) $this->option('domain')));
        if ($domain !== '' && in_array('domain', $accepted, true)) {
            if (preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain) !== 1) {
                throw new InvalidArgumentException("{$domain} is not a valid host.");
            }
            $arguments['--domain'] = $domain;
        }

        $email = trim((string) $this->option('admin-email'));
        if ($email !== '' && in_array('admin-email', $accepted, true)) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw new InvalidArgumentException('The admin email is not valid.');
            }
            $arguments['--admin-email'] = $email;
        }

        $db = trim((string) $this->option('db'));
        if (in_array('db', $accepted, true)) {
            $choices = $specByName->get('db')?->choices ?? [];
            $db = $db === '' ? (string) ($specByName->get('db')?->default ?? array_key_first($choices)) : $db;
            if (! array_key_exists($db, $choices)) {
                throw new InvalidArgumentException("{$app} does not offer the {$db} storage choice.");
            }
            $arguments['--db'] = $db;
        } elseif ($db !== '') {
            throw new InvalidArgumentException("{$app} does not accept --db.");
        }

        foreach (['no-plex', 'vpn-only', 'no-realtime', 'no-functions', 'no-imgproxy', 'no-pooler', 'no-logs', 'no-traces', 'with-exporter', 'allow-registration'] as $flag) {
            if ((bool) $this->option($flag)) {
                if (! in_array($flag, $accepted, true)) {
                    throw new InvalidArgumentException("{$app} does not accept --{$flag}.");
                }
                $arguments["--{$flag}"] = true;
            }
        }

        $proxiedRaw = $this->option('proxied');
        if ($proxiedRaw !== null && $proxiedRaw !== '') {
            if (! in_array('proxied', $accepted, true)) {
                throw new InvalidArgumentException("{$app} does not accept --proxied.");
            }
            $proxiedSpec = $specByName->get('proxied');
            if ($proxiedSpec?->kind === InitOption::VALUE) {
                $arguments['--proxied'] = in_array((string) $proxiedRaw, ['1', 'true'], true) ? '1' : '0';
            } elseif (in_array((string) $proxiedRaw, ['1', 'true'], true)) {
                $arguments['--proxied'] = true;
            }
        }

        $appName = trim((string) $this->option('app-name'));
        if ($appName !== '') {
            if (! in_array('app-name', $accepted, true)) {
                throw new InvalidArgumentException("{$app} does not accept --app-name.");
            }
            if (mb_strlen($appName) > 80 || preg_match('/[\x00-\x1F\x7F]/', $appName) === 1) {
                throw new InvalidArgumentException('The app name is not valid.');
            }
            $arguments['--app-name'] = $appName;
        }

        $logoUrl = trim((string) $this->option('logo-url'));
        if ($logoUrl !== '') {
            if (! in_array('logo-url', $accepted, true)) {
                throw new InvalidArgumentException("{$app} does not accept --logo-url.");
            }
            if (filter_var($logoUrl, FILTER_VALIDATE_URL) === false || ! preg_match('#^https?://#i', $logoUrl)) {
                throw new InvalidArgumentException('The logo URL must start with http:// or https://.');
            }
            $arguments['--logo-url'] = $logoUrl;
        }

        return $arguments;
    }

    /**
     * Read newly provisioned bootstrap credentials via `{tool}:show --json` into an isolated
     * buffer so plaintext secrets never stream to operation logs or stdout directly. Targets the
     * exact installed host so multi-instance tools (e.g. multiple PocketBase apps) never cross.
     *
     * @return array<string, string>|null
     */
    private function captureCredentials(ClusterTool $tool, string $context, ?string $host): ?array
    {
        $commandName = "{$tool->value}:show";
        $application = $this->getApplication();

        if ($application === null || ! $application->has($commandName)) {
            return null;
        }

        $arguments = [
            'environment' => 'production',
            '--context' => $context,
            '--json' => true,
            '--no-interaction' => true,
        ];

        if ($host !== null && $host !== '') {
            $arguments['--domain'] = $host;
        }

        try {
            $buffer = new BufferedOutput;
            $exit = $application->find($commandName)->run(new ArrayInput($arguments), $buffer);
            if ($exit !== 0) {
                return null;
            }

            $decoded = json_decode(trim($buffer->fetch()), true);
            if (! is_array($decoded) || array_is_list($decoded)) {
                return null;
            }

            if (($decoded['installed'] ?? false) !== true) {
                return null;
            }

            if ($host !== null && $host !== '' && ($decoded['host'] ?? null) !== $host) {
                return null;
            }

            $raw = $decoded['credentials'] ?? null;
            if (! is_array($raw) || $raw === [] || array_is_list($raw)) {
                return null;
            }

            $credentials = [];
            foreach ($raw as $key => $value) {
                if (is_string($key) && $key !== '' && is_scalar($value)) {
                    $stringValue = (string) $value;
                    if ($stringValue !== '') {
                        $credentials[$key] = $stringValue;
                    }
                }
            }

            return $credentials !== [] ? $credentials : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Whether to install from a data release (app:install) rather than the built-in tool:init.
     * A slug that is not a built-in tool always takes the data path. A release, path or inputs
     * file also asks for it for a built-in tool; without them, a built-in tool keeps the
     * tool:init path.
     */
    private function isDataAppRequest(string $app): bool
    {
        if (in_array($app, ['plex', 'openbao', 'external-dns'], true)) {
            return false;
        }

        $explicit = trim((string) ($this->option('release') ?? '')) !== ''
            || trim((string) ($this->option('path') ?? '')) !== ''
            || trim((string) ($this->option('inputs-file') ?? '')) !== '';

        // A slug that is not a built-in tool only ever installs from a data release.
        return ClusterTool::tryFrom($app) === null || $explicit;
    }

    /** Whether the request names a release, a path or an inputs file, or the app is already cached locally. */
    private function hasDataAppSource(string $app): bool
    {
        return trim((string) ($this->option('release') ?? '')) !== ''
            || trim((string) ($this->option('path') ?? '')) !== ''
            || trim((string) ($this->option('inputs-file') ?? '')) !== ''
            || is_dir(home_path(".larakube/apps/{$app}"));
    }

    /** @return array<string, mixed> */
    private function dataInstallArguments(string $app, string $context, ?string $guestToken): array
    {
        $arguments = [
            'environment' => 'production',
            '--app' => $app,
            '--context' => $context,
            '--no-interaction' => true,
        ];

        foreach (['release', 'path', 'inputs-file'] as $option) {
            $value = trim((string) ($this->option($option) ?? ''));
            if ($value !== '') {
                $arguments["--{$option}"] = $value;
            }
        }

        $domain = strtolower(trim((string) $this->option('domain')));
        if ($domain !== '') {
            if (preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain) !== 1) {
                throw new InvalidArgumentException("{$domain} is not a valid host.");
            }
            $arguments['--domain'] = $domain;
        }

        if ($guestToken !== null) {
            $arguments['--guest'] = $guestToken;
        }
        if ((bool) $this->option('vpn-only')) {
            $arguments['--vpn-only'] = true;
        }
        $proxiedRaw = $this->option('proxied');
        if ($proxiedRaw !== null && $proxiedRaw !== '' && in_array((string) $proxiedRaw, ['1', 'true'], true)) {
            $arguments['--proxied'] = true;
        }

        return $arguments;
    }

    /**
     * Reads `app.yaml` `access:` credentials from the installed instance's Secrets cleanly
     * without printing sensitive values into operation logs.
     *
     * @return array<string, string>|null
     */
    private function captureDataAppCredentials(string $slug, string $context, ?string $host): ?array
    {
        try {
            $cluster = Kubectl::forContext($context);
            $entries = ToolRegistry::on($cluster->prefix())->entriesBySlug($slug);
            if ($entries === []) {
                return null;
            }

            $row = null;
            foreach ($entries as $candidate) {
                if ($host !== null && $host !== '' && ($candidate['host'] ?? null) === $host) {
                    $row = $candidate;
                    break;
                }
            }
            $row ??= $entries[0];

            $namespace = (string) ($row['namespace'] ?? "larakube-{$slug}");
            $specCm = (string) ($row['spec_configmap'] ?? '');
            $instance = (string) ($row['instance'] ?? '');
            if ($specCm === '' || $instance === '') {
                return null;
            }

            $loaded = app(AppSpecStore::class)->load($cluster, $namespace, $specCm);
            if ($loaded === null) {
                return null;
            }

            $inputs = is_array($loaded['meta']['inputs'] ?? null) ? $loaded['meta']['inputs'] : [];

            return app(AppLifecycleManager::class)->resolveAccessCredentials(
                $cluster,
                $namespace,
                $loaded['spec'],
                $instance,
                $inputs,
            );
        } catch (Throwable) {
            return null;
        }
    }
}
