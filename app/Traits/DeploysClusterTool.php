<?php

namespace App\Traits;

use App\Data\ConfigData;
use App\Enums\ClusterTool;
use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Services\Tools\ToolInitSpec;
use App\Support\Labels;
use App\Support\ToolRevision;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

use function Laravel\Prompts\select;

use RuntimeException;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/**
 * The single source of truth for "which cluster does this tool's deploy/
 * remove actually target" and "did the remove actually work" — two things
 * several `*InitCommand`s got wrong independently, in different ways, because
 * the env/context boilerplate was hand-copied into every command instead of
 * shared:
 *
 *   - tool:init --tool=grafana, tool:init --tool=openbao, tool:init --tool=glitchtip, tool:init --tool=kuma, and tool:init --tool=forgejo built
 *     their kubectl from the raw --context option ONLY, on both deploy and
 *     remove — never resolving it from the {environment} argument at all. So
 *     `tool:init --tool=grafana production` (no explicit --context) silently applied
 *     manifests to whatever the ambient current kube-context happened to be,
 *     not production's actual saved cluster target.
 *   - tool:init --tool=metabase got deploy right but skipped context
 *     resolution entirely on --remove, same bug, narrower blast radius.
 *   - Every tool's remove path ran its steps via `withSpin(..., fn () =>
 *     Process::run(...))` with no return, so a failed step correctly painted
 *     a red "failed" in the spinner but the command carried on regardless and
 *     printed "✅ removed" / exited 0 no matter what actually happened.
 *
 * resolveToolContext() fixes the first; removeResources() fixes the second —
 * by handing back the real boolean instead of discarding it, so a caller can
 * (and now does) abort instead of lying about the outcome.
 */
trait DeploysClusterTool
{
    use InteractsWithProjectConfig, InteractsWithToolRegistry, ResolvesEnvironmentContext, RunsKubectlSteps;
    use InteractsWithTraefik, ManagesLocalCa;

    /**
     * Target kube-context resolved or chosen during environment resolution.
     */
    protected ?string $resolvedToolContext = null;

    /**
     * Resolve the kube-context for a tool's deploy/remove. An explicit
     * --context always wins; local always means "whatever kubectl currently
     * points at" (null, unchanged behavior); otherwise the env's saved cloud
     * target (environments.{env}.cloud, read from .larakube.local.json) —
     * falling back to the ambient context only when no target was ever
     * captured for that environment, same as the tools that already got this
     * right (tool:init --tool=stalwart, tool:init --tool=n8n, tool:init --tool=teable, tool:init --tool=vaultwarden).
     */
    protected function resolveToolContext(string $env, ?string $explicitContext = null): ?string
    {
        $explicitContext = $explicitContext !== null && $explicitContext !== '' ? $explicitContext : null;
        $explicitContext ??= $this->resolvedToolContext ?? null;

        // An explicit flag is the escape hatch and bypasses everything —
        // deliberately not recorded, so passing it can never trigger the
        // SSH-details capture as a side effect of a one-off run.
        if ($explicitContext !== null) {
            return $explicitContext;
        }

        if ($env === 'local') {
            return null;
        }

        $projectPath = getcwd();
        $config = $this->getProjectConfig($projectPath);

        // An environment name is PROJECT-relative: the same cluster can be
        // "production" here and "staging" next door, and that only has to make
        // sense inside one project. So the answer lives in that project's
        // .larakube.local.json (ADR 0007) — the same place cloud:deploy reads —
        // and never in machine-wide state, which cannot represent two projects
        // meaning different clusters by the same word.
        if ($config !== null) {
            if ($recorded = $this->recordedContextFor($config, $env)) {
                return $recorded;
            }

            // Nothing recorded yet: capture it ONCE, here, into the project.
            // That is what makes `tool:init --tool=twenty production` afterwards need no
            // question — it reads what tool:init --tool=directus just established.
            if ($this->canPromptForContext()) {
                if ($chosen = $this->captureToolContext($config, $env, $projectPath)) {
                    return $chosen;
                }
            }
        }

        // Outside a project there is nowhere to record and nothing to read, so
        // the flag is the only honest answer. Never the current kube-context:
        // that is how a production tool landed on a local cluster and still
        // reported success.
        throw new RuntimeException(
            "No kube-context recorded for '{$env}'. Pass --context=<kube-context> so this targets "
            .'the right cluster — refusing to fall back to the current context, which would deploy '
            .'a cloud tool onto whatever cluster kubectl happens to point at.',
        );
    }

