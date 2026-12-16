<?php

use App\Data\CloudData;
use App\Data\ConfigData;
use App\Data\EnvironmentData;
use App\Data\GlobalConfigData;
use App\Data\StackData;
use App\Services\Kubectl;
use App\Traits\ConfiguresCloudEnvironment;
use App\Traits\GeneratesProjectInfrastructure;
use App\Traits\InteractsWithEnvironments;
use App\Traits\InteractsWithProjectConfig;
use App\Traits\LaraKubeOutput;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

function cloudConfigureForgejoRunner(string $gitRemote = ''): object
{
    return new class($gitRemote)
    {
        use ConfiguresCloudEnvironment, GeneratesProjectInfrastructure, InteractsWithEnvironments, InteractsWithProjectConfig, LaraKubeOutput;

        public function __construct(private string $gitRemote = '') {}

        public function detect(?ConfigData $config = null, ?string $environment = null): string
        {
            return $this->detectCiPlatform($config, $environment);
        }

        public function parse(string $remote): ?array
        {
            return $this->parseGitRemote($remote);
        }

        public function hasLogin(string $tea, string $host): bool
        {
            return $this->teaHasLogin($tea, $host);
        }

        public function setSecret(string $tea, string $name, string $value, string $slug, string $login): void
        {
            $this->setTeaSecret($tea, $name, $value, $slug, $login);
        }

        public function credentials(ConfigData $config, string $environment, string $host): ?array
        {
            return $this->forgejoRegistryCredentials($config, $environment, $host);
        }

        public function teaNames(string $tea, string $slug, string $login): ?array
        {
            return $this->teaSecretNames($tea, $slug, $login);
        }

        public function githubNames(string $gh, string $repoFlag): ?array
        {
            return $this->githubSecretNames($gh, $repoFlag);
        }

        public function holds(?callable $secretNames, array $names): bool
        {
            return $this->repositoryHoldsSecrets($secretNames, $names);
        }

        public function covers(Kubectl $kubectl, string $namespace, string $name, string $host): bool
        {
            return $this->pullSecretCovers($kubectl, $namespace, $name, $host);
        }

        public function info($string, $verbosity = null): void {}

        protected function gitRemoteUrl(): string
        {
            return $this->gitRemote;
        }
    };
}

test('a Forgejo remote is detected as forgejo, and GitHub and GitLab keep their own platforms', function (): void {
    expect(cloudConfigureForgejoRunner('git@git.example.com:acme/portal.git')->detect())->toBe('forgejo')
        ->and(cloudConfigureForgejoRunner('git@github.com:acme/portal.git')->detect())->toBe('github')
        ->and(cloudConfigureForgejoRunner('git@gitlab.com:acme/portal.git')->detect())->toBe('gitlab');
});

test('git remotes parse to a host and owner/repo for scp-like SSH, ssh:// with a port, and HTTPS', function (): void {
    $runner = cloudConfigureForgejoRunner();

    expect($runner->parse('git@git.example.com:acme/portal.git'))->toBe(['host' => 'git.example.com', 'slug' => 'acme/portal'])
        ->and($runner->parse('ssh://git@git.example.com:2222/acme/portal.git'))->toBe(['host' => 'git.example.com', 'slug' => 'acme/portal'])
        ->and($runner->parse('https://git.example.com/acme/portal.git'))->toBe(['host' => 'git.example.com', 'slug' => 'acme/portal'])
        ->and($runner->parse('https://github.com/Acme/Portal'))->toBe(['host' => 'github.com', 'slug' => 'Acme/Portal'])
        ->and($runner->parse('github:acme/portal.git'))->toBe(['host' => 'github', 'slug' => 'acme/portal'])
        ->and($runner->parse('not a remote'))->toBeNull();
});

test('per-environment ciPlatform and registry provider override remote detection', function (): void {
    $config = ConfigData::from([
        'name' => 'docs',
        'environments' => [
            'staging' => [
                'ciPlatform' => 'forgejo',
                'gitRemote' => 'forgejo',
            ],
            'production' => [
                'registry' => [
                    'provider' => 'forgejo',
                    'image' => 'luchaveztech/larakube-docs',
                    'host' => 'code.example.org',
                ],
            ],
        ],
    ]);

    $runner = cloudConfigureForgejoRunner('https://code.example.org/acme/portal.git');

    expect($runner->detect($config, 'staging'))->toBe('forgejo')
        ->and($runner->detect($config, 'production'))->toBe('forgejo')
        ->and(cloudConfigureForgejoRunner('ssh://git@git.luchtech.dev:2222/luchaveztech/larakube-docs.git')->detect())->toBe('forgejo');
});

