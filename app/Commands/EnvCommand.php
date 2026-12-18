<?php

namespace App\Commands;

use App\Data\ConfigData;
use App\Traits\GathersEnvironmentData;
use App\Traits\GeneratesProjectInfrastructure;
use App\Traits\InteractsWithProjectConfig;
use App\Traits\LaraKubeOutput;
use App\Traits\PromptsForHosts;
use App\Traits\ResolvesEnvironmentContext;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\text;

use LaravelZero\Framework\Commands\Command;

class EnvCommand extends Command
{
    use GathersEnvironmentData, GeneratesProjectInfrastructure, InteractsWithProjectConfig, LaraKubeOutput, PromptsForHosts, ResolvesEnvironmentContext;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'env {name? : The name of the new environment}
                            {--offline : Mark this environment for air-gapped / offline distribution}
                            {--context= : The kube-context of the server this environment deploys to, e.g. larakube-203.0.113.21 (skips the prompt)}
                            {--web-host= : The environment\'s web host, e.g. app.example.com (skips the prompt)}
                            {--ingress= : Ingress controller slug (skips the prompt)}
                            {--managed= : Comma-separated externally-managed services; pass an empty value for none (skips the prompt)}
                            {--plex= : Comma-separated services to share via Plex Commons; pass an empty value for none (skips the prompt)}
                            {--web-hosts= : Comma-separated additional web hostnames; pass an empty value for none (skips the prompt)}
                            {--host=* : A client-facing service\'s own host as service=hostname, e.g. reverb=ws.example.com; repeatable (skips the prompt)}
                            {--ssh-key= : Path to SSH private key for remote VPS deployment (skips the prompt)}
                            {--ssh-user= : SSH username for remote VPS deployment (skips the prompt)}
                            {--ssh-port= : SSH port for remote VPS deployment (skips the prompt)}
                            {--edit : Re-run the ingress/managed-services/hosts wizard on an existing environment, prefilled with its current settings}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create a new Kubernetes environment overlay';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->renderHeader();

        if (! $this->isLaraKubeProject()) {
            return 1;
        }

        $projectPath = getcwd();
        $config = $this->getProjectConfigObject($projectPath);

        $envName = $this->argument('name') ?? text(
            label: 'What is the name of the new environment?',
            placeholder: 'staging',
            required: true,
            validate: ConfigData::reservedEnvironmentName(...),
        );

        // 2. Keep .env.* out of version control.
        $gitignorePath = $projectPath.'/.gitignore';
        if (file_exists($gitignorePath)) {
            $gitignore = file_get_contents($gitignorePath);
            if (! str_contains($gitignore, '.env.*')) {
                file_put_contents($gitignorePath, $gitignore."\n.env.*\n");
                $this->laraKubeInfo('Updated .gitignore to exclude .env.* files');
            }
        }

        // 3. Update Project DNA — gather per-env settings if this is a fresh env,
        // or re-gather (prefilled with current values) if --edit was passed for
        // review/editing an existing one. Assigns individual fields rather than
        // replacing the whole EnvironmentData object, so untouched settings this
        // wizard doesn't cover (cloud target, resources, tunnel, …) survive intact.
        if (! $config->hasEnvironment($envName)) {
            $this->laraKubeInfo("Creating environment '{$envName}'...");
            $envData = $this->gatherEnvironmentData($config, $envName);
            if ($this->option('offline')) {
                $envData->offline = true;
            }
            $config->addEnvironment($envName, $envData);

            // Ask which cluster this environment IS, here — at the moment it is
            // created — rather than two commands later in cloud:configure. The
            // target is already per-environment state (EnvironmentData.cloud),
            // so this is where it belongs, and it means every later command
            // (including cluster tools) has a recorded answer instead of
            // falling back to whatever kube-context happens to be current.
            if ($envName !== 'local') {
                $config = $this->promptCloudTarget($config, $envName, $projectPath);
            }
        } elseif ($this->option('edit')) {
            $this->laraKubeInfo("Editing environment '{$envName}'...");
            $fresh = $this->gatherEnvironmentData($config, $envName);
            $existing = $config->environments[$envName];
            $existing->ingress = $fresh->ingress;
            $existing->managed = $fresh->managed;
            if ($envName !== 'local' || $this->flag('plex') !== null) {
                $previousPlex = $existing->plex;
                $existing->plex = $fresh->plex;
                $removedFromPlex = array_values(array_diff($previousPlex, $existing->plex));
                if ($removedFromPlex !== []) {
                    $existing->managed = array_values(array_diff($existing->managed, $removedFromPlex));
                }
            }
            $existing->hosts = $fresh->hosts;
            $existing->additionalWebHosts = $fresh->additionalWebHosts;
            if ($fresh->registry !== null) {
                $existing->registry = $fresh->registry;
            }
        } else {
            $this->laraKubeInfo("Environment '{$envName}' already exists in DNA; keeping current settings. Pass --edit to review and update it.");
        }
        $this->saveProjectConfig($projectPath, $config);

        // Per-environment env file: app keys blank, this environment's own values and APP_KEY.
        if ($this->seedEnvironmentEnvFile($config, $envName)) {
            $this->laraKubeInfo(".env.{$envName} created — fill in your app's own keys (left blank) before deploying.");
        }

        // 4. Regenerate manifests from the blueprint. The architectural engine
        // is environment-aware, so this produces a complete overlays/{$envName}
        // reflecting THIS env's ingress, hosts, managed services, and feature
        // set — not a copy of production.
        $this->withSpin("Generating manifests for '{$envName}' (and refreshing all environments)...", function () use ($config) {
            $this->orchestrateProjectScaffolding($config, false, false);

            return true;
        });

        $this->laraKubeInfo("Environment '{$envName}' is now part of your project DNA.");
        $this->newLine();

        $isOffline = $config->environments[$envName]->offline ?? false;

        // 5. Offline environments don't need CI/CD — they deploy via bundles.
        //    For online environments, offer to set up the CI workflow (GitHub
        //    Actions or GitLab CI, auto-detected from the git remote).
        if (! $isOffline) {
            $configureCicd = confirm(
                label: "Set up the CI/CD deploy workflow for '{$envName}' now?",
                default: false,
                hint: 'Generates the deploy workflow (you pick its trigger branch) and uploads secrets.',
            );

            if ($configureCicd) {
                $this->call('cloud:configure', ['environment' => $envName, '--only' => 'ci']);

                return;
            }
        }

        $this->line('  <fg=gray>Next steps:</>');
        $this->line("  1. Preview the merged manifests:  <fg=yellow>larakube kustomize {$envName}</>");
        if ($isOffline) {
            $this->line("  2. Build the air-gapped bundle:   <fg=yellow>larakube bundle:build {$envName} --tar</>");
        } else {
            $this->line("  2. Set up CI/CD (per-env workflow + branch):  <fg=yellow>larakube cloud:configure {$envName} --only=ci</>");
            $this->line("  3. Or deploy manually:  <fg=yellow>larakube cloud:deploy {$envName}</>");
        }
    }
}
