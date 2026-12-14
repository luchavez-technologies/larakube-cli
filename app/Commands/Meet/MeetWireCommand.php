<?php

namespace App\Commands\Meet;

use App\Apps\InstalledApp;
use App\Services\Kubectl;
use App\Support\Labels;
use App\Traits\InteractsWithClusterContext;
use App\Traits\InteractsWithMeet;
use App\Traits\InteractsWithToolRegistry;
use App\Traits\LaraKubeOutput;
use App\Traits\RequiresFlagsWhenNonInteractive;
use App\Traits\ResolvesEnvironmentContext;
use App\Traits\ResolvesMeetWireTarget;
use App\Traits\ResolvesToolEnvironment;
use App\Traits\ResolvesToolHost;
use App\Traits\StreamsProcessOutput;
use Illuminate\Support\Facades\Process;
use LaravelZero\Framework\Commands\Command;

/**
 * Connect a consumer to the installed LiveKit SFU (Meet).
 *
 * The LiveKit data package ships the lk-jwt bridge on jwt.<meetHost> out of
 * the box, so wiring Matrix Chat writes its `synapse-meet-<instance>` Secret
 * and restarts Synapse so the init container re-renders homeserver.yaml.
 */
class MeetWireCommand extends Command
{
    use InteractsWithClusterContext, InteractsWithMeet, InteractsWithToolRegistry, LaraKubeOutput, RequiresFlagsWhenNonInteractive, ResolvesEnvironmentContext, ResolvesMeetWireTarget, ResolvesToolEnvironment, ResolvesToolHost, StreamsProcessOutput;

    protected $signature = 'meet:wire
        {environment=local : Environment whose Meet install to wire}
        {--tool= : The tool to connect to Meet (prompts when omitted)}
        {--domain= : The instance to target. Omit for the default instance}
        {--context= : Target a specific kube-context}
        {--force : Skip confirmation prompt}';

    protected $description = 'Connect a tool to the shared LiveKit SFU (Meet)';

    public function handle(): int
    {
        $this->renderHeader();

        $env = (string) $this->argument('environment');

        $context = $this->resolveMeetContext($env);
        $kubectl = Kubectl::forContext($context)->prefix();

        $sfu = $this->installedSfu($kubectl);
        if ($sfu === null) {
            $this->laraKubeError('Meet (LiveKit SFU) is not installed on this cluster. Install LiveKit from LaraKube Cloud first.');

            return 1;
        }

        $chat = $this->resolveMeetWireTarget($kubectl, 'wire');
        if ($chat === null) {
            return 1;
        }

        $jwtUrl = $this->sfuJwtUrl($sfu);

        if (! $this->wireSynapseCalling($kubectl, $chat, $jwtUrl)) {
            return 1;
        }

        $this->laraKubeNewLine();
        $this->laraKubeInfo('✅ Team Chat is wired to Meet.');
        $this->newLine();
        $this->line("  <fg=gray>Focus URL:</>  <fg=blue>{$jwtUrl}</>");
        $this->newLine();
        $this->line('  <fg=gray>Synapse is restarting — give it a moment before placing a call.</>');
        $this->newLine();

        return 0;
    }

    /**
     * Write Synapse's `synapse-meet-<instance>` Secret and restart its Deployment.
     */
    protected function wireSynapseCalling(string $kubectl, InstalledApp $chat, string $jwtUrl): bool
    {
        $spec = $chat->appSpec();
        if ($spec === null) {
            return false;
        }

        $ns = $chat->namespace();
        $instance = $chat->instance();
        $ok = true;

        $this->withSpin('Pointing Synapse at the Meet bridge...', function () use ($kubectl, $ns, $instance, $spec, $jwtUrl, &$ok): void {
            $result = Kubectl::fromPrefix($kubectl)->putSecret(
                $ns,
                $spec->tokenName('meet', $instance),
                ['MEET_JWT_URL' => $jwtUrl, 'jwt-url' => $jwtUrl],
                [
                    Labels::MANAGED_BY => 'larakube',
                    Labels::TOOL => $spec->slug,
                    Labels::INSTANCE => $instance,
                ],
            );

            $ok = $result->ok;
            if ($ok) {
                Process::run("{$kubectl} rollout restart deployment/{$spec->resourceStem($instance)} -n {$ns}");
            }
        });

        if (! $ok) {
            $this->laraKubeError('Failed to write Synapse\'s Meet Secret.');
        }

        return $ok;
    }

    protected function resolveMeetContext(string $env): ?string
    {
        $context = (string) $this->option('context') ?: null;
        if ($context !== null) {
            return $context;
        }

        $config = $this->loadProjectConfigIfAny();

        return $config && $env !== 'local' ? $this->environmentContextOrCurrent($config, $env) : null;
    }
}
