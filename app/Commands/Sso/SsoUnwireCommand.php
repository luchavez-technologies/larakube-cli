<?php

namespace App\Commands\Sso;

use App\Apps\AppLifecycleManager;
use App\Apps\InstalledDataApps;
use App\Data\ConfigData;
use App\Data\GlobalConfigData;
use App\Data\ResourceRef;
use App\Enums\ClusterTool;
use App\Enums\SecretKind;
use App\Services\Kubectl;
use App\Traits\DeploysClusterTool;
use App\Traits\InteractsWithChat;
use App\Traits\InteractsWithClusterContext;
use App\Traits\InteractsWithSso;
use App\Traits\InteractsWithVpn;
use App\Traits\InteractsWithZitadelApi;
use App\Traits\LaraKubeOutput;
use App\Traits\PicksRegisteredTool;
use App\Traits\ResolvesToolEngine;
use App\Traits\ResolvesToolHost;
use App\Traits\SyncsClusterSecrets;
use Illuminate\Support\Facades\Process;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Spatie\TemporaryDirectory\TemporaryDirectory;

class SsoUnwireCommand extends Command
{
    use DeploysClusterTool, InteractsWithChat, InteractsWithClusterContext, InteractsWithSso, InteractsWithVpn, InteractsWithZitadelApi, LaraKubeOutput, PicksRegisteredTool, ResolvesToolEngine, ResolvesToolHost, SyncsClusterSecrets;

    protected $signature = 'sso:unwire
        {environment=local : Environment whose tool SSO to unwire}
        {--tool= : The tool to unwire from Zitadel SSO}
        {--engine= : Specific engine to target explicitly, skipping auto-detection (e.g. --engine=pocketbase)}
        {--domain= : The instance to target (e.g. --domain=blog.example.com). Omit for the default instance}
        {--context= : Target a specific kube-context}
        {--project= : Zitadel project name (default: LaraKube Shared Tools)}
        {--force : Skip confirmation prompt}';

    protected $description = 'Unwire a tool from Zitadel SSO and deregister its OIDC application';

    public function handle(): int
    {
        $this->renderHeader();

        $env = (string) $this->argument('environment');
        $context = $this->resolveToolContext($env, $this->option('context'));
        $kubectl = Kubectl::forContext($context)->prefix();
        $ssoNs = $this->ssoNamespace();

        $slug = (string) ($this->option('tool') ?: '');
        if ($slug !== '' && ClusterTool::tryFrom($slug) === null) {
            return $this->unwireDataApp($env, $kubectl, $ssoNs, $slug);
        }

        $selection = $this->resolveTool($kubectl);
        if ($selection === null) {
            return 1;
        }
        [$tool, $pickedHost] = $selection;

        if (! $tool->hasSsoWire()) {
            $this->laraKubeError("'{$tool->value}' can't be unwired from SSO.");

            return 1;
        }

        $projectPath = getcwd();
        $config = file_exists($projectPath.'/'.ConfigData::CONFIG_FILE)
            ? ConfigData::loadFromFile($projectPath)
            : null;

        // Same --domain= = target instance's host resolution as sso:wire —
        // omitting it unwires the tool's default instance, same as before
        // --domain= existed.
        $domainOption = (string) ($this->option('domain') ?: '');
        // The picker resolved a concrete instance, so its host wins — same as
        // sso:wire, so the two sides target the same thing.
        $toolHost = match (true) {
            $domainOption !== '' => $this->sanitizeDomainInput($domainOption),
            $pickedHost !== null => $pickedHost,
            default => $this->targetHost($tool, $env, $config, $kubectl),
        };
        if ($toolHost === null) {
            $this->laraKubeError("No host is configured for {$tool->getLabel()} in '{$env}' — there is nothing to unwire.");

            return 1;
        }

        $instance = $this->resolveInstanceForDomain($kubectl, $tool, $toolHost);

        $engine = $this->resolveInstanceEngine($kubectl, $tool, $instance, $this->option('engine'));
        $schema = $tool->oidcEnv($engine, $instance);
        if ($schema === null) {
            return 1;
        }

        if (! $this->isSsoInstalled($kubectl, $ssoNs)) {
            $this->laraKubeError('Zitadel is not installed.');

            return 1;
        }

        $ssoHost = $this->resolveSsoHostReadOnly($env, $config, $kubectl);
        $pat = $this->readSsoSecret($kubectl, $ssoNs, 'machine-pat');

        if ($ssoHost === null || $pat === null) {
            $this->laraKubeError("Could not reach Zitadel's automation credentials or host for '{$env}'.");

            return 1;
        }

        // The same slug sso:wire used, so unwire targets the Secret it wrote.
        return $this->unwire($tool, $schema, $kubectl, $ssoNs, $ssoHost, $pat, $toolHost, $instance);
    }