test('a tea login is found by name or by URL host', function (): void {
    Process::fake(['tea logins list --output json' => json_encode([
        ['name' => 'work', 'url' => 'https://git.example.com'],
    ])]);

    expect(cloudConfigureForgejoRunner()->hasLogin('tea ', 'git.example.com'))->toBeTrue()
        ->and(cloudConfigureForgejoRunner()->hasLogin('tea ', 'git.other.test'))->toBeFalse();
});

test('Forgejo secrets are piped to tea on stdin, never placed in its arguments', function (): void {
    $piped = null;

    Process::fake(['*tea actions secrets create*' => function (PendingProcess $process) use (&$piped) {
        preg_match("/^cat '([^']+)'/", $process->command, $m);
        $piped = file_get_contents($m[1]);

        return Process::result(output: 'created');
    }]);

    cloudConfigureForgejoRunner()->setSecret('tea ', 'PRODUCTION_KUBECONFIG', 'super-secret', 'acme/portal', 'git.example.com');

    Process::assertRan(fn (PendingProcess $process) => str_contains($process->command, "| tea actions secrets create 'PRODUCTION_KUBECONFIG' --stdin --repo 'acme/portal' --login 'git.example.com'")
        && ! str_contains($process->command, 'super-secret'));
    expect($piped)->toBe('super-secret');
});

/** The tool registry of a cluster with the `forge` app at git.example.com. */
function cloudConfigureForgeRegistry(): string
{
    return base64_encode((string) json_encode([
        ['tool' => 'forge', 'instance' => 'git-example-com', 'host' => 'git.example.com', 'namespace' => 'larakube-shared', 'spec_configmap' => 'forge-app-spec-git-example-com'],
    ]));
}

test('CI registry credentials come from the app that provides the registry host', function (): void {
    $config = ConfigData::from(['name' => 'portal']);
    $config->environments['production'] = EnvironmentData::from([]);
    $config->environments['production']->cloud = new CloudData(context: 'prod-cluster');

    Process::fake([
        '*get secret larakube-tools-registry*' => cloudConfigureForgeRegistry(),
        '*get configmap/forge-app-spec-git-example-com*' => providesSpecConfigMap(),
        '*get secret forge-credentials-git-example-com -n larakube-shared*registry-password*' => base64_encode('tok-123'),
        '*' => '',
    ]);

    expect(cloudConfigureForgejoRunner()->credentials($config, 'production', 'git.example.com'))
        ->toBe(['username' => 'larakube-registry', 'token' => 'tok-123']);
});

test('a registry host no installed app provides yields no credentials', function (): void {
    $config = ConfigData::from(['name' => 'portal']);
    $config->environments['production'] = EnvironmentData::from([]);
    $config->environments['production']->cloud = new CloudData(context: 'prod-cluster');

    Process::fake(['*' => '']);

    expect(cloudConfigureForgejoRunner()->credentials($config, 'production', 'git.example.com'))->toBeNull();
});

test('registry credentials are found on whichever managed server runs the forge, not only the deploy target', function (): void {
    $global = GlobalConfigData::load();
    $global->putStack(StackData::from(['name' => 'forge-server', 'type' => 'vps', 'context' => 'forge-cluster']));
    $global->save();

    $config = ConfigData::from(['name' => 'portal']);
    $config->environments['staging'] = EnvironmentData::from([]);
    $config->environments['staging']->cloud = new CloudData(context: 'staging-cluster');

    Process::fake([
        "*--context 'staging-cluster'*get secret larakube-tools-registry*" => '',
        "*--context 'forge-cluster'*get secret larakube-tools-registry*" => cloudConfigureForgeRegistry(),
        "*--context 'forge-cluster'*get configmap/forge-app-spec-git-example-com*" => providesSpecConfigMap(),
        "*--context 'forge-cluster'*get secret forge-credentials-git-example-com -n larakube-shared*registry-password*" => base64_encode('tok-999'),
        '*' => '',
    ]);

    expect(cloudConfigureForgejoRunner()->credentials($config, 'staging', 'git.example.com'))
        ->toBe(['username' => 'larakube-registry', 'token' => 'tok-999']);
});

