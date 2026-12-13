<?php

namespace App\Commands\Meet;

use App\Enums\ClusterTool;
use App\Enums\SecretKind;
use App\Services\Kubectl;
use App\Traits\InteractsWithChat;
use App\Traits\InteractsWithClusterContext;
use App\Traits\InteractsWithMeet;
use App\Traits\InteractsWithToolRegistry;
use App\Traits\LaraKubeOutput;
use App\Traits\RequiresFlagsWhenNonInteractive;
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
 * the box, so wiring Matrix Chat points Synapse's MatrixRTC calling focus at
 * that bridge and restarts Synapse.
 */
class MeetWireCommand extends Command
{
    use InteractsWithChat, InteractsWithClusterContext, InteractsWithMeet, InteractsWithToolRegistry, LaraKubeOutput, RequiresFlagsWhenNonInteractive, ResolvesMeetWireTarget, ResolvesToolEnvironment, ResolvesToolHost, StreamsProcessOutput;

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
        $ns = ClusterTool::MATRIX->namespace();

        $sfu = $this->installedSfu($kubectl);
        if ($sfu === null) {
            $this->laraKubeError('Meet (LiveKit SFU) is not installed on this cluster. Install LiveKit from LaraKube Cloud first.');

            return 1;
        }

        if ($this->resolveMeetWireTarget($kubectl, 'wire') === null) {
            return 1;
        }

        $jwtUrl = $this->sfuJwtUrl($sfu);

        if (! $this->wireSynapseCalling($kubectl, $ns, $jwtUrl)) {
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
     * Rewrite Synapse's calling block in place and restart it. The Meet Secret
     * is what Chat re-renders read back on re-run.
     */
    protected function wireSynapseCalling(string $kubectl, string $ns, string $jwtUrl): bool
    {
        $chat = $this->chatNames($kubectl);
        if ($chat === null) {
            $this->laraKubeError('Chat is not installed, so there is no Synapse to point at the Meet bridge.');

            return false;
        }

        $ok = true;

        $this->withSpin('Pointing Synapse at the Meet bridge...', function () use ($kubectl, $ns, $jwtUrl, $chat, &$ok): void {
            Kubectl::fromPrefix($kubectl)->putSecret($ns, $chat->name('meet', 'synapse'), ['jwt-url' => $jwtUrl], $chat->labels());

            $raw = Process::run(
                "{$kubectl} get secret {$chat->secret(SecretKind::CONFIG)} -n {$ns} -o jsonpath=".escapeshellarg('{.data.homeserver\.yaml}'),
            )->output();

            if (trim($raw) === '') {
                $ok = false;

                return;
            }

            $masPublicIssuer = $this->readChatWiredMas($kubectl, $ns)['public_issuer'] ?? null;
            $homeserver = $this->renderSynapseCalling((string) base64_decode(trim($raw)), $jwtUrl, $masPublicIssuer ?: null);

            $result = Kubectl::fromPrefix($kubectl)->putSecret(
                $ns,
                $chat->secret(SecretKind::CONFIG),
                ['homeserver.yaml' => $homeserver],
                $chat->labels(),
            );

            $ok = $result->ok;
            if ($ok) {
                Process::run("{$kubectl} rollout restart deployment/{$chat->deployment()} -n {$ns}");
            }
        });

        if (! $ok) {
            $this->laraKubeError('Failed to update Synapse — its config Secret could not be read or written.');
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
