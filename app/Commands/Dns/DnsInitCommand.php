<?php

namespace App\Commands\Dns;

use App\Apps\AppLifecycleManager;
use App\Apps\InputsParser;
use App\Apps\RenderContext;
use App\Enums\DnsProvider;
use App\Exceptions\MissingFlagException;
use App\Services\Kubectl;
use App\Traits\ConfirmsDestructiveAction;
use App\Traits\DeploysClusterTool;
use App\Traits\InteractsWithCloudflareApi;
use App\Traits\InteractsWithClusterContext;
use App\Traits\InteractsWithClusterIdentity;
use App\Traits\InteractsWithDnsZones;
use App\Traits\InteractsWithGoogleCloudDnsApi;
use App\Traits\InteractsWithRoute53Api;
use App\Traits\LaraKubeOutput;
use App\Traits\ReadsStoredDnsCredentials;
use App\Traits\RequiresFlagsWhenNonInteractive;
use App\Traits\ResolvesToolEnvironment;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

use LaravelZero\Framework\Commands\Command;
use RuntimeException;

/**
 * Deploy one ExternalDNS instance per GROUP — a stable name covering one or more
 * DNS zones that share a single provider credential, backed by the signed
 * `external-dns` Cloud package (platform capability `dns`).
 */
class DnsInitCommand extends Command
{
    use ConfirmsDestructiveAction, DeploysClusterTool, InteractsWithCloudflareApi,
        InteractsWithClusterContext, InteractsWithClusterIdentity, InteractsWithDnsZones,
        InteractsWithGoogleCloudDnsApi, InteractsWithRoute53Api, LaraKubeOutput,
        ReadsStoredDnsCredentials, RequiresFlagsWhenNonInteractive, ResolvesToolEnvironment;

    private const string CLOUDFLARE_TOKEN_ENV = 'LARAKUBE_CLOUDFLARE_TOKEN';

