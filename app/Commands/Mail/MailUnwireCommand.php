<?php

namespace App\Commands\Mail;

use App\Apps\AppLifecycleManager;
use App\Apps\InstalledDataApps;
use App\Data\ConfigData;
use App\Enums\ClusterTool;
use App\Enums\SecretKind;
use App\Services\Kubectl;
use App\Traits\InteractsWithChat;
use App\Traits\InteractsWithClusterContext;
use App\Traits\InteractsWithMail;
use App\Traits\InteractsWithSso;
use App\Traits\InteractsWithToolRegistry;
use App\Traits\InteractsWithZitadelApi;
use App\Traits\LaraKubeOutput;
use App\Traits\PicksRegisteredTool;
use App\Traits\RequiresFlagsWhenNonInteractive;
use App\Traits\ResolvesToolEngine;
use App\Traits\ResolvesToolHost;
use App\Traits\StreamsProcessOutput;
use App\Traits\SyncsClusterSecrets;
use Illuminate\Support\Facades\Process;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Spatie\TemporaryDirectory\TemporaryDirectory;

class MailUnwireCommand extends Command
{
    use InteractsWithChat, InteractsWithClusterContext, InteractsWithMail, InteractsWithSso, InteractsWithToolRegistry, InteractsWithZitadelApi, LaraKubeOutput, PicksRegisteredTool, RequiresFlagsWhenNonInteractive, ResolvesToolEngine, ResolvesToolHost, StreamsProcessOutput, SyncsClusterSecrets;

    protected $signature = 'mail:unwire
        {environment=local : Environment whose mail settings to unwire}
        {--tool= : The tool to unwire from Stalwart}
        {--domain= : The instance to target (e.g. --domain=blog.example.com). Omit for the default instance. Ignored with --all}
        {--engine= : Specific engine to target explicitly, skipping auto-detection (e.g. --engine=pocketbase)}
        {--all   : Unwire every installed SMTP-capable tool}
        {--context= : Target a specific kube-context}
        {--force : Skip confirmation prompt}';

    protected $description = 'Unwire SMTP mail settings from a tool and restart its deployment';

    /**
     * The instance --domain points at, or '' for this tool's default.
     *
     * --all deliberately ignores it, the same way mail:wire does: one domain
     * cannot mean something sensible across many tools at once.
     */
    protected ?string $pickedHost = null;

    public function handle(): int
    {
        $this->renderHeader();

        $env = (string) $this->argument('environment');

        $projectPath = getcwd();
        $config = file_exists($projectPath.'/'.ConfigData::CONFIG_FILE)
            ? ConfigData::loadFromFile($projectPath)
            : null;

        $context = (string) $this->option('context') ?: null;
        if (! $context && $config && $env !== 'local') {
            $context = $this->environmentContextOrCurrent($config, $env);
        }

        $kubectl = Kubectl::forContext($context)->prefix();

        $slug = (string) ($this->option('tool') ?? '');
        if ($slug !== '' && ClusterTool::tryFrom($slug) === null) {
            return $this->unwireDataApp($kubectl, $slug);
        }

        $targets = $this->resolveTargets($kubectl);

        return $this->unwireTargets($kubectl, $targets, $env);
    }

    /** A data app: delete the SMTP Secret mail:wire wrote and restart it. */
    protected function unwireDataApp(string $kubectl, string $slug): int
    {
        try {
            $app = app(InstalledDataApps::class)->find($kubectl, $slug, (string) ($this->option('domain') ?? ''));
        } catch (RuntimeException $e) {
            $this->laraKubeError($e->getMessage());

            return 1;
        }
        $spec = $app?->appSpec();
        if ($app === null || $spec === null) {
            $this->laraKubeError("Unknown tool '{$slug}': no built-in tool or installed app has that name.");

            return 1;
        }

        app(AppLifecycleManager::class)->unwire(Kubectl::fromPrefix($kubectl), $spec, $app->instance(), $app->namespace(), 'smtp');
        $this->laraKubeInfo("✅ {$app->label()} no longer sends mail through Stalwart.");

        return 0;
    }

    protected function resolveTargets(string $kubectl): array
    {
        $option = (string) ($this->option('tool') ?? '');
        if ($option !== '') {
            $tool = ClusterTool::tryFrom($option);
            if ($tool === null) {
                $this->laraKubeError("Unknown tool '{$option}'.");

                return [];
            }

            return [$tool];
        }

        if ($this->option('all')) {
            $installed = [];
            foreach (ClusterTool::cases() as $candidate) {
                // hasMailWire() is the pair's marker contract (HasSmtpWiring),
                // and it already folds in SSO -- Zitadel takes SMTP through its
                // own API rather than deployment env, so it has no smtpEnv()
                // schema but is still mail-wireable. That special case used to
                // be spelled out at every call site.
                if (! $candidate->hasMailWire()) {
                    continue;
                }
                if ($this->isToolInstalledForMail($kubectl, $candidate)) {
                    $installed[] = $candidate;
                }
            }

            return $installed;
        }

        if ($this->option('no-interaction')) {
            $this->laraKubeError('Passing --tool or --all is required when running in non-interactive mode.');

            return [];
        }

        $picked = $this->pickRegisteredTool(
            $kubectl,
            'Which tool do you want to unwire from Stalwart mail?',
            fn (ClusterTool $candidate): bool => $candidate->hasMailWire()
                && $this->isToolInstalledForMail($kubectl, $candidate),
            emptyMessage: 'No SMTP-capable tools are registered on this cluster.',
            only: $this->namedTool() ?: null,
            domain: (string) ($this->option('domain') ?: '') ?: null,
        );

        if ($picked === null) {
            return [];
        }

        $this->pickedHost = $picked[1];

        return [$picked[0]];
    }