    /** A data app: delete its Zitadel client and the OIDC Secret sso:wire wrote, then restart it. */
    protected function unwireDataApp(string $env, string $kubectl, string $ssoNs, string $slug): int
    {
        try {
            $app = app(InstalledDataApps::class)->find($kubectl, $slug, (string) ($this->option('domain') ?: ''));
        } catch (RuntimeException $e) {
            $this->laraKubeError($e->getMessage());

            return 1;
        }
        $spec = $app?->appSpec();
        if ($app === null || $spec === null) {
            $this->laraKubeError("Unknown tool '{$slug}': no built-in tool or installed app has that name.");

            return 1;
        }

        $appSecret = $spec->tokenName('sso', $app->instance());
        $projectId = $this->readClusterSecretKey($kubectl, $ssoNs, $appSecret, 'project-id');
        $appId = $this->readClusterSecretKey($kubectl, $ssoNs, $appSecret, 'app-id');
        $ssoHost = $this->resolveSsoHostReadOnly($env, null, $kubectl);
        $pat = $this->readSsoSecret($kubectl, $ssoNs, 'machine-pat');
        if ($projectId !== null && $appId !== null && $ssoHost !== null && $pat !== null
            && ! $this->zitadelDeleteOidcApp($ssoHost, $pat, $projectId, $appId)) {
            $this->laraKubeError("Could not delete {$app->label()}'s client in Zitadel; nothing else was changed.");

            return 1;
        }

        $cluster = Kubectl::fromPrefix($kubectl);
        $cluster->delete(new ResourceRef('Secret', $appSecret, $ssoNs));
        app(AppLifecycleManager::class)->unwire($cluster, $spec, $app->instance(), $app->namespace(), 'oidc');
        $this->laraKubeInfo("✅ {$app->label()} no longer signs in through Zitadel.");

        return 0;
    }

    /** @return array{0: ClusterTool, 1: ?string}|null tool + the chosen instance's host */
    protected function resolveTool(string $kubectl): ?array
    {
        $only = $this->namedTool();

        if ($only === false) {
            return null;
        }

        return $this->pickRegisteredTool(
            $kubectl,
            'Which tool do you want to unwire from Zitadel SSO?',
            fn (ClusterTool $candidate): bool => $candidate->hasSsoWire(),
            // The marker Secret sso:wire writes is what "wired" means.
            function (ClusterTool $candidate, string $host) use ($kubectl): bool {
                $schema = $candidate->oidcEnv(instance: $host !== '' ? $candidate->instanceSlugFromHost($host) : null);

                return $schema !== null && $this->secretExists($kubectl, $schema['namespace'], $schema['secret']);
            },
            emptyMessage: 'No tools are currently wired to Zitadel SSO.',
            only: $only,
            domain: (string) ($this->option('domain') ?: '') ?: null,
        );
    }

    protected function secretExists(string $kubectl, string $ns, string $secret): bool
    {
        return trim(Process::run(
            "{$kubectl} get secret {$secret} -n {$ns} --no-headers --ignore-not-found",
        )->output()) !== '';
    }