    /**
     * Ask which cluster this environment is, and record ONLY that.
     *
     * Deliberately not promptCloudTarget(): that also captures SSH user, port
     * and key, which exist solely for cloud:deploy's image sideload
     * (`docker save | ssh … ctr images import`). A cluster tool speaks kubectl
     * and nothing else, so demanding SSH credentials to install one is asking
     * for a secret the command will never use.
     *
     * Recording just the ip is sufficient: user/port/key each default
     * independently (larakube / 22 / ~/.ssh/id_rsa), and cloud:configure
     * refines them if and when a deploy actually needs something else.
     */
    protected function captureToolContext(ConfigData $config, string $env, string $projectPath): ?string
    {
        $contexts = $this->kubeContextChoices();

        if ($contexts === []) {
            return null;
        }

        $choice = select(
            label: "Which cluster is '{$env}'?",
            options: array_combine($contexts, $contexts),
            hint: 'Saved to .larakube.local.json, so every tool in this project reads it.',
        );

        $data = $config->toArray();

        // A larakube-<ip> context IS a VPS, so store the ip — otherwise the env
        // would look "managed" (context, no ip) and cloud:deploy would demand a
        // registry for a server it can sideload into.
        $data['environments'][$env]['cloud'] = preg_match('/^larakube-(.+)$/', $choice, $m)
            ? ['ip' => $m[1]]
            : ['context' => $choice];

        ConfigData::from($data)->saveToFile($projectPath);

        $this->laraKubeInfo("Saved to .larakube.local.json (environments.{$env}.cloud) — other tools won't ask again.");

        return $choice;
    }

    /** The context an environment is recorded as reaching, from the project blueprint. */
    protected function recordedContextFor(ConfigData $config, string $env): ?string
    {
        $cloud = $config->getCloud($env);

        return $cloud?->context ?: ($cloud?->ip ? 'larakube-'.$cloud->ip : null);
    }

    /**
     * Self-contained, unlike cannotPrompt() — that lives in
     * RequiresFlagsWhenNonInteractive, which not every consumer of this trait
     * composes (SsoWireCommand does not), so calling it here is fatal on
     * exactly the commands least likely to be exercised interactively.
     */
    protected function canPromptForContext(): bool
    {
        if (app()->runningUnitTests()) {
            return false;
        }

        if ($this instanceof Command && $this->option('no-interaction')) {
            return false;
        }

        return stream_isatty(STDIN);
    }

    /** @return list<string> */
    protected function kubeContextChoices(): array
    {
        $lines = explode("\n", Process::run(Kubectl::current()->prefix().' config get-contexts -o name')->output());

        return array_values(array_filter(array_map('trim', $lines)));
    }

    /**
     * Run one `kubectl delete ...` teardown step and hand back whether it
     * actually succeeded, instead of the widespread pattern of running it via
     * withSpin and discarding the result. Callers should check this and abort
     * (return 1) rather than continue on to a false "✅ removed" message.
     */
    protected function removeResources(string $label, string $command): bool
    {
        return $this->runCheckedStep($label, $command);
    }

    /**
     * The create/apply-direction sibling of removeResources() — same "check
     * the actual result instead of discarding it" discipline, for a
     * `kubectl apply`/`create` step rather than a teardown one (e.g.
     * vpn:wire's Middleware apply). Both delegate to the same underlying
     * checked-spin so the semantics never drift apart.
     */
    protected function applyResource(string $label, string $command): bool
    {
        return $this->runCheckedStep($label, $command);
    }

    /**
     * Refuse `--vpn-only` on a tool with no VPN mode — the public
     * infrastructure set (data, link, mail, meet, sso, support). Cannot rely
     * on ensureVpnMiddleware() alone: it no-ops for null targets, which
     * would let the tool's Ingress render its vpn-only annotation pointing
     * at a Middleware CRD that is never created — breaking the whole router
     * for every visitor, the exact bug `vpn:wire` exists to prevent (see
     * plans/active/vpn-wire.md).
     */
    protected function assertVpnOnlySupported(ClusterTool $tool): bool
    {
        if ($tool->vpnMiddlewareTarget() !== null) {
            return true;
        }

        $this->laraKubeError("'{$tool->value}' doesn't have a --vpn-only ingress mode.");

        return false;
    }

