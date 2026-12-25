<?php

namespace App\Commands\Cloud;

use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use App\Support\Console\MaskedLogOutput;
use App\Traits\EmitsJsonOutput;
use App\Traits\FindsAppDeployments;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use App\Traits\PicksAppPart;
use App\Traits\RunsKubectlSteps;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Throwable;

/**
 * Reads what one part of an installed app last printed, for LaraKube Cloud: the newest lines of its
 * output, set-up steps such as database migrations included, or of the run before its last restart. The lines go to the Job's log,
 * credentials masked. Unlike running a command, this works on a part that keeps crashing, which is
 * when it is needed most.
 */
class CloudAppsLogsCommand extends Command
{
    use EmitsJsonOutput, FindsAppDeployments, InstallsForLaraKubeCloud, LaraKubeOutput, PicksAppPart, RunsKubectlSteps;

    private const int MAX_LINES = 2000;

    protected $signature = 'cloud:apps:logs
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--domain= : The app\'s host}
        {--guest= : Guest team token when the app is in an isolated guest namespace}
        {--part=web : Which part to read: web, worker or scheduler}
        {--lines=300 : How many of the newest lines to read}
        {--previous : Read the run before the part last restarted}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Read the newest log lines of an installed app for LaraKube Cloud with a short-lived kubeconfig';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $result = ['success' => false, 'host' => null, 'part' => null, 'lines' => 0, 'error' => null];

        try {
            $domain = $this->validatedCloudDomain((string) $this->option('domain'));
            $result['host'] = $domain;
            $wanted = trim((string) $this->option('part')) ?: 'web';
            if (! in_array($wanted, self::PARTS, true)) {
                throw new InvalidArgumentException('--part is one of: '.implode(', ', self::PARTS).'.');
            }
            $lines = max(1, min(self::MAX_LINES, (int) $this->option('lines')));
            $previous = (bool) $this->option('previous');

            $guestRaw = trim((string) ($this->option('guest') ?: ''));
            $guest = $guestRaw !== '' ? GuestSpace::validateToken($guestRaw) : '';

            $cluster = Kubectl::forContext($this->useKubeconfig((string) $this->option('kubeconfig')));
            $row = $this->pickPausableToolRow(ToolRegistry::on($cluster), $domain);
            if ($row === null) {
                throw new RuntimeException("No app is registered at {$domain}.");
            }

            ['namespace' => $namespace, 'deployments' => $deployments] = $this->resolveToolTarget($cluster, $row, $guest, stopping: false);
            $part = self::deploymentFor($deployments, $wanted);
            if ($part === null) {
                throw new RuntimeException("This app has no {$wanted} part.");
            }
            $result['part'] = $part;

            $read = $cluster->raw(['logs', '-n', $namespace, "deploy/{$part}", "--tail={$lines}", '--timestamps', ...($previous ? ['--previous'] : ['--all-containers'])], timeoutSeconds: 60);
            if (! $read->ok) {
                throw new RuntimeException($this->whyNot($read->error, $wanted, $previous));
            }

            $text = rtrim($read->output);
            $result['lines'] = $text === '' ? 0 : substr_count($text, "\n") + 1;
            (new MaskedLogOutput($this->output))->writeln($text === '' ? 'Nothing has been printed yet.' : $text);
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        $result['success']
            ? $this->laraKubeInfo("✅ Read {$result['lines']} lines.")
            : $this->laraKubeError((string) $result['error']);

        if ($json) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }

    /** What the server said, in words for the person reading their app's logs. */
    private function whyNot(string $error, string $part, bool $previous): string
    {
        return match (true) {
            $previous && str_contains($error, 'previous terminated container') => "The app's {$part} part hasn't restarted, so there is no earlier run to read.",
            str_contains($error, 'ContainerCreating') || str_contains($error, 'PodInitializing') || str_contains($error, 'is waiting to start') => "The app's {$part} part is still starting. Try again in a minute.",
            str_contains($error, 'no pods') || str_contains($error, 'timed out waiting') => "The app's {$part} part is paused or has nothing running, so there is nothing to read.",
            default => trim($error) !== '' ? trim($error) : 'The server did not return the logs.',
        };
    }
}
