<?php

namespace App\Commands\Meet;

use App\Enums\ClusterTool;
use App\Enums\SecretKind;
use App\Services\Kubectl;
use App\Traits\InteractsWithChat;
use App\Traits\InteractsWithClusterContext;
use App\Traits\InteractsWithToolRegistry;
use App\Traits\LaraKubeOutput;
use App\Traits\RequiresFlagsWhenNonInteractive;
use App\Traits\ResolvesMeetWireTarget;
use App\Traits\ResolvesToolEnvironment;
use App\Traits\StreamsProcessOutput;
use Illuminate\Support\Facades\Process;
use LaravelZero\Framework\Commands\Command;
use Spatie\TemporaryDirectory\TemporaryDirectory;

/**
 * Disconnect a consumer from the LiveKit SFU (Meet).
 */
class MeetUnwireCommand extends Command
{
    use InteractsWithChat, InteractsWithClusterContext, InteractsWithToolRegistry, LaraKubeOutput, RequiresFlagsWhenNonInteractive, ResolvesMeetWireTarget, ResolvesToolEnvironment, StreamsProcessOutput;

    protected $signature = 'meet:unwire
        {environment=local : Environment whose Meet wiring to remove}
        {--tool= : The tool to disconnect from Meet (prompts when omitted)}
        {--domain= : The instance to target. Omit for the default instance}
        {--context= : Target a specific kube-context}
        {--force : Skip confirmation prompt}';

    protected $description = 'Disconnect a tool from the shared LiveKit SFU (Meet)';

    public function handle(): int
    {
        $this->renderHeader();

        $env = (string) $this->argument('environment');

        $context = $this->resolveMeetContext($env);
        $kubectl = Kubectl::forContext($context)->prefix();
        $ns = ClusterTool::MATRIX->namespace();

        if ($this->resolveMeetWireTarget($kubectl, 'unwire') === null) {
            return 1;
        }

        $chat = $this->chatNames($kubectl);
        $wired = $chat !== null && Kubectl::fromPrefix($kubectl)->raw(['get', 'secret', $chat->name('meet', 'synapse'), '-n', $ns])->ok;

        if (! $wired) {
            $this->laraKubeInfo('Team Chat is not wired to Meet — nothing to do.');

            return 0;
        }

        if ($this->isChatInstalled($kubectl, $ns) && ! $this->unwireSynapseCalling($kubectl, $ns)) {
            return 1;
        }

        $this->laraKubeNewLine();
        $this->laraKubeInfo('✅ Team Chat is disconnected from Meet.');
        $this->newLine();
        $this->line('  <fg=gray>Matrix video calling is now unavailable until you re-wire it.</>');
        $this->line("  <fg=gray>Re-connect:</> <fg=blue>larakube meet:wire {$env} --tool=matrix</>");
        $this->newLine();

        return 0;
    }

    /** Strip the calling block from homeserver.yaml, drop the Meet Secret, restart. */
    protected function unwireSynapseCalling(string $kubectl, string $ns): bool
    {
        $chat = $this->chatNames($kubectl);
        if ($chat === null) {
            return false;
        }

        $ok = true;

        $this->withSpin('Removing the focus from Synapse...', function () use ($kubectl, $ns, $chat, &$ok): void {
            $raw = Process::run(
                "{$kubectl} get secret {$chat->secret(SecretKind::CONFIG)} -n {$ns} -o jsonpath=".escapeshellarg('{.data.homeserver\.yaml}'),
            )->output();

            if (trim($raw) === '') {
                $ok = false;

                return;
            }

            $masPublicIssuer = $this->readChatWiredMas($kubectl, $ns)['public_issuer'] ?? null;
            $homeserver = $this->renderSynapseCalling((string) base64_decode(trim($raw)), null, $masPublicIssuer ?: null);

            $temporaryDirectory = (new TemporaryDirectory)->permission(0700)->deleteWhenDestroyed()->create();
            $tmp = $temporaryDirectory->path().'/homeserver.yaml';
            file_put_contents($tmp, $homeserver);
            $result = Process::run(
                "{$kubectl} create secret generic {$chat->secret(SecretKind::CONFIG)} -n {$ns} "
                ."--from-file=homeserver.yaml={$tmp} "
                ."--dry-run=client -o yaml | {$kubectl} apply -f -",
            );
            $temporaryDirectory->delete();

            $ok = $result->successful();
            if ($ok) {
                Process::run("{$kubectl} delete secret {$chat->name('meet', 'synapse')} -n {$ns} --ignore-not-found");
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
