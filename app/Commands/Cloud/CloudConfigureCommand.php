<?php

namespace App\Commands\Cloud;

use App\Traits\ConfiguresCloudEnvironment;
use App\Traits\GeneratesProjectInfrastructure;
use App\Traits\InteractsWithEnvironments;
use App\Traits\InteractsWithGlobalConfig;
use App\Traits\InteractsWithProjectConfig;
use App\Traits\InteractsWithScopedRbac;
use App\Traits\LaraKubeOutput;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;

class CloudConfigureCommand extends Command
{
    use ConfiguresCloudEnvironment, GeneratesProjectInfrastructure, InteractsWithEnvironments, InteractsWithGlobalConfig, InteractsWithProjectConfig, InteractsWithScopedRbac, LaraKubeOutput;

    /**
     * The name and signature of the console command. The bare command runs the
     * full guided setup (deploy target + hosts → optional Commons → CI).
     * `--only` re-runs a single step instead — replaces the old
     * `cloud:configure:registry` / `:gha` / `:gitlab` sub-commands. The old
     * `:base`'s host half is `--only=hosts` (now covering every client-facing
     * host, not just web); its deploy-target half is `--only=target` —
     * deliberately narrower than the bare command, which ALSO chains
     * maybeJoinCommons()/configureCi() afterward: those can fail for reasons
     * that have nothing to do with the deploy target (no git remote, gh/tea
     * not logged in), which would wrongly report a REBIND as failed even
     * though it already saved. Automated callers (Desktop, cloud:migrate)
     * use --only=target for exactly this reason.
     */
    protected $signature = 'cloud:configure
        {environment? : The environment to configure}
        {--only= : Re-run just one step instead of the full guided flow: target|registry|ci|hosts|plex}
        {--rotate : Revoke the current deploy token/secrets and mint fresh ones, asking for the registry login again (use after a leak) — only with --only=ci}
        {--context= : Kube-context (or larakube-<ip> for a VPS) to bind the environment\'s deploy target to, non-interactively}
        {--rebind : Overwrite an already-configured deploy target non-interactively — required when --context= names a DIFFERENT target than what is already saved}
        {--ssh-key= : Path to the SSH private key, when --context= resolves to a VPS (skips the prompt)}
        {--ingress= : Ingress controller slug for the environment (skips the prompt)}
        {--managed= : Comma-separated externally-managed services; pass an empty value for none (skips the prompt)}
        {--plex= : Comma-separated services to share via Plex Commons; pass an empty value for none (skips the prompt)}
        {--web-host= : The environment\'s primary web host, e.g. app.example.com (skips the prompt)}
        {--web-hosts= : Comma-separated additional web hostnames; pass an empty value to clear (skips the prompt)}
        {--host=* : A client-facing service\'s own host as service=hostname, e.g. reverb=ws.example.com; repeatable (skips the prompt)}
        {--registry-provider= : Legacy alias for the --registry option}
        {--registry= : Container registry provider: ghcr|dockerhub|gitlab|forgejo|gar (skips the prompt)}
        {--platform= : CI/CD platform: github|gitlab|forgejo (auto-detected from the git remote)}
        {--image= : Registry image repository path, owner/repo (skips the prompt)}
        {--branch= : Git branch that triggers the CI deployment (skips the prompt)}
        {--strict : Also fail security gates on HIGH severity (not just CRITICAL)}
        {--skip-audit : Generate the lean pipeline without security audit steps}
        {--with-tests : Include the PHPUnit/Pest suite in the audit phase}
        {--no-gitleaks : Drop only the secret scan, keeping every other gate}
        {--no-semgrep : Drop only the SAST gate, keeping every other gate}
        {--no-dependency-audit : Drop only the Composer/NPM advisory audit}
        {--no-trivy : Drop only the Trivy filesystem and image scans}';

    /**
     * The console command description.
     */
    protected $description = 'Guided cloud setup for an environment — server/context, web host, optional Commons, and CI';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->renderHeader();

        if (! $this->isLaraKubeProject()) {
            return 1;
        }

        $environment = $this->argument('environment');
        $only = $this->option('only');

        try {
            return match ($only) {
                null => $this->configureAll($environment),
                'target' => $this->configureBase($environment),
                'registry' => $this->configureRegistry($environment),
                'ci' => $this->configureCi($environment, (bool) $this->option('rotate')),
                'hosts' => $this->configureHosts($environment),
                'plex' => $this->configurePlex($environment),
                default => $this->unsupportedOnlyValue($only),
            };
        } catch (InvalidArgumentException $e) {
            // Invalid or missing non-interactive flag values surface here
            // (see GathersEnvironmentData) — one boundary instead of exit
            // codes threaded through every value-returning trait method.
            $this->laraKubeError($e->getMessage());

            return 1;
        }
    }

    private function unsupportedOnlyValue(string $only): int
    {
        $this->laraKubeError("Unknown --only value '{$only}'. Use one of: target, registry, ci, hosts, plex.");

        return 1;
    }
}