test('the secret names a Forgejo repository holds are read from tea, never their values', function (): void {
    Process::fake(["tea actions secrets list --repo 'acme/portal' --login 'git.example.com' --limit 100 --output json" => json_encode([
        ['name' => 'STAGING_REGISTRY_PASSWORD', 'created' => '2026-11-25T10:00:00Z'],
        ['name' => 'STAGING_REGISTRY_USERNAME', 'created' => '2026-11-25T10:00:00Z'],
    ])]);

    expect(cloudConfigureForgejoRunner()->teaNames('tea ', 'acme/portal', 'git.example.com'))
        ->toBe(['STAGING_REGISTRY_PASSWORD', 'STAGING_REGISTRY_USERNAME']);
});

test('a Forgejo repository with no secrets lists none, and one tea cannot read lists as unknown', function (): void {
    Process::fake(['*tea actions secrets list*' => "No secrets found\n"]);
    expect(cloudConfigureForgejoRunner()->teaNames('tea', 'acme/portal', 'git.example.com'))->toBe([]);

    Process::fake(['*tea actions secrets list*' => Process::result(errorOutput: '404 Not Found', exitCode: 1)]);
    expect(cloudConfigureForgejoRunner()->teaNames('tea', 'acme/portal', 'git.example.com'))->toBeNull();

    Process::fake(['*tea actions secrets list*' => 'NAME  CREATED']);
    expect(cloudConfigureForgejoRunner()->teaNames('tea', 'acme/portal', 'git.example.com'))->toBeNull();
});

test('the secret names a GitHub repository holds are read from gh', function (): void {
    Process::fake(['gh secret list -R acme/portal --json name' => json_encode([['name' => 'PRODUCTION_KUBECONFIG']])]);

    expect(cloudConfigureForgejoRunner()->githubNames('gh', '-R acme/portal'))->toBe(['PRODUCTION_KUBECONFIG']);
});

test('a registry login is kept only when every one of its secrets is already stored', function (): void {
    $runner = cloudConfigureForgejoRunner();
    $both = ['STAGING_REGISTRY_USERNAME', 'STAGING_REGISTRY_PASSWORD'];

    expect($runner->holds(fn (): array => ['STAGING_KUBECONFIG', ...$both], $both))->toBeTrue()
        ->and($runner->holds(fn (): array => ['STAGING_REGISTRY_USERNAME'], $both))->toBeFalse()
        ->and($runner->holds(fn (): ?array => null, $both))->toBeFalse()
        ->and($runner->holds(null, $both))->toBeFalse();
});

test('an image pull secret is kept only when it already holds a login for the same registry host', function (): void {
    $runner = cloudConfigureForgejoRunner();
    $kubectl = Kubectl::fromPrefix('kubectl');
    $dockerConfig = fn (string $server): string => base64_encode((string) json_encode(['auths' => [$server => ['username' => 'james', 'password' => 'tok', 'auth' => base64_encode('james:tok')]]]));

    Process::fake(['*get secret forgejo-login -n cloud-staging*' => $dockerConfig('https://git.example.com')]);
    expect($runner->covers($kubectl, 'cloud-staging', 'forgejo-login', 'git.example.com'))->toBeTrue();

    Process::fake(['*get secret forgejo-login -n cloud-staging*' => $dockerConfig('git.example.com')]);
    expect($runner->covers($kubectl, 'cloud-staging', 'forgejo-login', 'GIT.example.com'))->toBeTrue();

    Process::fake(['*get secret forgejo-login -n cloud-staging*' => $dockerConfig('https://old-git.example.com')]);
    expect($runner->covers($kubectl, 'cloud-staging', 'forgejo-login', 'git.example.com'))->toBeFalse();

    Process::fake(['*get secret forgejo-login -n cloud-staging*' => Process::result(errorOutput: 'Error from server (NotFound): secrets "forgejo-login" not found', exitCode: 1)]);
    expect($runner->covers($kubectl, 'cloud-staging', 'forgejo-login', 'git.example.com'))->toBeFalse();

    Process::fake(['*get secret forgejo-login -n cloud-staging*' => base64_encode('not json')]);
    expect($runner->covers($kubectl, 'cloud-staging', 'forgejo-login', 'git.example.com'))->toBeFalse();
});
