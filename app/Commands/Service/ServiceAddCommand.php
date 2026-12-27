<?php

namespace App\Commands\Service;

use App\Data\ExtraService;
use App\Traits\EmitsJsonOutput;
use App\Traits\InteractsWithProjectConfig;
use App\Traits\LaraKubeOutput;
use App\Traits\RequiresFlagsWhenNonInteractive;
use InvalidArgumentException;

use function Laravel\Prompts\text;

use LaravelZero\Framework\Commands\Command;

/**
 * Declares an extra always-on service for the project (ADR 0066). Run again with the same name to
 * change it: flags that are given replace what was set, the rest stay.
 */
class ServiceAddCommand extends Command
{
    use EmitsJsonOutput, InteractsWithProjectConfig, LaraKubeOutput, RequiresFlagsWhenNonInteractive;

    protected $signature = 'service:add
        {name : A short name, like bridge. It names the workload and starts its address}
        {--image= : The image to run, with its tag}
        {--port= : The port the image listens on}
        {--public : Give it an address of its own in every environment}
        {--private : Take its address away again}
        {--health= : A path that answers 200 when it is ready, like /healthz}
        {--set=* : A setting, as NAME=value. The words host, namespace and service_host in curly braces are filled in for each environment}
        {--secret=* : A secret, as NAME=KEY: the variable NAME gets the value of KEY in the app\'s own secrets}
        {--unset=* : A setting or secret to take away, by NAME}
        {--service-account= : Run as this Kubernetes account, which must already exist. Pass none to stop}
        {--replicas= : How many copies run on a cloud environment}
        {--memory= : The most memory one copy may use, like 128Mi}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'Run an extra always-on service beside the app, from an image that is already built';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        $json ? $this->enableJsonMode() : $this->renderHeader();

        if (! $this->isLaraKubeProject(! $json)) {
            return $this->refuse('This folder is not a LaraKube project.');
        }

        $projectPath = (string) getcwd();
        $config = $this->getProjectConfigObject($projectPath);
        $name = (string) $this->argument('name');
        $current = $config->getService($name)?->toArray() ?? [];
        $known = $current !== [];

        if ($this->option('public') && $this->option('private')) {
            return $this->refuse('Pass --public or --private, not both.');
        }

        $env = (array) ($current['env'] ?? []);
        $secrets = (array) ($current['secrets'] ?? []);
        foreach ([['set', &$env], ['secret', &$secrets]] as [$flag, &$into]) {
            foreach ((array) $this->option($flag) as $pair) {
                if (! is_string($pair) || ! str_contains($pair, '=')) {
                    return $this->refuse("--{$flag} takes NAME=value, and '{$pair}' has no equals sign.");
                }
                [$key, $value] = explode('=', $pair, 2);
                unset($env[$key], $secrets[$key]);
                $into[$key] = $value;
            }
        }
        unset($into);
        foreach ((array) $this->option('unset') as $key) {
            unset($env[$key], $secrets[$key]);
        }

        $account = $this->option('service-account');

        try {
            $service = ExtraService::fromArray([
                'name' => $name,
                'image' => $known && ! $this->option('image') ? $current['image'] : $this->flagOrPrompt('image', fn () => text(label: 'Which image should it run?', placeholder: 'ghcr.io/example/bridge:1.2.0', required: true), 'the image the service runs', 'ghcr.io/example/bridge:1.2.0'),
                'port' => (int) ($known && ! $this->option('port') ? $current['port'] : $this->flagOrPrompt('port', fn () => text(label: 'Which port does the image listen on?', placeholder: '8080', required: true), 'the port the image listens on', '8080')),
                'public' => $this->option('public') ? true : ($this->option('private') ? false : ($current['public'] ?? false)),
                'healthPath' => $this->option('health') ?? ($current['healthPath'] ?? null),
                'env' => $env,
                'secrets' => $secrets,
                'serviceAccount' => $account === null ? ($current['serviceAccount'] ?? null) : ($account === 'none' ? null : $account),
                'replicas' => (int) ($this->option('replicas') ?? ($current['replicas'] ?? 1)),
                'memory' => (string) ($this->option('memory') ?? ($current['memory'] ?? '128Mi')),
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->refuse($e->getMessage());
        }

        $changed = $service->toArray() !== $current;
        if ($changed) {
            $config->setService($service);
            $this->saveProjectConfig($projectPath, $config);
        }

        $hosts = [];
        foreach ($config->getEnvironments() as $environment) {
            $hosts[$environment] = $service->host($config, $environment);
        }

        if ($json) {
            $this->jsonOutput(['success' => true, 'changed' => $changed, 'created' => ! $known, 'service' => $service->toArray(), 'hosts' => $hosts]);

            return 0;
        }

        $this->laraKubeInfo(match (true) {
            ! $changed => "Service '{$name}' is already set up this way. Nothing changed.",
            $known => "Service '{$name}' updated.",
            default => "Service '{$name}' added.",
        });
        foreach (array_filter($hosts) as $environment => $host) {
            $this->laraKubeLine("  {$environment}: https://{$host}");
        }
        if ($service->secrets !== []) {
            $this->laraKubeLine('  It reads '.implode(', ', array_unique(array_values($service->secrets))).' from the app\'s own secrets in each environment. Set them there before it starts.');
        }
        if ($changed) {
            $this->laraKubeLine('  Run `larakube up` to start it here, and `larakube cloud:deploy <environment>` to start it on a server.');
        }

        return 0;
    }

    private function refuse(string $message): int
    {
        if ($this->option('json')) {
            $this->jsonOutput(['success' => false, 'error' => $message]);
        } else {
            $this->laraKubeError($message);
        }

        return 1;
    }
}