    /**
     * Create (or idempotently re-apply) the Traefik ipAllowList Middleware a
     * tool's `--vpn-only` ingress annotation references — BEFORE that
     * ingress is ever applied. Without this, `{tool}:init --vpn-only` sets
     * an annotation pointing at a Middleware CRD that doesn't exist yet,
     * which breaks the whole router for every visitor (see
     * plans/active/vpn-wire.md — this is the actual fix for that bug, not
     * just `vpn:wire` existing as a standalone command). Shared by every
     * `*:init --vpn-only` and by VpnWireCommand::wire(), so the two paths
     * can never drift apart. A no-op (returns true) for tools with no
     * vpnMiddlewareTarget().
     */
    protected function ensureVpnMiddleware(ClusterTool $tool, string $kubectl, ?string $instance = null, ?string $engine = null): bool
    {
        $target = $tool->vpnMiddlewareTarget($instance, $engine);
        if ($target === null) {
            return true;
        }

        $manifest = view('k8s.netbird.ip-allow-list-middleware', [
            'name' => $target['name'],
            'namespace' => $target['namespace'],
        ])->render();

        return $this->kubectlStep(
            "Ensuring VPN-only Middleware for {$tool->getLabel()}...",
            fn () => Kubectl::fromPrefix($kubectl)->apply($manifest),
        );
    }

    /**
     * Register this tool in the cluster's tool registry so it's
     * recognized as installed (e.g. by `tool:remove` and mail/S
     * wiring prompts). Every *:init command calls this at the end
     * of a successful deploy — no need for the `tool:add` proxy
     * to be the only path that registers.
     *
     * $instance defaults to null, not '': every tool's instance identifier
     * is a real, non-empty, host-derived slug (ClusterTool::
     * instanceSlugFromHost()) — the SAME derivation for a tool's first
     * instance as for any later one, no special-cased "default install"
     * value. A caller that already knows its instance (Notes, Data, CRM,
     * Design) passes it explicitly; every other *:init command gets it
     * derived here automatically from $host, with zero changes needed on
     * their end.
     */
    protected function registerDeployedTool(ClusterTool $tool, string $kubectl, ?string $host = null, ?string $instance = null, array $extra = []): bool
    {
        $instance ??= $host !== null ? $tool->instanceSlugFromHost($host) : null;
        $metadata = $host !== null ? ['host' => $host] : [];

        // Remember the proxy choice this install rendered, so a re-run without
        // --proxied keeps it.
        if (property_exists($this, 'lastProxied') && $this->lastProxied !== null) {
            $metadata['proxied'] = $this->lastProxied;
        }

        // Remember whether this instance bypassed Plex Commons — generically,
        // for every *:init command that offers --no-plex, with no per-tool
        // wiring needed here. Without this, `tool:list` has no way to tell a
        // --no-plex instance apart from a Commons one and reports the same
        // templated tenant name for both (the bug behind a --no-plex install
        // showing a live "Plex Commons" database it never actually has).
        if (method_exists($this, 'hasOption') && ($this->hasOption('no-plex') || $this->hasOption('db'))) {
            $dbChoice = $this->hasOption('db') ? strtolower(trim((string) $this->option('db'))) : '';
            $metadata['noPlex'] = ($this->hasOption('no-plex') && (bool) $this->option('no-plex')) || $dbChoice === 'sqlite';
        }

        if (($guest = GuestSpace::activeToken()) !== null) {
            $metadata['guest'] = $guest;
            $metadata['namespace'] = GuestSpace::namespace($guest);
        }

        $registered = $this->registerTool($kubectl, $tool, array_merge($metadata, $extra), $instance);

        if ($registered) {
            $this->stampToolWorkloads($tool, $kubectl, $instance);
        }

        // Issue the local cert HERE, from the tool-install path, because this
        // is the one seam every *:init already passes through with its own
        // host in hand. Cluster tools are cluster-scoped: requiring a project
        // to get a working certificate for one is the wrong layering, and
        // KumaInitCommand shows what that costs — it reaches for
        // getProjectConfig(getcwd()) and silently skips the cert sync
        // entirely when there is no project.
        //
        // This is also the closest local analogue to production, where
        // creating the Ingress is what triggers Traefik's ACME HTTP-01
        // challenge. The local CA stands in for Let's Encrypt.
        if ($registered && $host !== null) {
            $this->issueLocalCertForHost($host, $kubectl);
        }

        return $registered;
    }

