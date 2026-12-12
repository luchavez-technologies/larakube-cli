<?php

use App\Data\ConfigData;
use App\Data\EnvironmentData;
use App\Traits\InteractsWithGitForge;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeToolRegistry;

function gitReader(): object
{
    return new class
    {
        use InteractsWithGitForge;

        public function access(string $env, ?ConfigData $config, ?string $context = null): ?array
        {
            return $this->gitAccess($env, $config, $context);
        }

        public function runPullSecret(string $context, string $namespace, string $environment = 'production'): void
        {
            $this->ensureForgejoPullSecret($context, $namespace, $environment);
        }

        // Mock getProjectConfigObject
        protected function getProjectConfigObject(string $path): ConfigData
        {
            $config = ConfigData::from(['name' => 'demo']);
            $config->environments['production'] = EnvironmentData::from([
                'registry' => ['provider' => 'forgejo', 'image' => 'acme/demo', 'host' => 'git.example.com'],
            ]);

            return $config;
        }

        protected function laraKubeWarn(string $message): void {}

        // Mock environmentContextName
        protected function environmentContextName(string $ns): string
        {
            return 'production';
        }
    };
}

test('gitAccess is null when no installed app provides a git forge', function (): void {
    FakeToolRegistry::install([['tool' => 'windmill', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com']]);
    Process::fake(['*' => '']);

    expect(gitReader()->access('production', null))->toBeNull();
});

test('gitAccess names the installed forge and its host', function (): void {
    providesInstallForge();
    Process::fake(['*get configmap/forge-app-spec-git-example-com*' => providesSpecConfigMap(), '*' => '']);

    expect(gitReader()->access('production', null))->toBe(['host' => 'git.example.com', 'label' => 'Forge']);
});

test('ensureForgejoPullSecret copies the registry login of the app at the registry host', function (): void {
    providesInstallForge();
    $kubectl = 'KUBECONFIG='.escapeshellarg(home_path('.kube/config')).' kubectl';
    $create = "{$kubectl} create secret docker-registry forgejo-login -n 'demo-production' --docker-server='git.example.com' --docker-username='larakube-registry' --docker-password='tok123' --docker-email=admin@larakube.local";

    Process::fake([
        '*get configmap/forge-app-spec-git-example-com*' => providesSpecConfigMap(),
        '*get secret forge-credentials-git-example-com -n larakube-shared*registry-password*' => base64_encode('tok123'),
        "{$kubectl} delete secret forgejo-login -n 'demo-production' --ignore-not-found" => Process::result(output: 'deleted'),
        $create => Process::result(output: 'created'),
        '*' => '',
    ]);

    gitReader()->runPullSecret('', 'demo-production');

    Process::assertRan($create);
});

test('ensureForgejoPullSecret skips an environment whose registry has no host, touching nothing', function (): void {
    Process::fake();

    gitReader()->runPullSecret('', 'demo-staging', 'staging');

    Process::assertNothingRan();
});