    protected $signature = 'dns:init
        {environment? : Environment this install targets — "local" (refused) or cloud}
        {--provider=cloudflare : Which DNS backend this instance manages records on (cloudflare, route53, google)}
        {--cloudflare-token= : API token — every zone it can see is discovered and managed, unless --zone= narrows that. Or set LARAKUBE_CLOUDFLARE_TOKEN}
        {--aws-access-key-id= : IAM access key ID with Route53 permissions. Or set AWS_ACCESS_KEY_ID}
        {--aws-secret-access-key= : IAM secret access key. Or set AWS_SECRET_ACCESS_KEY}
        {--aws-region= : AWS region. Default us-east-1, or set AWS_DEFAULT_REGION}
        {--gcp-project= : Google Cloud project ID with Cloud DNS permissions. Or set GCP_PROJECT_ID}
        {--gcp-credentials= : Path to Google Cloud Service Account JSON key file. Or set GOOGLE_APPLICATION_CREDENTIALS}
        {--zone=* : Optional — restrict to a subset of what the credential can see. Omit to manage every zone it has access to}
        {--group= : Stable name for this instance. Default: the sole zone\'s own slug — required when 2+ zones are in scope}
        {--context= : Target a specific kube-context}
        {--force : Skip the confirmation prompt}
        {--package=external-dns : Signed DNS package slug from LaraKube Cloud}
        {--path= : Local DNS package directory (for authoring/testing)}
        {--release= : Pin a specific package release version}
        {--allow-undigested : Allow image tags without @sha256 digests when installing from --path=}';

    protected $description = 'Deploy an ExternalDNS instance for one or more DNS zones sharing a provider credential';

    public function handle(): int
    {
        $this->renderHeader();

        return $this->deployDns();
    }

    /**
     * Build the RE2 regex passed to ExternalDNS `--regex-domain-filter`.
     * Matches every subdomain or apex of the given zone list without relying on newlines
     * (which YAML scalar escaping flattens).
     *
     * @param  list<string>  $zones
     */
    public static function domainFilterRegex(array $zones): string
    {
        $escaped = array_map(
            static fn (string $zone): string => preg_quote(strtolower(rtrim(trim($zone), '.')), '/'),
            $zones,
        );

        return '^(?:.*\.)?(?:'.implode('|', $escaped).')$';
    }

    protected function deployDns(): int
    {
        $env = $this->resolveToolEnvironment('ExternalDNS');

        if ($env === 'local') {
            $this->laraKubeError('ExternalDNS is only supported on cloud environments.');

            return 1;
        }

        $context = $this->resolveToolContext($env, (string) $this->option('context') ?: null);
        $cluster = Kubectl::forContext($context);
        $kubectl = $cluster->prefix();
        $ns = 'larakube-shared';

        $provider = DnsProvider::from((string) ($this->option('provider') ?: DnsProvider::CLOUDFLARE->value));

        if ($provider === DnsProvider::ROUTE53 && ! $this->route53Available()) {
            $this->laraKubeError('The AWS CLI is required to manage Route53 zones. Run `larakube setup --tools=aws` first.');

            return 1;
        }

        if ($provider === DnsProvider::GOOGLE && ! $this->googleCloudDnsAvailable()) {
            $this->laraKubeError('The Google Cloud SDK (gcloud) is required to manage Google Cloud DNS zones. Run `larakube setup --tools=gcloud` first.');

            return 1;
        }

        $credential = $this->resolveCredential($provider, $kubectl, $ns);
        if ($credential === null) {
            return 1;
        }

        $zones = $this->resolveZones($provider, $credential);
        if ($zones === []) {
            return 1;
        }

        $group = $this->resolveGroup($zones, $env);
        if ($group === false) {
            return 1;
        }

        $groupSlug = $this->groupSlug($zones, $group);

        if (! $this->checkForConflicts($kubectl, $zones, $groupSlug)) {
            return 1;
        }

        $nsResult = null;
        $this->withSpin("Ensuring namespace {$ns}...", function () use ($kubectl, $ns, &$nsResult): void {
            $nsResult = Process::run("{$kubectl} create namespace {$ns} --dry-run=client -o yaml | {$kubectl} apply -f -");
        });

        if ($nsResult !== null && ! $nsResult->successful()) {
            if ($err = trim($nsResult->errorOutput() ?: $nsResult->output())) {
                $this->line("  <fg=red>{$err}</>");
            }
            $this->laraKubeError("Could not create/apply the '{$ns}' namespace.");

            return 1;
        }

        // Must come after the namespace exists — the ID lives in a ConfigMap there.
        $clusterId = $this->clusterIdentity($kubectl);
        if ($clusterId === null) {
            $this->laraKubeError('Could not read or create this cluster\'s identity.');
            $this->line('  <fg=gray>Without it, two clusters would share an ExternalDNS owner ID and delete');
            $this->line('  each other\'s DNS records. Refusing to deploy.</>');

            return 1;
        }

        $ownerId = $this->dnsOwnerId($clusterId, $groupSlug);
        $zoneList = implode(', ', $zones);

        if (! $this->confirmDestructive([
            "ExternalDNS will manage {$zoneList} from '{$env}' via {$provider->label()}:",
            "Records are created and DELETED to match this cluster's ingresses.",
            "Only records owned by {$ownerId} are touched.",
        ])) {
            return 0;
        }

        try {
            $spec = InputsParser::resolveSpec(
                path: (string) ($this->option('path') ?? ''),
                slug: (string) ($this->option('package') ?: 'external-dns'),
                release: ((string) ($this->option('release') ?? '')) ?: null,
            );
        } catch (InvalidArgumentException $e) {
            $this->laraKubeError($e->getMessage());

            return 1;
        }

        $secretSynced = $this->withSpin(
            "Syncing the {$provider->label()} credential for {$groupSlug}...",
            fn (): bool => $cluster->putSecret($ns, $provider->credentialSecretName($groupSlug), $credential)->ok,
        );
        if (! $secretSynced) {
            $this->laraKubeError("Could not store the {$provider->label()} credential Secret.");

            return 1;
        }

        $this->line("  Applying ExternalDNS for {$zoneList}...");
        $this->newLine();

        $allowUndigested = (bool) $this->option('allow-undigested');

        try {
            app(AppLifecycleManager::class)->install(
                kubectl: $cluster,
                spec: $spec,
                context: new RenderContext(
                    host: '',
                    instance: $groupSlug,
                    environment: $env,
                    inputs: [
                        'provider' => $provider->externalDnsProviderFlag(),
                        'provider_label' => $provider->value,
                        'zones' => implode(',', $zones),
                        'domain_filter_regex' => self::domainFilterRegex($zones),
                        'owner_id' => $ownerId,
                        'credential_secret' => $provider->credentialSecretName($groupSlug),
                        'google_project' => (string) ($credential['project_id'] ?? ''),
                    ],
                    includeDigests: ! $allowUndigested,
                ),
                requireDigests: ! $allowUndigested,
                progress: fn (string $step) => $this->line("  <fg=gray>{$step}</>"),
            );
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->laraKubeError($e->getMessage());

            return 1;
        }

        $this->newLine();
        $this->laraKubeInfo("✅ ExternalDNS is managing {$zoneList}.");
        $this->newLine();
        $this->line("  <fg=gray>Zones:</>      <fg=blue>{$zoneList}</>");
        $this->line("  <fg=gray>Owner ID:</>   <fg=blue>{$ownerId}</> <fg=gray>(this cluster only)</>");
        $this->line("  <fg=gray>Instance:</>   <fg=blue>external-dns-{$groupSlug}</>");
        $this->newLine();
        $this->line('  <fg=gray>A zone with a different account or provider needs its own group:</>');
        $this->line("  <fg=blue>larakube dns:init {$env} --provider=… --cloudflare-token=…</>");
        $this->line('  <fg=gray>See everything this cluster manages:</> <fg=blue>larakube dns:list '.$env.'</>');
        $this->newLine();

        return 0;
    }

    /**
     * @return array<string, string>|null
     */
    protected function resolveCredential(DnsProvider $provider, string $kubectl, string $ns): ?array
    {
        return match ($provider) {
            DnsProvider::CLOUDFLARE => $this->resolveCloudflareCredential($kubectl, $ns),
            DnsProvider::ROUTE53 => $this->resolveRoute53Credential($kubectl, $ns),
            DnsProvider::GOOGLE => $this->resolveGoogleCredential($kubectl, $ns),
        };
    }

    /**
     * @return array<string, string>|null
     */
    protected function resolveCloudflareCredential(string $kubectl, string $ns): ?array
    {
        $token = (string) ($this->option('cloudflare-token') ?? '');
        if ($token !== '') {
            return ['token' => $token];
        }

        // The same variable tls:init reads, so a caller can hand the token over
        // without it ever appearing in the process list.
        $fromEnv = trim((string) getenv(self::CLOUDFLARE_TOKEN_ENV));
        if ($fromEnv !== '') {
            return ['token' => $fromEnv];
        }

        $stored = array_filter(
            $this->storedDnsCredentials($kubectl, $ns),
            fn (array $entry): bool => $entry['provider'] === DnsProvider::CLOUDFLARE,
        );

        if (count($stored) === 1) {
            $slug = array_key_first($stored);
            $this->laraKubeInfo("Reusing the stored Cloudflare token for '{$slug}'.");
            $this->line('  <fg=gray>Pass</> <fg=blue>--cloudflare-token=</> <fg=gray>to replace it.</>');

            return $stored[$slug]['data'];
        }

        if ($this->cannotPrompt()) {
            throw new MissingFlagException(
                'cloudflare-token',
                'the Cloudflare API token for the zone(s) to manage',
                'larakube dns:init production --cloudflare-token=…',
            );
        }

        $this->newLine();
        $this->info('Create a Cloudflare API token scoped to the zone(s) you want this instance to manage:');
        $this->line('  1. <fg=blue>https://dash.cloudflare.com/profile/api-tokens</>');
        $this->line('  2. Create Token → Create Custom Token');
        $this->line('  3. Permissions: <fg=yellow>Zone</> · <fg=yellow>DNS</> · <fg=yellow>Edit</>');
        $this->line('  4. Zone Resources: <fg=yellow>Include</> · one row per zone this instance should manage');
        $this->line('     <fg=gray>Every zone this token can see is what gets discovered and managed below —</>');
        $this->line('     <fg=gray>scope it deliberately, the same second line of defence --regex-domain-filter always adds.</>');
        $this->newLine();

        return ['token' => (string) text(label: 'Cloudflare API token', required: true)];
    }

    /**
     * @return array<string, string>|null
     */
    protected function resolveRoute53Credential(string $kubectl, string $ns): ?array
    {
        $accessKeyId = (string) ($this->option('aws-access-key-id') ?: getenv('AWS_ACCESS_KEY_ID') ?: '');
        $secretAccessKey = (string) ($this->option('aws-secret-access-key') ?: getenv('AWS_SECRET_ACCESS_KEY') ?: '');

        if ($accessKeyId !== '' && $secretAccessKey !== '') {
            $region = (string) ($this->option('aws-region') ?: getenv('AWS_DEFAULT_REGION') ?: 'us-east-1');

            return ['access_key_id' => $accessKeyId, 'secret_access_key' => $secretAccessKey, 'region' => $region];
        }

        $stored = array_filter(
            $this->storedDnsCredentials($kubectl, $ns),
            fn (array $entry): bool => $entry['provider'] === DnsProvider::ROUTE53,
        );

        if (count($stored) === 1) {
            $slug = array_key_first($stored);
            $this->laraKubeInfo("Reusing the stored Route53 credential for '{$slug}'.");
            $this->line('  <fg=gray>Pass</> <fg=blue>--aws-access-key-id=</> <fg=gray>/</> <fg=blue>--aws-secret-access-key=</> <fg=gray>to replace it.</>');

            return $stored[$slug]['data'];
        }

        if ($this->cannotPrompt()) {
            throw new MissingFlagException(
                'aws-access-key-id',
                'the AWS access key ID and secret access key for Route53 (--aws-access-key-id= and --aws-secret-access-key=)',
                'larakube dns:init production --provider=route53 --aws-access-key-id=… --aws-secret-access-key=…',
            );
        }

        $this->newLine();
        foreach (DnsProvider::ROUTE53->onboardingSteps() as $step) {
            $this->line("  <fg=gray>{$step}</>");
        }
        $this->newLine();

        $keyId = (string) text(label: 'AWS Access Key ID', placeholder: 'AKIA...', required: true);
        $secret = (string) password(label: 'AWS Secret Access Key', required: true);
        $region = (string) text(label: 'AWS Region', default: 'us-east-1', required: true);

        $this->registerSecret($secret);

        return ['access_key_id' => $keyId, 'secret_access_key' => $secret, 'region' => $region];
    }

    /**
     * @return array<string, string>|null
     */
    protected function resolveGoogleCredential(string $kubectl, string $ns): ?array
    {
        $project = (string) ($this->option('gcp-project') ?: getenv('GCP_PROJECT_ID') ?: getenv('GCLOUD_PROJECT') ?: '');
        $credentialsPath = (string) ($this->option('gcp-credentials') ?: getenv('GOOGLE_APPLICATION_CREDENTIALS') ?: '');
        $json = '';
        if ($credentialsPath !== '' && file_exists($credentialsPath)) {
            $json = (string) file_get_contents($credentialsPath);
        } elseif (($envJson = getenv('GCP_SERVICE_ACCOUNT_JSON')) && trim((string) $envJson) !== '') {
            $json = trim((string) $envJson);
        }

        if ($json !== '') {
            if ($project === '') {
                $decoded = json_decode($json, true);
                if (is_array($decoded) && ! empty($decoded['project_id'])) {
                    $project = (string) $decoded['project_id'];
                }
            }
            if ($project !== '') {
                return ['credentials.json' => $json, 'project_id' => $project];
            }
        }

        $stored = array_filter(
            $this->storedDnsCredentials($kubectl, $ns),
            fn (array $entry): bool => $entry['provider'] === DnsProvider::GOOGLE,
        );

        if (count($stored) === 1) {
            $slug = array_key_first($stored);
            $this->laraKubeInfo("Reusing the stored Google Cloud DNS credential for '{$slug}'.");
            $this->line('  <fg=gray>Pass</> <fg=blue>--gcp-credentials=</> <fg=gray>/</> <fg=blue>--gcp-project=</> <fg=gray>to replace it.</>');

            return $stored[$slug]['data'];
        }

        if ($this->cannotPrompt()) {
            throw new MissingFlagException(
                'gcp-credentials',
                'the Google Cloud Service Account JSON credentials file path (--gcp-credentials=)',
                'larakube dns:init production --provider=google --gcp-credentials=… --gcp-project=…',
            );
        }

        $this->newLine();
        foreach (DnsProvider::GOOGLE->onboardingSteps() as $step) {
            $this->line("  <fg=gray>{$step}</>");
        }
        $this->newLine();

        $path = (string) text(label: 'Path to Service Account JSON key file', required: true);
        if (! file_exists($path)) {
            $this->laraKubeError("File not found: {$path}");

            return null;
        }
        $content = (string) file_get_contents($path);
        $decoded = json_decode($content, true);
        $defaultProject = is_array($decoded) && ! empty($decoded['project_id']) ? (string) $decoded['project_id'] : '';
        $chosenProject = (string) text(label: 'GCP Project ID', default: $defaultProject, required: true);

        return ['credentials.json' => $content, 'project_id' => $chosenProject];
    }

    /**
     * @param  array<string, string>  $credential
     * @return list<string>
     */
    protected function resolveZones(DnsProvider $provider, array $credential): array
    {
        $discovered = array_values(match ($provider) {
            DnsProvider::CLOUDFLARE => $this->cloudflareListZones($credential['token']),
            DnsProvider::ROUTE53 => $this->route53ListZones($this->route53Env($credential)),
            DnsProvider::GOOGLE => $this->googleCloudDnsListZones($credential),
        });

        if ($discovered === []) {
            $this->laraKubeError("This credential has no zone access — check it's valid and scoped correctly for {$provider->label()}.");

            return [];
        }

        $requested = array_values(array_filter((array) ($this->option('zone') ?: [])));

        if ($requested === []) {
            return $discovered;
        }

        $missing = array_diff($requested, $discovered);
        if ($missing !== []) {
            $this->laraKubeError("This credential can't see: ".implode(', ', $missing));
            $this->line('  <fg=gray>Zones it can see: </>'.implode(', ', $discovered));

            return [];
        }

        return $requested;
    }

    /**
     * @param  list<string>  $zones
     */
    protected function resolveGroup(array $zones, string $env): string|false|null
    {
        $group = (string) ($this->option('group') ?: '');
        if ($group !== '') {
            return $group;
        }

        if (count($zones) === 1) {
            return null;
        }

        if ($this->cannotPrompt()) {
            $auto = $this->zoneSlug($env);
            $this->laraKubeInfo(
                'This credential manages '.count($zones).' zones ('.implode(', ', $zones).') — no --group given, '
                ."using '{$auto}' (this cluster's own name) so it can't collide with another cluster sharing this credential.",
            );

            return $auto;
        }

        return (string) text(
            label: 'This credential manages '.count($zones).' zones ('.implode(', ', $zones).') — name this instance',
            placeholder: 'shared',
            required: true,
        );
    }

    /**
     * @param  list<string>  $zones
     */
    protected function checkForConflicts(string $kubectl, array $zones, string $groupSlug): bool
    {
        $installed = $this->installedDnsZones($kubectl);

        foreach ($zones as $zone) {
            foreach ($installed as $entry) {
                if ($entry['zone'] === $zone && $entry['slug'] !== $groupSlug) {
                    $this->laraKubeError(
                        "'{$zone}' is already managed by 'external-dns-{$entry['slug']}' — remove it there first "
                        ."(dns:remove --zone={$zone}), or pass --group={$entry['slug']} here to fold it into that instance.",
                    );

                    return false;
                }
            }
        }

        return true;
    }
}
