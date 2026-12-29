<?php

namespace App\Commands\Mail;

use App\Apps\AppLifecycleManager;
use App\Apps\InstalledApp;
use App\Apps\InstalledDataApps;
use App\Data\ConfigData;
use App\Enums\ClusterTool;
use App\Exceptions\MissingFlagException;
use App\Services\Kubectl;
use App\Traits\InteractsWithClusterContext;
use App\Traits\InteractsWithMail;
use App\Traits\InteractsWithSso;
use App\Traits\InteractsWithToolRegistry;
use App\Traits\InteractsWithZitadelApi;
use App\Traits\LaraKubeOutput;
use App\Traits\PicksRegisteredTool;
use App\Traits\RequiresFlagsWhenNonInteractive;
use App\Traits\ResolvesToolEngine;
use App\Traits\StreamsProcessOutput;
use App\Traits\SyncsClusterSecrets;
use Illuminate\Support\Facades\Process;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

use LaravelZero\Framework\Commands\Command;
use RuntimeException;

class MailWireCommand extends Command
{
    use InteractsWithClusterContext, InteractsWithMail, InteractsWithSso, InteractsWithToolRegistry, InteractsWithZitadelApi, LaraKubeOutput, PicksRegisteredTool, RequiresFlagsWhenNonInteractive, ResolvesToolEngine, StreamsProcessOutput, SyncsClusterSecrets;

    protected $signature = 'mail:wire
        {environment=local : Environment whose mail server to target}
        {--tool= : The tool to wire to Stalwart}
        {--engine= : Specific engine to target explicitly, skipping auto-detection (e.g. --engine=wordpress)}
        {--domain= : The instance to target (e.g. --domain=blog.example.com). Omit for the default instance. Ignored with --all}
        {--all          : Wire every installed SMTP-capable tool}
        {--context=     : Target a specific kube-context}
        {--sender=      : Sender/login address (default: noreply@<domain>)}
        {--app-password= : Stalwart application password for the sender}
        {--forget       : Delete the cached sender credentials and exit}
        {--force        : Skip confirmation prompt}';

    protected $description = 'Point a tool (Windmill, …) at the Stalwart mail server for outbound email';

    /** Host of the instance the picker resolved, when no --instance/--domain was given. */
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
        $ns = $this->mailNamespace();

        // Clear the cached sender BEFORE the install check — a stale cache is
        // worth clearing even if Stalwart has since been removed.
        if ($this->option('forget')) {
            Process::run("{$kubectl} delete secret {$this->mailSenderSecretName($kubectl)} -n {$ns} --ignore-not-found");
            $this->laraKubeInfo('✅ Cleared cached sender credentials. Next mail:wire asks fresh.');

            return 0;
        }

        $targets = $this->resolveTargets($kubectl);

        if (! $this->isMailInstalled($kubectl, $ns)) {
            $this->laraKubeError('Stalwart is not installed. Run `larakube tool:init --tool=stalwart` first.');

            return 1;
        }

        $mailHost = $this->resolveMailHostReadOnly($env, $config, $kubectl);
        if (! $mailHost) {
            $this->laraKubeError("No Stalwart host is configured for '{$env}'. Run `larakube tool:init --tool=stalwart {$env}` first.");

            return 1;
        }

        $credentials = $this->resolveSenderCredentials($kubectl, $ns, $mailHost);
        if ($credentials === null) {
            return 1;
        }
        [$sender, $appPassword] = $credentials;

        if ($targets === []) {
            $this->laraKubeNewLine();
            $this->laraKubeInfo("✅ Verified and cached sender credentials for {$sender}.");
            $this->newLine();
            $this->line("  <fg=gray>Sender:</> <fg=blue>{$sender}</>");
            $this->line('  <fg=gray>Note:</>   No SMTP-capable tools are installed yet. Any tools installed in the future will pick these credentials up automatically.');
            $this->newLine();

            return 0;
        }

        $endpoint = $this->mailSmtpEndpoint($mailHost);
        $wired = [];

        foreach ($targets as $tool) {
            $ok = $tool instanceof InstalledApp
                ? $this->wireDataApp($kubectl, $tool, $endpoint, $sender, $appPassword, $env)
                : $this->wireTool($kubectl, $tool, $endpoint, $sender, $appPassword, $env);
            if ($ok) {
                $wired[] = $tool instanceof InstalledApp ? $tool->label() : $tool->getLabel();
            }
        }

        $this->laraKubeNewLine();
        if ($wired === []) {
            $this->laraKubeError('Nothing was wired.');

            return 1;
        }

