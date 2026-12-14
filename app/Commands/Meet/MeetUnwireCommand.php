<?php

namespace App\Commands\Meet;

use App\Services\Kubectl;
use App\Traits\InteractsWithClusterContext;
use App\Traits\InteractsWithToolRegistry;
use App\Traits\LaraKubeOutput;
use App\Traits\RequiresFlagsWhenNonInteractive;
use App\Traits\ResolvesEnvironmentContext;
use App\Traits\ResolvesMeetWireTarget;
use App\Traits\ResolvesToolEnvironment;
use App\Traits\StreamsProcessOutput;
use Illuminate\Support\Facades\Process;
use LaravelZero\Framework\Commands\Command;

/**
 * Disconnect a consumer from the LiveKit SFU (Meet).
 */
class MeetUnwireCommand extends Command
{
    use InteractsWithClusterContext, InteractsWithToolRegistry, LaraKubeOutput, RequiresFlagsWhenNonInteractive, ResolvesEnvironmentContext, ResolvesMeetWireTarget, ResolvesToolEnvironment, StreamsProcessOutput;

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

        $chat = $this->resolveMeetWireTarget($kubectl, 'unwire');
        if ($chat === null) {
            return 1;
        }

        $spec = $chat->appSpec();
        if ($spec === null) {
            return 1;
        }

        $ns = $chat->namespace();
        $instance = $chat->instance();
        $meetSecret = $spec->tokenName('meet', $instance);
        $wired = Kubectl::fromPrefix($kubectl)->raw(['get', 'secret', $meetSecret, '-n', $ns])->ok;

        if (! $wired) {
            $this->laraKubeInfo('Team Chat is not wired to Meet — nothing to do.');

            return 0;
        }

        $this->withSpin('Removing the focus from Synapse...', function () use ($kubectl, $ns, $instance, $spec, $meetSecret): void {
            Process::run("{$kubectl} delete secret {$meetSecret} -n {$ns} --ignore-not-found");
            Process::run("{$kubectl} rollout restart deployment/{$spec->resourceStem($instance)} -n {$ns}");
        });

        $this->laraKubeNewLine();
        $this->laraKubeInfo('✅ Team Chat is disconnected from Meet.');
        $this->newLine();
        $this->line('  <fg=gray>Matrix video calling is now unavailable until you re-wire it.</>');
        $this->line("  <fg=gray>Re-connect:</> <fg=blue>larakube meet:wire {$env} --tool=matrix</>");
        $this->newLine();

        return 0;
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
