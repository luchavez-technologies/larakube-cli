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
use App\Traits\RunsKubectlSteps;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Throwable;

/**
 * Runs one command inside an installed app for LaraKube Cloud: in a running pod of the part asked
 * for (the web app unless told otherwise), from the image's working directory. The command's output goes to the Job's log as
 * it arrives, credentials masked, and the result says how it ended.
 */
class CloudAppsRunCommand extends Command
{
    use EmitsJsonOutput, FindsAppDeployments, InstallsForLaraKubeCloud, LaraKubeOutput, RunsKubectlSteps;

    /** The parts a command can run in. The web app is the app's first Deployment; the others carry their role in their name. */
    public const PARTS = ['web', 'worker', 'scheduler'];

    private const MAX_LENGTH = 2000;

    protected $signature = 'cloud:apps:run
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--domain= : The app\'s host}
        {--guest= : Guest team token when the app is in an isolated guest namespace}
        {--command-file= : A JSON file with the command to run, as {"command": "php artisan migrate --force"}}
        {--part=web : Where it runs: web, worker or scheduler}
        {--timeout=1800 : Seconds the command may run}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Run one command inside an installed app for LaraKube Cloud with a short-lived kubeconfig';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $result = ['success' => false, 'host' => null, 'part' => null, 'exit_code' => null, 'error' => null];

        try {
            $domain = $this->validatedCloudDomain((string) $this->option('domain'));
            $result['host'] = $domain;
            $command = $this->commandToRun();
            $timeout = max(10, min(3600, (int) $this->option('timeout')));
            $wanted = trim((string) $this->option('part')) ?: 'web';
            if (! in_array($wanted, self::PARTS, true)) {
                throw new InvalidArgumentException('--part is one of: '.implode(', ', self::PARTS).'.');
            }

            $guestRaw = trim((string) ($this->option('guest') ?: ''));
            $guest = $guestRaw !== '' ? GuestSpace::validateToken($guestRaw) : '';

            $cluster = Kubectl::forContext($this->useKubeconfig((string) $this->option('kubeconfig')));
            $row = $this->pickPausableToolRow(ToolRegistry::on($cluster), $domain);
            if ($row === null) {
                throw new RuntimeException("No app is registered at {$domain}.");
            }

            ['namespace' => $namespace, 'deployments' => $deployments] = $this->resolveToolTarget($cluster, $row, $guest, stopping: false);
            $part = $this->runningPart($cluster, $namespace, $deployments, $wanted);
            $result['part'] = $part;

            $log = new MaskedLogOutput($this->output);
            $log->writeln("$ {$command}");
            $ran = $cluster->execStreaming($namespace, "deploy/{$part}", ['sh', '-c', $command], fn (string $chunk) => $log->write($chunk), $timeout);

            $result['exit_code'] = $ran->exitCode;
            $result['success'] = $ran->ok;
            $result['error'] = $ran->ok ? null : 'The command ended with exit code '.($ran->exitCode ?? 'unknown').'.';
        } catch (ProcessTimedOutException) {
            $result['error'] = 'The command was stopped: it ran longer than the time allowed.';
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        $result['success']
            ? $this->laraKubeInfo('✅ The command finished.')
            : $this->laraKubeError((string) $result['error']);

        if ($json) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }

    /**
     * The Deployment of one part of an app, or null when the app has no such part.
     *
     * @param  list<string>  $deployments  in the order the app created them, the web app first
     */
    public static function deploymentFor(array $deployments, string $part): ?string
    {
        if ($part === 'web') {
            return $deployments[0] ?? null;
        }

        return array_find(
            array_slice($deployments, 1),
            fn (string $deployment): bool => preg_match('/-'.preg_quote($part, '/').'(-|$)/', $deployment) === 1,
        );
    }

    /** The one-line command from the file LaraKube Cloud handed over. */
    private function commandToRun(): string
    {
        $path = trim((string) $this->option('command-file'));
        $payload = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $command = is_array($payload) ? trim((string) ($payload['command'] ?? '')) : '';

        if ($command === '') {
            throw new InvalidArgumentException('There is no command to run.');
        }
        if (strlen($command) > self::MAX_LENGTH || preg_match('/[\r\n\0]/', $command) === 1) {
            throw new InvalidArgumentException('A command is one line, up to '.self::MAX_LENGTH.' characters.');
        }

        return $command;
    }

    /**
     * The Deployment the command runs in. It never falls back to another part: a command meant
     * for one part must not run somewhere else unasked.
     *
     * @param  list<string>  $deployments
     */
    private function runningPart(Kubectl $cluster, string $namespace, array $deployments, string $part): string
    {
        $deployment = self::deploymentFor($deployments, $part);
        if ($deployment === null) {
            throw new RuntimeException("This app has no {$part} part.");
        }
        if (($this->liveReplicas($cluster, $namespace, $deployment) ?? 0) < 1) {
            throw new RuntimeException("The app's {$part} part is paused or not running. Resume the app, then run the command again.");
        }

        return $deployment;
    }
}