    protected function unwire(ClusterTool $tool, array $schema, string $kubectl, string $ssoNs, string $ssoHost, string $pat, ?string $toolHost, string $instance): int
    {
        if ($tool->usesForwardAuth()) {
            return $this->unwireForwardAuth($tool, $schema, $kubectl, $ssoNs, $ssoHost, $pat);
        }

        $appSecret = $this->ssoAppSecretName($tool, $instance);
        $projectId = $this->readClusterSecretKey($kubectl, $ssoNs, $appSecret, 'project-id');
        $appId = $this->readClusterSecretKey($kubectl, $ssoNs, $appSecret, 'app-id');

        if ($projectId !== null && $appId !== null) {
            $this->withSpin("Deregistering {$tool->getLabel()} from Zitadel...", fn () => $this->zitadelDeleteOidcApp($ssoHost, $pat, $projectId, $appId));
        }

        Process::run("{$kubectl} delete secret {$appSecret} -n {$ssoNs} --ignore-not-found");
        Process::run("{$kubectl} delete secret {$schema['secret']} -n {$schema['namespace']} --ignore-not-found");

        if ($tool === ClusterTool::MATRIX) {
            $this->unwireSynapseOidc($kubectl, $schema['namespace']);
            Process::run("{$kubectl} rollout restart deployment/{$schema['deployment']} -n {$schema['namespace']}");
            $this->laraKubeInfo("✅ {$tool->getLabel()} no longer uses Zitadel SSO.");

            return 0;
        }

        if ($tool === ClusterTool::OPENBAO) {
            $this->unwireOpenBaoOidc($kubectl, $schema['namespace']);
            $this->laraKubeInfo("✅ {$tool->getLabel()} no longer uses Zitadel SSO.");

            return 0;
        }

        if ($tool === ClusterTool::NETBIRD) {
            if ($toolHost !== null) {
                $this->unwireNetbirdOidc($kubectl, $schema['namespace'], $toolHost);
            }
            $this->laraKubeInfo("✅ {$tool->getLabel()} no longer uses Zitadel SSO.");

            return 0;
        }

        $unset = array_values($schema['vars']);
        if (! empty($schema['static'])) {
            $unset = array_merge($unset, array_keys($schema['static']));
        }
        if (! empty($schema['sso_only_vars'])) {
            $unset = array_merge($unset, array_keys($schema['sso_only_vars']));
        }

        if ($tool->usesCliOidc()) {
            $exec = "{$kubectl} exec deploy/{$schema['deployment']} -n {$schema['namespace']} -- su-exec git forgejo --config /data/gitea/conf/app.ini admin auth";
            $sourceId = $this->findForgejoOidcSourceId($exec);
            if ($sourceId !== null) {
                $this->withSpin("Removing the Zitadel login source from {$tool->getLabel()}...", fn () => Process::run("{$exec} delete --id {$sourceId}")->successful());
            }

            $this->laraKubeInfo("✅ {$tool->getLabel()} no longer uses Zitadel SSO.");

            return 0;
        }

        $pairs = implode(' ', array_map(fn (string $key) => $key.'-', $unset));

        $ok = true;
        $this->withSpin("Unwiring {$tool->getLabel()} from Zitadel...", function () use ($kubectl, $schema, $pairs, &$ok): void {
            $ok = Process::run("{$kubectl} set env deployment/{$schema['deployment']} -n {$schema['namespace']} {$pairs}")->successful();
            if ($ok) {
                Process::run("{$kubectl} rollout restart deployment/{$schema['deployment']} -n {$schema['namespace']}");
            }
        });

        if (! $ok) {
            $this->laraKubeError("Failed to unwire {$tool->getLabel()} from Zitadel.");

            return 1;
        }

        $this->laraKubeInfo("✅ {$tool->getLabel()} no longer uses Zitadel SSO.");

        return 0;
    }