    /**
     * Annotate this instance's workloads with the revision that rendered them
     * and the options they were installed with, so `tool:outdated` can tell
     * a stale install apart and `tool:update` can re-run it the same way.
     * Best-effort: a failed annotate never fails the install.
     */
    protected function stampToolWorkloads(ClusterTool $tool, string $kubectl, ?string $instance): void
    {
        Kubectl::fromPrefix($kubectl)->raw([
            'annotate', 'deployment,statefulset,daemonset',
            '-n', $tool->namespace(),
            '-l', $this->toolWorkloadSelector($tool, $instance),
            Labels::REVISION.'='.ToolRevision::for($tool),
            Labels::INSTALL_OPTIONS.'='.json_encode($this->recordableInstallOptions($tool), JSON_UNESCAPED_SLASHES),
            '--overwrite',
        ]);
    }

    /**
     * The options the instance's previous install was stamped with; [] before its first stamp.
     *
     * @return array<string, mixed>
     */
    protected function recordedInstallOptions(string $kubectl, ClusterTool $tool, ?string $instance): array
    {
        $result = Kubectl::fromPrefix($kubectl)->raw([
            'get', 'deployment,statefulset,daemonset',
            '-n', $tool->namespace(),
            '-l', $this->toolWorkloadSelector($tool, $instance),
            '-o', 'json',
        ]);

        foreach ($result->ok ? ($result->json()['items'] ?? []) : [] as $item) {
            $options = json_decode((string) ($item['metadata']['annotations'][Labels::INSTALL_OPTIONS] ?? ''), true);

            if (is_array($options)) {
                return $options;
            }
        }

        return [];
    }

    /**
     * The `:init` options worth replaying on an update: those this run set,
     * minus the mechanics (`--context`, `--force`) and anything that can carry
     * a credential. Custom env values live in the tool's own ConfigMap/Secret,
     * which a re-run keeps, so they're left out too.
     *
     * @return array<string, string|bool|list<string>>
     */
    protected function recordableInstallOptions(ClusterTool $tool): array
    {
        if (! method_exists($this, 'hasOption')) {
            return [];
        }

        $recorded = [];

        foreach (ToolInitSpec::for($tool) as $option) {
            $name = $option->name;

            if ($option->isMechanics()
                || in_array($name, ['custom-env', 'custom-env-secret', 'gcp-credentials'], true)
                || preg_match('/secret|token|password|credential|key-id/', $name) === 1
                || ! $this->hasOption($name)) {
                continue;
            }

            $value = $this->option($name);

            if ($value === null || $value === false || $value === '' || $value === []) {
                continue;
            }

            $recorded[$name] = $value;
        }

        ksort($recorded);

        return $recorded;
    }

    /**
     * Add $host to the shared local certificate, if it is a local host.
     *
     * A tool installed at a non-default host (`tool:init --tool=directus --domain=`, which
     * ADR 0012 makes a first-class way to run a second instance) was never
     * covered: the SAN list is built from SharedClusterService's DEFAULT
     * prefixes, so the browser rejected the instance the command had just
     * printed an https:// URL for.
     *
     * Deliberately NOT a wildcard. Production issues one certificate per host
     * via HTTP-01 and has no wildcards at all, so a blanket `*.{tld}` locally
     * would let a host work in dev that could never get a certificate in
     * production — hiding the failure exactly where it is cheapest to catch.
     */
    protected function issueLocalCertForHost(string $host, string $kubectl): void
    {
        if (! $this->isLocalCertHost($host)) {
            return;
        }

        // Issuing a cert shells out to openssl and pushes a Secret with
        // kubectl. Every *:init test would have to fake both just to register
        // a tool, so this stays out of the suite the same way cannotPrompt()
        // does — the decision logic itself is tested directly instead.
        if (app()->runningUnitTests()) {
            return;
        }

        // One cert, one SAN, for this host alone — the same shape ACME
        // produces in production when the Ingress appears.
        $this->ensureHostCertExists($host);
        // The cluster this tool was installed on, never whichever one is selected.
        $this->applyTraefikCertResources('traefik', Kubectl::fromPrefix($kubectl));
    }