        $this->laraKubeInfo('✅ Wired to Stalwart: '.implode(', ', $wired));
        $this->newLine();
        $this->line("  <fg=gray>Sender:</>  <fg=blue>{$sender}</>   <fg=gray>via</>  <fg=blue>{$endpoint['host']}:{$endpoint['port']}</> (implicit TLS/SSL)");
        $this->newLine();

        return 0;
    }

    /**
     * SMTP-capable tools (smtpEnv() !== null or SSO) whose Deployment is installed, and installed
     * data apps whose package declares `wiring.smtp`.
     *
     * @return array<int, ClusterTool|InstalledApp>
     */
    protected function resolveTargets(string $kubectl): array
    {
        $dataApps = app(InstalledDataApps::class);
        $slug = $this->option('tool');
        if (! $this->option('all') && is_string($slug) && $slug !== '' && ClusterTool::tryFrom($slug) === null) {
            try {
                $app = $dataApps->find($kubectl, $slug, (string) ($this->option('domain') ?: ''));
            } catch (RuntimeException $e) {
                $this->laraKubeError($e->getMessage());

                return [];
            }
            if ($app === null) {
                $this->laraKubeError("Unknown tool '{$slug}': no built-in tool or installed app has that name.");

                return [];
            }
            if (! isset($app->appSpec()?->wiring['smtp']) && $app->appSpec()?->provides('oidc_provider') === null) {
                $this->laraKubeError("{$app->label()} has no SMTP settings to wire.");

                return [];
            }

            return [$app];
        }

        $capable = array_filter(
            ClusterTool::cases(),
            fn (ClusterTool $t) => $t->smtpEnv() !== null,
        );

        $installed = array_values(array_filter(
            $capable,
            fn (ClusterTool $t) => $this->isToolInstalledForMail($kubectl, $t),
        ));

        if ($this->option('all')) {
            return [...$installed, ...$dataApps->withWiring($kubectl, 'smtp'), ...array_filter([$this->installedSso($kubectl)])];
        }

        $slug = $this->option('tool');
        if ($slug !== null) {
            $tool = ClusterTool::tryFrom($slug);
            if ($tool === null || $tool->smtpEnv() === null) {
                $this->laraKubeError("'{$slug}' is not an SMTP-capable tool.");

                return [];
            }

            if (! $this->isToolInstalledForMail($kubectl, $tool)) {
                $this->reportToolNotInstalled($kubectl, $tool, (string) $this->argument('environment'));

                return [];
            }

            return [$tool];
        }

        if ($installed === []) {
            return [];
        }

        // No --tool and no way to ask: fail with the flag name rather than
        // hanging on a prompt that will never be answered (CI, MCP, larakube proxy).
        if ($this->cannotPrompt()) {
            throw new MissingFlagException('tool', 'which tool to wire', 'larakube mail:wire production --tool=…');
        }

        // Registry-driven, so each INSTANCE gets its own row labelled with the
        // host that identifies it. The bare-label list this replaces could not
        // express a second instance at all.
        $picked = $this->pickRegisteredTool(
            $kubectl,
            'Which tool would you like to wire to Stalwart?',
            fn (ClusterTool $candidate): bool => $candidate->hasMailWire()
                && in_array($candidate, $installed, true),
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

    /**
     * A data app gets the sender through its package's `wiring.smtp`, which names the env keys;
     * the app's own Secret holds them and every component restarts.
     *
     * @param  array{host: string, port: string}  $endpoint
     */
    protected function wireDataApp(string $kubectl, InstalledApp $app, array $endpoint, string $sender, string $appPassword, string $env): bool
    {
        $spec = $app->appSpec();
        if ($spec === null) {
            return false;
        }

        if ($spec->provides('oidc_provider') !== null) {
            return $this->wireSso($kubectl, $app, $endpoint, $sender, $appPassword, $env);
        }

        $ok = false;
        $this->withSpin("Wiring {$app->label()}...", function () use ($kubectl, $app, $spec, $endpoint, $sender, $appPassword, &$ok): void {
            app(AppLifecycleManager::class)->wireSmtp(
                Kubectl::fromPrefix($kubectl),
                $spec,
                $app->instance(),
                $app->namespace(),
                ['host' => $endpoint['host'], 'port' => $endpoint['port'], 'user' => $sender, 'password' => $appPassword, 'from' => $sender],
            );
            $ok = true;
        });

        return $ok;
    }

    /**
     * Resolve the sender address + application password, VALIDATING them against
     * Stalwart (SMTP AUTH) before use — a cached-but-stale password would
     * otherwise wire a tool with a credential that silently fails to send. On
     * failure it re-prompts (interactive) or aborts with null (scripted /
     * explicit --app-password). Only a VERIFIED pair is cached to the
     * sender Secret. Explicit --sender/--app-password override the cache;
     * `mail:wire --forget` clears it entirely.
     *
     * @return array{0: string, 1: string}|null
     */
    protected function resolveSenderCredentials(string $kubectl, string $ns, string $mailHost): ?array
    {
        $cachedSender = $this->readMailSender($kubectl, $ns, 'sender');
        $cachedPassword = $this->readMailSender($kubectl, $ns, 'app-password');

        $usingCache = $cachedSender !== null && $cachedPassword !== null
            && ! $this->option('sender') && ! $this->option('app-password');

        $sender = (string) ($this->option('sender') ?: $cachedSender ?: text(
            label: 'Sender address (a Stalwart account)',
            default: $cachedSender ?: 'noreply@'.$this->senderDomain($mailHost),
            required: true,
        ));

        $appPassword = (string) ($this->option('app-password') ?: $cachedPassword ?: password(
            label: "Stalwart application password for {$sender}",
            required: true,
        ));

        // Verify against Stalwart before wiring — never trust a cached or flagged
        // credential blindly (that's how a stale password wired a tool that then
        // silently failed to send).
        $attempts = 0;
        while (! $this->senderAuthWorks($kubectl, $ns, $sender, $appPassword)) {
            $this->laraKubeWarn(($usingCache ? "The cached password for {$sender} is stale" : "Stalwart rejected that password for {$sender}").' (SMTP AUTH failed).');

            // Scripted run or an explicit (wrong) --app-password: can't re-prompt.
            if ($this->option('no-interaction') || $this->option('app-password') || ++$attempts > 3) {
                $this->laraKubeError("Could not authenticate {$sender}. Reset the account's password with `larakube mail:password {$sender}`, then re-run — or pass it directly with --app-password=.");

                return null;
            }

            // Ask for the current password — that's the whole point: a stale cache
            // just means "type the real one" (get/reset it via `mail:password`).
            $this->line("  <fg=gray>Enter the account's current password — reset it with </><fg=blue>larakube mail:password {$sender}</><fg=gray> if you don't have it.</>");
            $usingCache = false;
            $sender = (string) text(label: 'Sender address (a Stalwart account)', default: $sender, required: true);
            $appPassword = (string) password(label: "Password for {$sender}", required: true);

            // A terminal that can't render the masked prompt returns empty — bail
            // with actionable guidance rather than looping silently.
            if ($appPassword === '') {
                $this->laraKubeError("No password captured. If your terminal isn't accepting the masked prompt, pass it directly: larakube mail:wire <tool> --env=<env> --app-password='<password>'.");

                return null;
            }
        }

        if ($usingCache) {
            $this->laraKubeInfo("Using cached sender {$sender} (run `larakube mail:wire --forget` to clear it).");
        }

        // Cache only a VERIFIED pair.
        $env = (string) $this->argument('environment');
        $this->withSpin('Caching sender credentials...', function () use ($kubectl, $ns, $sender, $appPassword, $env): void {
            Kubectl::fromPrefix($kubectl)->putSecret(
                $ns,
                $this->mailSenderSecretName($kubectl),
                ['sender' => $sender, 'app-password' => $appPassword],
                $this->mailLabels($kubectl),
            );

            if ($this->isOpenBaoBootstrapped($kubectl, $this->secretsNamespace())) {
                $this->pushClusterSecret($kubectl, 'STALWART_MAIL_SENDER', $sender, $env);
                $this->pushClusterSecret($kubectl, 'STALWART_MAIL_PASSWORD', $appPassword, $env);
            }
        });

        return [$sender, $appPassword];
    }

    /**
     * Verify a sender + password can authenticate to Stalwart, by driving an
     * SMTP AUTH LOGIN against the submissions port (465, implicit TLS) from
     * inside the pod — no dependency on the operator's network reaching 465.
     */
    protected function senderAuthWorks(string $kubectl, string $ns, string $sender, string $password): bool
    {
        if ($sender === '' || $password === '') {
            return false;
        }

        $convo = "EHLO larakube\r\nAUTH LOGIN\r\n".base64_encode($sender)."\r\n".base64_encode($password)."\r\nQUIT\r\n";
        // NO -crlf: the convo already uses \r\n; -crlf would double it to \r\r\n,
        // which strict servers reject (RFC 2821 §2.7.1).
        $script = 'echo '.base64_encode($convo).' | base64 -d | openssl s_client -quiet -connect 127.0.0.1:465 2>/dev/null';
        $deployment = $this->mailDeploymentName($kubectl);
        $out = Process::timeout(30)->run(
            "{$kubectl} exec deploy/{$deployment} -n {$ns} -- sh -c ".escapeshellarg($script),
        )->output();

        return str_contains($out, '235'); // 235 = authentication accepted
    }

    /**
     * The sign-on app takes its SMTP settings through its own API, not through environment
     * variables on its Deployment.
     *
     * @param  array{host: string, port: string}  $endpoint
     */
    protected function wireSso(string $kubectl, InstalledApp $app, array $endpoint, string $sender, string $appPassword, string $env): bool
    {
        $pat = $this->readSsoSecret($kubectl, $this->ssoNamespace(), 'machine-pat');
        if ($pat === null) {
            $this->laraKubeError("Could not read {$app->label()}'s automation token. It may still be starting.");

            return false;
        }

        $ssoHost = $this->resolveSsoHostReadOnly($env, null, $kubectl);
        if ($ssoHost === null) {
            $this->laraKubeError("Could not find {$app->label()}'s address on '{$env}'.");

            return false;
        }

        $ok = false;
        $this->withSpin("Wiring {$app->label()}...", function () use ($ssoHost, $pat, $endpoint, $sender, $appPassword, $app, &$ok) {
            $ok = $this->zitadelConfigureSmtp(
                $ssoHost,
                $pat,
                $endpoint['host'].':'.$endpoint['port'],
                $sender,
                $appPassword,
                $sender,
                $app->label(),
            );

            return $ok;
        });

        return $ok;
    }

    /**
     * @param  array{host: string, port: string}  $endpoint
     */
    protected function wireTool(string $kubectl, ClusterTool $tool, array $endpoint, string $sender, string $appPassword, string $env): bool
    {
        $instance = $this->resolveWireInstance($kubectl, $tool);
        $engine = $this->resolveInstanceEngine($kubectl, $tool, $instance, $this->option('engine'));
        $schema = $tool->smtpEnv($engine, $instance);
        if ($schema === null) {
            return false;
        }

        $deployment = $schema['deployment'];
        $ns = $schema['namespace'];

        $logical = [
            'host' => $endpoint['host'],
            'port' => $endpoint['port'],
            'user' => $sender,
            'password' => $appPassword,
            'from' => $sender,
            'secure' => 'false',
        ];

        $staticVars = $schema['static'] ?? [];
        $data = $staticVars;
        foreach ($schema['vars'] as $key => $envName) {
            if (isset($logical[$key])) {
                $data[$envName] = $logical[$key];
            }
        }

        $secret = $schema['secret'];

        $ok = true;
        $label = $engine ? "{$tool->getLabel()} ({$engine})" : $tool->getLabel();
        $labels = $schema['labels'] ?? [];
        $this->withSpin("Wiring {$label}...", function () use ($kubectl, $ns, $secret, $data, $labels, $deployment, $schema, &$ok): void {
            Kubectl::fromPrefix($kubectl)->putSecret($ns, $secret, $data, $labels);

            $set = Process::run("{$kubectl} set env deployment/{$deployment} --from=secret/{$secret} -n {$ns}");
            $ok = $set->successful();

            // ADR 0018: $staticVars is already in the Secret (see $data
            // above) and already applied declaratively via --from=secret —
            // a second literal `kubectl set env KEY=value` pass here would
            // desync kubectl apply's bookkeeping for every future
            // `{tool}:init` re-run. Mail wiring has no sso_only_vars
            // concept, so there's no legitimate unset case left either.
            if ($ok) {
                Process::run("{$kubectl} rollout restart deployment/{$deployment} -n {$ns}");
                $this->forceExternalSecretReconcile($kubectl, $ns, $secret);
            }

            // Secondary components that share the PRIMARY's wiring secret
            // (e.g. GlitchTip's worker, which sends the alert emails) get
            // the same envFrom + restart.
            foreach ($schema['also_patch'] ?? [] as $secondaryDeployment) {
                if (! $ok) {
                    break;
                }
                $ok = Process::run("{$kubectl} set env deployment/{$secondaryDeployment} --from=secret/{$secret} -n {$ns}")->successful();
                if ($ok) {
                    Process::run("{$kubectl} rollout restart deployment/{$secondaryDeployment} -n {$ns}");
                }
            }
        });

        if (! $ok) {
            $this->laraKubeError("Failed to wire {$label}.");
        }

        return $ok;
    }

    protected function senderDomain(string $host): string
    {
        $parts = explode('.', $host);

        return count($parts) >= 2 ? implode('.', array_slice($parts, -2)) : $host;
    }
}