    protected function unwireForwardAuth(ClusterTool $tool, array $schema, string $kubectl, string $ssoNs, string $ssoHost, string $pat): int
    {
        $env = (string) $this->argument('environment');
        $projectPath = getcwd();
        $config = file_exists($projectPath.'/'.ConfigData::CONFIG_FILE)
            ? ConfigData::loadFromFile($projectPath)
            : null;
        $toolHost = $this->targetHost($tool, $env, $config, $kubectl);

        $ok = true;
        if ($toolHost !== null) {
            $ok = $this->applyToolIngress($kubectl, $tool, $toolHost, false, $env === 'local');
        }

        Process::run("{$kubectl} delete middleware sso-forwardauth -n {$schema['namespace']} --ignore-not-found");

        $sso = $this->ssoNames($kubectl);
        if ($sso !== null && $this->gatedForwardAuthTools($kubectl, $tool) === []) {
            $this->withSpin('No gated tools left — removing the shared SSO proxy...', function () use ($kubectl, $sso, $ssoNs, $ssoHost, $pat): void {
                $appSecret = $this->ssoAppSecretName(ClusterTool::ZITADEL, $sso->instance, 'proxy');
                $projectId = $this->readClusterSecretKey($kubectl, $ssoNs, $appSecret, 'project-id');
                $appId = $this->readClusterSecretKey($kubectl, $ssoNs, $appSecret, 'app-id');
                if ($projectId !== null && $appId !== null) {
                    $this->zitadelDeleteOidcApp($ssoHost, $pat, $projectId, $appId);
                }

                $ns = 'larakube-shared';
                $proxy = $sso->deployment('proxy');
                Process::run("{$kubectl} delete ingress {$proxy} -n {$ns} --ignore-not-found");
                Process::run("{$kubectl} delete service {$proxy} -n {$ns} --ignore-not-found");
                Process::run("{$kubectl} delete deployment {$proxy} -n {$ns} --ignore-not-found");
                Process::run("{$kubectl} delete secret {$sso->secret(SecretKind::CREDENTIALS, 'proxy')} -n {$ns} --ignore-not-found");
                Process::run("{$kubectl} delete secret {$appSecret} -n {$ssoNs} --ignore-not-found");
            });
        }

        if (! $ok) {
            $this->laraKubeError("Failed to unwire {$tool->getLabel()} from Zitadel.");

            return 1;
        }

        $this->laraKubeInfo("✅ {$tool->getLabel()} is no longer gated behind SSO.");

        return 0;
    }

    protected function targetHost(ClusterTool $tool, string $env, ?ConfigData $config, ?string $kubectl = null): ?string
    {
        $service = $tool->service();
        if ($service === null) {
            return null;
        }

        if ($env === 'local') {
            return $service->hostFor(GlobalConfigData::load()->getLocalTld());
        }

        // Same fallback as SsoWireCommand::targetHost() — newer :init commands
        // record cloud hosts in the cluster registry, not .larakube.json.
        if ($kubectl !== null) {
            $registered = $this->resolveLiveToolHost($kubectl, $tool);
            if ($registered !== null && $registered !== '') {
                return $registered;
            }
        }

        return $config?->getEnvironment($env)?->hosts[$service->value] ?? null;
    }

    protected function gatedForwardAuthTools(string $kubectl, ?ClusterTool $exclude = null): array
    {
        $gated = [];
        foreach (ClusterTool::cases() as $candidate) {
            if ($exclude !== null && $candidate === $exclude) {
                continue;
            }
            if (! $candidate->usesForwardAuth()) {
                continue;
            }

            $annotations = Process::run(
                "{$kubectl} get ingress {$candidate->value} -n {$candidate->namespace()} "
                .'-o jsonpath='.escapeshellarg('{.metadata.annotations}').' --ignore-not-found',
            )->output();

            if (str_contains($annotations, 'sso-forwardauth')) {
                $gated[] = $candidate->value;
            }
        }

        return $gated;
    }

    protected function applyToolIngress(string $kubectl, ClusterTool $tool, string $host, bool $ssoWired, bool $isLocal): bool
    {
        $view = "k8s.{$tool->value}.ingress";
        if (! view()->exists($view)) {
            $this->laraKubeError("No ingress template for '{$tool->value}' — cannot toggle its SSO middleware.");

            return false;
        }

        return $this->applyManifest($kubectl, view($view, [
            'host' => $host,
            'ssoWired' => $ssoWired,
            'isLocal' => $isLocal,
            'vpnOnly' => str_contains(Process::run("{$kubectl} get ingress {$tool->value} -n {$tool->namespace()} -o jsonpath=".escapeshellarg('{.metadata.annotations}').' --ignore-not-found')->output(), 'vpn-only'),
            'proxied' => str_contains(Process::run("{$kubectl} get ingress {$tool->value} -n {$tool->namespace()} -o jsonpath=".escapeshellarg('{.metadata.annotations}').' --ignore-not-found')->output(), 'cloudflare-proxied'),
        ])->render(), "{$tool->value}-ingress");
    }