    /**
     * Can THIS machine resolve $host to an address it can connect to?
     *
     * Public DNS being correct is not the same question. Every command here
     * reaches a tool over its hostname through getaddrinfo(), and a resolver
     * cache can disagree with the record that actually exists — `dig` queries
     * DNS directly and bypasses the cache, so it reports healthy while curl,
     * PHP and the CLI all fail.
     *
     * The cache is poisoned by our OWN teardown: a `*:remove` deletes the
     * Ingress, ExternalDNS deletes the record, and the operator's machine caches
     * that absence. On macOS it then answers with a NAT64-synthesised IPv6 and
     * no IPv4 — confirmed live 2026-08-29, where `dig` returned the right
     * address while every request returned 000 for hours.
     *
     * gethostbyname() travels the same path the HTTP client will and returns the
     * hostname unchanged when it cannot resolve, which is exactly the signal.
     */
    protected function hostResolvesLocally(string $host): bool
    {
        return gethostbyname($host) !== $host;
    }

    /** The remedy needs the operator's own password, so say it rather than attempt it. */
    protected function reportStaleResolverCache(string $host): void
    {
        $this->laraKubeWarn("This machine cannot resolve {$host}, though the DNS record exists.");
        $this->line('  <fg=gray>A stale entry cached while the record was missing is shadowing the real one —</>');
        $this->line('  <fg=gray>usually left behind by a teardown of this same tool. Flush the resolver cache:</>');
        $this->newLine();
        $this->line('  <fg=blue>  sudo dscacheutil -flushcache; sudo killall -HUP mDNSResponder</>  <fg=gray>(macOS)</>');
        $this->line('  <fg=blue>  sudo resolvectl flush-caches</>                                  <fg=gray>(systemd-resolved)</>');
        $this->newLine();
        $this->line("  <fg=gray>Confirm with</> <fg=blue>curl -o /dev/null -w '%{http_code}' https://{$host}/</><fg=gray> — anything but 000.</>");
    }

    /**
     * Delete a namespace without blocking on its finalizers.
     *
     * `kubectl delete namespace` waits for every object in it to finish
     * terminating, which routinely outruns Process::run()'s 60s default once
     * PVCs are involved — and a timeout THROWS, so the exception escaped the
     * teardown loop before unregisterTool() ran. Confirmed live 2026-08-28 on
     * netbird:remove: the namespace and both PVs were in fact deleted, but the
     * command reported failure and left a stale registry entry claiming the
     * tool was still installed.
     *
     * --wait=false returns as soon as the API server accepts the deletion,
     * which it then guarantees to completion. The poll below is only so the
     * caller sees the truth; still-terminating is reported, not failed.
     */
    protected function removeNamespace(string $label, string $kubectl, string $namespace): bool
    {
        return (bool) $this->withSpin($label, function () use ($kubectl, $namespace): bool {
            $cluster = Kubectl::fromPrefix($kubectl);
            $accepted = $cluster->raw(['delete', 'namespace', $namespace, '--ignore-not-found', '--wait=false'])->ok;

            if (! $accepted) {
                return false;
            }

            // Namespaces with PVCs commonly take a couple of minutes; the
            // deletion proceeds regardless of whether we are still watching.
            $deadline = now()->addMinutes(5);
            while (now()->lessThan($deadline)) {
                $exists = trim($cluster->raw(['get', 'namespace', $namespace, '--no-headers', '--ignore-not-found'])->output);

                if ($exists === '') {
                    return true;
                }

                Sleep::sleep(5);
            }

            // Accepted but still draining. The API server finishes this on its
            // own, so the teardown is not in doubt — only our patience is.
            return true;
        });
    }