    protected function targetInstance(string $kubectl, ClusterTool $tool): string
    {
        if ($this->option('all')) {
            return '';
        }

        // Explicit --domain wins; otherwise the instance the picker resolved,
        // so unwire targets the row you actually selected.
        $domain = (string) ($this->option('domain') ?: '');
        $host = $domain !== '' ? $this->normalizeTargetHost($domain) : (string) $this->pickedHost;

        return $host !== '' ? $this->resolveInstanceForDomain($kubectl, $tool, $host) : '';
    }

    protected function unwireTargets(string $kubectl, array $targets, string $env): int
    {
        if ($targets === []) {
            $this->laraKubeError('No target tool specified or installed to unwire.');

            return 1;
        }

        $unwired = [];
        foreach ($targets as $tool) {
            if ($tool === ClusterTool::ZITADEL) {
                $ssoNs = $this->ssoNamespace();
                $pat = $this->readSsoSecret($kubectl, $ssoNs, 'machine-pat');
                $ssoHost = $this->resolveSsoHostReadOnly($env, null, $kubectl);
                if ($pat && $ssoHost) {
                    $this->zitadelConfigureSmtp($ssoHost, $pat, '', '', '', '', '');
                }
                $unwired[] = $tool->getLabel();

                continue;
            }

            $engine = $tool->engines() !== [] ? $this->resolveInstanceEngine($kubectl, $tool, '', (string) ($this->option('engine') ?: '') ?: null) : null;

            if ($tool->configuresViaConfigFile($engine)) {
                if ($this->unwireSynapseSmtp($kubectl, $tool)) {
                    $unwired[] = $tool->getLabel();
                }

                continue;
            }

            // Previously called with no $engine at all — for a multi-engine
            // tool (DATA) this always resolved Directus's schema regardless
            // of the engine just computed above, the same bug class as
            // isToolInstalledForMail().
            $schema = $tool->smtpEnv($engine);
            if ($schema === null) {
                continue;
            }

            $unset = array_values($schema['vars']);
            if (! empty($schema['static'])) {
                $unset = array_merge($unset, array_keys($schema['static']));
            }
            $pairs = implode(' ', array_map(fn (string $key) => $key.'-', $unset));

            $ok = false;
            $this->withSpin("Unwiring mail from {$tool->getLabel()}...", function () use ($kubectl, $schema, $pairs, &$ok): void {
                $ok = Process::run("{$kubectl} set env deployment/{$schema['deployment']} -n {$schema['namespace']} {$pairs}")->successful();
                if ($ok) {
                    Process::run("{$kubectl} rollout restart deployment/{$schema['deployment']} -n {$schema['namespace']}");
                }

                // Mirror mail:wire's also_patch loop — secondary components
                // that shared the PRIMARY's SMTP secret (e.g. GlitchTip's
                // worker) must lose it too, or they keep mailing Stalwart.
                foreach ($schema['also_patch'] ?? [] as $secondaryDeployment) {
                    if (! $ok) {
                        break;
                    }
                    $ok = Process::run("{$kubectl} set env deployment/{$secondaryDeployment} -n {$schema['namespace']} {$pairs}")->successful();
                    if ($ok) {
                        Process::run("{$kubectl} rollout restart deployment/{$secondaryDeployment} -n {$schema['namespace']}");
                    }
                }
            });

            if ($ok) {
                $unwired[] = $tool->getLabel();
            }
        }

        $this->laraKubeNewLine();
        foreach ($unwired as $label) {
            $this->laraKubeInfo("✅ {$label} no longer routes mail through Stalwart.");
        }

        return 0;
    }

    protected function unwireSynapseSmtp(string $kubectl, ClusterTool $tool): bool
    {
        $schema = $tool->smtpEnv('matrix');
        if ($schema === null) {
            return false;
        }

        $chat = $this->chatNames($kubectl);
        if ($chat === null) {
            return false;
        }

        $ns = $schema['namespace'];
        $ok = true;

        $this->withSpin('Unwiring Matrix (Synapse) mail from homeserver.yaml...', function () use ($kubectl, $ns, $chat, &$ok): void {
            $oidc = $this->readChatWiredOidc($kubectl, $ns);
            $mas = $this->readChatWiredMas($kubectl, $ns);

            $raw = Process::run("{$kubectl} get secret {$chat->secret(SecretKind::CONFIG)} -n {$ns} -o jsonpath=".escapeshellarg('{.data.homeserver\.yaml}'))->output();
            if (trim($raw) === '') {
                $ok = false;

                return;
            }
            $rawYaml = (string) base64_decode(trim($raw));

            $homeserver = $this->renderSynapseConfig($rawYaml, null, $oidc, $mas);

            $temporaryDirectory = (new TemporaryDirectory)->permission(0700)->deleteWhenDestroyed()->create();
            $tmp = $temporaryDirectory->path().'/homeserver.yaml';
            file_put_contents($tmp, $homeserver);
            $result = Process::run(
                "{$kubectl} create secret generic {$chat->secret(SecretKind::CONFIG)} -n {$ns} --from-file=homeserver.yaml={$tmp} --dry-run=client -o yaml | {$kubectl} apply -f -",
            );
            $temporaryDirectory->delete();

            $ok = $result->successful();
            if ($ok) {
                Process::run("{$kubectl} rollout restart deployment/{$chat->deployment()} -n {$ns}");
                Process::run("{$kubectl} delete secret {$chat->secret(SecretKind::SMTP)} -n {$ns} --ignore-not-found");
            }
        });

        if (! $ok) {
            $this->laraKubeError('Failed to unwire Synapse mail from homeserver.yaml.');
        }

        return $ok;
    }
}