    protected function applyManifest(string $kubectl, string $yaml, string $name): bool
    {
        $temporaryDirectory = TemporaryDirectory::make();
        $tmp = $temporaryDirectory->path("larakube-{$name}.yaml");
        file_put_contents($tmp, $yaml);
        $result = Process::run("{$kubectl} apply -f {$tmp}");
        $temporaryDirectory->delete();

        return $result->successful();
    }

    protected function unwireSynapseOidc(string $kubectl, string $ns): void
    {
        $chat = $this->chatNames($kubectl);
        if ($chat === null) {
            return;
        }

        $smtp = $this->readChatWiredSmtp($kubectl, $ns);
        // Read back MAS state so this doesn't clobber an already-active MAS
        // mode — renderSynapseConfig() always prefers $mas over oidc_providers:, so
        // this is a safe no-op on the auth block whenever MAS is active
        // (there's no oidc_providers: block for it to unwire in that case).
        $mas = $this->readChatWiredMas($kubectl, $ns);
        $raw = trim(Process::run("{$kubectl} get secret {$chat->secret(SecretKind::CONFIG)} -n {$ns} -o jsonpath=".escapeshellarg('{.data.homeserver\.yaml}'))->output());
        if ($raw === '') {
            return;
        }

        $rawYaml = (string) base64_decode($raw);
        $homeserver = $this->renderSynapseConfig($rawYaml, $smtp, null, $mas);

        $temporaryDirectory = (new TemporaryDirectory)->permission(0700)->deleteWhenDestroyed()->create();
        $tmp = $temporaryDirectory->path().'/homeserver.yaml';
        file_put_contents($tmp, $homeserver);
        $result = Process::run(
            "{$kubectl} create secret generic {$chat->secret(SecretKind::CONFIG)} -n {$ns} --from-file=homeserver.yaml={$tmp} --dry-run=client -o yaml | {$kubectl} apply -f -",
        );
        $temporaryDirectory->delete();

        if ($result->successful()) {
            Process::run("{$kubectl} rollout restart deployment/{$chat->deployment()} -n {$ns}");
        }
    }

    protected function unwireOpenBaoOidc(string $kubectl, string $ns): void
    {
        $rootToken = $this->readOpenBaoBootstrapSecret($kubectl, $ns, 'root-token');
        if ($rootToken === null) {
            return;
        }

        $exec = "{$kubectl} exec deploy/{$this->secretsNames($kubectl)?->deployment()} -n {$ns} -- env BAO_TOKEN=".escapeshellarg($rootToken).' BAO_ADDR=http://127.0.0.1:8200';
        Process::run("{$exec} bao auth disable oidc");
    }

    /**
     * Deregister NetBird's Zitadel identity provider via its own REST API —
     * additive by construction, never touches management.json/EmbeddedIdP/
     * the setup-key flow. A no-op if no 'zitadel'-type entry is found (e.g.
     * already unwired).
     */
    protected function unwireNetbirdOidc(string $kubectl, string $ns, string $toolHost): void
    {
        $netbirdPat = $this->readClusterSecretKey($kubectl, $ns, $this->vpnSecret($kubectl), 'pat');
        if ($netbirdPat === null) {
            return;
        }

        $providers = $this->listVpnIdentityProviders($toolHost, $netbirdPat);
        if ($providers === null) {
            return;
        }

        foreach ($providers as $provider) {
            if (($provider['type'] ?? null) === 'zitadel') {
                $this->deleteVpnIdentityProvider($toolHost, $netbirdPat, (string) ($provider['id'] ?? ''));
                break;
            }
        }
    }
}