    /**
     * Re-render a tool's Ingress with a (possibly new) primary host, reusing
     * every annotation already on the live object. Shared by `tool:alias`
     * (host unchanged, only $aliasHosts differ) and `tool:rebind` (host
     * changes) — one implementation, so they can't drift apart.
     *
     * $instance is passed INTO the view explicitly rather than left for the
     * template to re-derive from $primaryHost. That distinction is invisible
     * to tool:alias (its host never changes, so a fresh derivation would
     * match the pinned instance anyway), but it is the entire point for
     * tool:rebind: deriving fresh from a NEW host would mint a different
     * instance and silently defeat the whole fix (see
     * cli/plans/active/tool-rebind-host-identity.md). Every ingress template
     * must honor a passed-in `$instance` (`??=`, never a bare `=`) for this
     * to hold — see that same doc for the chat-ingress exception this
     * uncovered.
     *
     * $recordCurrentHost additionally stamps a `Labels::CURRENT_HOST`
     * ANNOTATION (never a label — a hostname has dots and can exceed the
     * 63-char DNS-1123 format labels require) with the live binding, purely
     * for operator visibility (`kubectl describe`/`tool:show`) — it is never
     * read back by any resolution logic, which always goes through the
     * registry.
     */
    protected function reapplyToolIngress(string $kubectl, ClusterTool $tool, string $primaryHost, array $aliasHosts, string $instance, bool $recordCurrentHost = false): bool
    {
        $view = "k8s.{$tool->value}.ingress";
        if (! view()->exists($view)) {
            return false;
        }

        $service = $tool->service();
        $isLocal = str_ends_with($primaryHost, '.test') || str_ends_with($primaryHost, '.localhost');

        $deploymentName = $tool->deploymentName($instance === '' ? null : $instance);
        $ingressName = $instance === '' ? ($service?->value ?? $tool->value) : "{$tool->value}-{$instance}";
        if ($tool === ClusterTool::POCKETBASE) {
            $ingressName = "{$deploymentName}-ingress";
        }

        $manifest = view($view, [
            'host' => $primaryHost,
            'aliasHosts' => $aliasHosts,
            'instance' => $instance === '' ? null : $instance,
            'serviceName' => $deploymentName,
            'deployName' => $deploymentName,
            'deploymentName' => $deploymentName,
            'ingressName' => $ingressName,
            'namespace' => $tool->namespace(),
            'isLocal' => $isLocal,
            // -o jsonpath goes through Kubectl::arg(), not a hand-quoted
            // '{...}' literal: single quotes are POSIX shell-quoting, which
            // cmd.exe doesn't interpret the same way.
            'vpnOnly' => str_contains(Process::run("{$kubectl} get ingress {$ingressName} -n {$tool->namespace()} -o ".Kubectl::arg('jsonpath={.metadata.annotations}').' --ignore-not-found')->output(), 'vpn-only'),
            'proxied' => str_contains(Process::run("{$kubectl} get ingress {$ingressName} -n {$tool->namespace()} -o ".Kubectl::arg('jsonpath={.metadata.annotations}').' --ignore-not-found')->output(), 'cloudflare-proxied'),
        ])->render();

        if (preg_match('/metadata:\s*\n\s*name:\s*([^\s]+)/m', $manifest, $matches)) {
            $ingressName = $matches[1];
        }

        $temporaryDirectory = TemporaryDirectory::make();
        $tmp = $temporaryDirectory->path("larakube-ingress-{$tool->value}.yaml");
        file_put_contents($tmp, $manifest);
        $result = Process::run("{$kubectl} apply -f {$tmp}");
        $temporaryDirectory->delete();

        if ($result->successful() && $recordCurrentHost) {
            Process::run("{$kubectl} annotate ingress {$ingressName} -n {$tool->namespace()} ".Labels::CURRENT_HOST."={$primaryHost} --overwrite");
        }

        return $result->successful();
    }

    private function toolWorkloadSelector(ClusterTool $tool, ?string $instance): string
    {
        return Labels::selector([Labels::TOOL => $tool->value] + ($instance !== null && $instance !== '' ? [Labels::INSTANCE => $instance] : []));
    }

    /**
     * Shared implementation: run $command under a spinner, return its real
     * success/failure.
     *
     * A timeout is a failed step, not an exception to unwind on: callers run
     * these inside teardown/deploy loops that still have bookkeeping to finish
     * (unregisterTool(), the next instance), and letting it throw skips all of
     * it while leaving the cluster half-changed.
     */
    private function runCheckedStep(string $label, string $command): bool
    {
        return (bool) $this->withSpin($label, function () use ($command): bool {
            try {
                return Process::run($command)->successful();
            } catch (ProcessTimedOutException) {
                return false;
            }
        });
    }
}
