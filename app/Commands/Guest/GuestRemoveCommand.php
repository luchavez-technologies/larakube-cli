<?php

namespace App\Commands\Guest;

use App\Enums\ClusterTool;
use App\Exceptions\MissingFlagException;
use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Traits\ConfirmsDestructiveAction;
use App\Traits\DeploysClusterTool;
use App\Traits\EmitsJsonOutput;
use App\Traits\LaraKubeOutput;
use App\Traits\RequiresFlagsWhenNonInteractive;
use Illuminate\Support\Facades\Artisan;
use LaravelZero\Framework\Commands\Command;

/**
 * Removes an isolated guest team namespace (`larakube-guest-<token>`) and every Plex Commons
 * tenant owned by apps registered inside it.
 */
class GuestRemoveCommand extends Command
{
    use ConfirmsDestructiveAction, DeploysClusterTool, EmitsJsonOutput, LaraKubeOutput, RequiresFlagsWhenNonInteractive;

    protected $signature = 'guest:remove
        {token : Guest team token}
        {--environment=local : Cloud environment whose cluster hosts the guest}
        {--context= : Target a specific kube-context}
        {--force : Skip the confirmation prompt (required when non-interactive)}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Delete an isolated guest namespace and drop its Plex Commons tenants';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        } else {
            $this->renderHeader();
        }

        $env = (string) ($this->option('environment') ?: 'local');
        $token = GuestSpace::validateToken((string) $this->argument('token'));
        $namespace = GuestSpace::namespace($token);
        $context = $this->resolveToolContext($env, (string) ($this->option('context') ?: '') ?: null);
        $cluster = Kubectl::forContext($context);

        if (! $this->option('force')) {
            if ($this->cannotPrompt()) {
                throw new MissingFlagException(
                    'force',
                    'confirm removing the guest namespace and destroying all of its data',
                    "larakube guest:remove {$token} --environment={$env} --force",
                );
            }

            if (! $this->confirmDestructive([
                "Guest namespace {$namespace} will be REMOVED from '{$env}'.",
                'All workloads, PVCs, Secrets, and Plex Commons tenants for this guest will be permanently destroyed.',
            ])) {
                return 0;
            }
        }

        $guestSpace = app(GuestSpace::class);
        $ok = $guestSpace->remove($cluster, $token, function (array $entries) use ($env, $context, $token): bool {
            $allOk = true;

            foreach ($entries as $entry) {
                $tool = ClusterTool::tryFrom((string) ($entry['tool'] ?? ''));
                if ($tool === null) {
                    continue;
                }

                $host = (string) ($entry['host'] ?? '');
                $arguments = [
                    'environment' => $env,
                    '--purge' => true,
                    '--force' => true,
                    '--no-interaction' => true,
                    '--guest' => $token,
                ];
                if ($context !== null && $context !== '') {
                    $arguments['--context'] = $context;
                }
                if ($host !== '' && $tool->hasInstanceAwareRemoval()) {
                    $arguments['--domain'] = $host;
                }

                $exit = Artisan::call($tool->removeCommand(), $arguments, $this->output);
                $allOk = $exit === 0 && $allOk;
            }

            return $allOk;
        });

        $payload = [
            'success' => $ok,
            'token' => $token,
            'namespace' => $namespace,
        ];

        $ok
            ? $this->laraKubeInfo("✅ Removed guest namespace {$namespace} and all of its Plex Commons tenants.")
            : $this->laraKubeError("Failed to completely remove guest namespace {$namespace}.");

        if ($json) {
            $this->jsonOutput($payload);
        }

        return $ok ? 0 : 1;
    }
}
