<?php

namespace App\Commands;

use App\Traits\EmitsJsonOutput;
use App\Traits\InteractsWithEnvironments;
use App\Traits\InteractsWithProjectConfig;
use App\Traits\LaraKubeOutput;
use App\Traits\ResolvesEnvironmentContext;
use Illuminate\Support\Facades\Process;

use function Laravel\Prompts\select;

use LaravelZero\Framework\Commands\Command;

/**
 * A rolling restart of a project's own workloads, so they start again with the environment's
 * current settings and secrets. Databases and caches running next to the app are left alone.
 */
class RestartCommand extends Command
{
    use EmitsJsonOutput, InteractsWithEnvironments, InteractsWithProjectConfig, LaraKubeOutput, ResolvesEnvironmentContext;

    private const int ROLLOUT_TIMEOUT_SECONDS = 300;

    protected $signature = 'restart
        {environment? : The environment whose app pods to restart}
        {--json : Emit machine-readable JSON output}';

    protected $description = "Restart a project's app pods (web, Horizon, Reverb, queues, SSR) one by one, without downtime where the app allows it";

    public function handle(): int
    {
        if (! $this->isLaraKubeProject()) {
            return 1;
        }

        $config = $this->getProjectConfigObject((string) getcwd());
        $environments = $config->getEnvironments();
        $environment = $this->argument('environment');

        if (! is_string($environment) || $environment === '') {
            if (! $this->input->isInteractive() || $this->option('json')) {
                return $this->failWith('Say which environment to restart, e.g. `larakube restart production`.');
            }

            $environment = (string) select(label: 'Which environment should be restarted?', options: $environments);
        }

        if (! in_array($environment, $environments, true)) {
            return $this->failWith("Environment '{$environment}' isn't in this project's blueprint.");
        }

        if (! $this->option('json')) {
            $this->renderHeader();
        }

        $kubectl = $this->environmentKubectl($config, $environment);
        $namespace = $this->getNamespace($environment);
        // Only PHP projects have a server variation; every other framework names its own Deployment.
        $web = $config->getServerVariation()?->getPodName($config)
            ?? $config->framework?->workloadName((string) $config->getName())
            ?? 'web';

        $this->laraKubeStep("Finding the app's pods in {$namespace}");
        $listed = Process::timeout(60)->run("{$kubectl} get deployments -n ".escapeshellarg($namespace).' -o json');

        if (! $listed->successful()) {
            return $this->failWith('Could not list the Deployments in '.$namespace.': '.trim($listed->errorOutput() ?: $listed->output()));
        }

        $deployments = self::appDeployments((array) json_decode($listed->output(), true), $web);

        if ($deployments === []) {
            return $this->failWith("No app Deployment ('{$web}') found in {$namespace}. Has this environment been deployed?");
        }

        $restarted = [];

        foreach ($deployments as $deployment) {
            $this->laraKubeStep("Restarting {$deployment}");
            $restart = Process::timeout(60)->run("{$kubectl} rollout restart deployment/".escapeshellarg($deployment).' -n '.escapeshellarg($namespace));

            if (! $restart->successful()) {
                return $this->failWith("Could not restart {$deployment}: ".trim($restart->errorOutput() ?: $restart->output()), $restarted);
            }

            $status = Process::timeout(self::ROLLOUT_TIMEOUT_SECONDS + 10)->run("{$kubectl} rollout status deployment/".escapeshellarg($deployment).' -n '.escapeshellarg($namespace).' --timeout='.self::ROLLOUT_TIMEOUT_SECONDS.'s');

            if (! $status->successful()) {
                return $this->failWith("{$deployment} restarted but never became ready. Check its pods in Logs, or `kubectl get pods -n {$namespace}`.", $restarted);
            }

            $restarted[] = $deployment;
            $this->laraKubeLine("  ✓ {$deployment} is running again");
        }

        if ($this->option('json')) {
            $this->jsonOutput(['success' => true, 'environment' => $environment, 'restarted' => $restarted]);
        } else {
            $this->laraKubeInfo('✅ Restarted '.implode(', ', $restarted)." in {$environment}.");
        }

        return 0;
    }

    /**
     * The Deployments that run the same image as the web Deployment, web first. Databases, caches and
     * anything else in the namespace run other images and are skipped, as are preview copies.
     *
     * @param  array<string, mixed>  $list  `kubectl get deployments -o json`
     * @return list<string>
     */
    public static function appDeployments(array $list, string $web): array
    {
        $images = [];

        foreach ((array) ($list['items'] ?? []) as $item) {
            $name = (string) ($item['metadata']['name'] ?? '');
            $labels = (array) ($item['metadata']['labels'] ?? []);

            if ($name === '' || ($labels['luchtech.dev/preview'] ?? null) === 'true') {
                continue;
            }

            $containers = (array) ($item['spec']['template']['spec']['containers'] ?? []);
            $images[$name] = array_map(fn (array $container): string => self::repository((string) ($container['image'] ?? '')), $containers);
        }

        $webImage = $images[$web][0] ?? null;

        if ($webImage === null || $webImage === '') {
            return [];
        }

        $app = array_keys(array_filter($images, fn (array $repositories): bool => in_array($webImage, $repositories, true)));
        usort($app, fn (string $a, string $b): int => ($b === $web) <=> ($a === $web) ?: strcmp($a, $b));

        return $app;
    }

    /** An image reference without its tag or digest: `registry/app:abc` and `registry/app@sha256:…` match. */
    private static function repository(string $image): string
    {
        $image = explode('@', $image)[0];
        $slash = strrpos($image, '/');
        $colon = strrpos($image, ':');

        return $colon !== false && ($slash === false || $colon > $slash) ? substr($image, 0, $colon) : $image;
    }

    /** @param  list<string>  $restarted */
    private function failWith(string $message, array $restarted = []): int
    {
        if ($this->option('json')) {
            $this->jsonOutput(['success' => false, 'error' => $message, 'restarted' => $restarted]);
        } else {
            $this->laraKubeError($message);
        }

        return 1;
    }
}
