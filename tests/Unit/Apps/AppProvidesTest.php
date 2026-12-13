<?php

use App\Apps\InstalledDataApps;
use App\Support\RegistryLogin;
use Illuminate\Support\Facades\Process;
use LaraKube\AppSchema\AppSchema;
use LaraKube\AppSchema\AppSpec;

function providesValidate(string $yaml): array
{
    return app(AppSchema::class)->validate(AppSpec::fromYaml($yaml), requireDigests: false)->errors;
}

test('a package may declare a container registry and a git forge it provides', function (): void {
    $spec = AppSpec::fromYaml(providesForgeSpec());

    expect(array_filter(providesValidate(providesForgeSpec()), fn (string $e): bool => str_contains($e, 'provides')))->toBeEmpty()
        ->and($spec->provides('container_registry')['username'])->toBe('larakube-registry')
        ->and($spec->provides('git_forge')['api'])->toBe('forgejo')
        ->and($spec->provides('chat'))->toBeNull();
});

test('provides refuses an unknown capability, a missing username, an undeclared secret key and an unknown forge API', function (): void {
    $errors = providesValidate(providesSpecYaml(<<<'YAML'
provides:
  magic_bus: {}
  container_registry:
    password_secret:
      key: not-a-secret
  git_forge:
    api: gitlab
YAML));

    expect($errors)->toContain('provides.magic_bus is not a known capability ('.implode(', ', AppSchema::PROVIDED_CAPABILITIES).').')
        ->toContain('provides.container_registry.username must be a non-empty string.')
        ->toContain("provides.container_registry.password_secret.key 'not-a-secret' is not one of the app's secrets.")
        ->toContain('provides.git_forge.api must be one of: forgejo.');
});

test('providing() finds the installed apps that declare a capability, only the one at a host when given', function (): void {
    providesInstallForge();
    Process::fake(['*get configmap/forge-app-spec-git-example-com*' => providesSpecConfigMap(), '*' => '']);
    $apps = app(InstalledDataApps::class);

    expect(array_map(fn ($app) => $app->host(), $apps->providing('kubectl', 'git_forge')))->toBe(['git.example.com'])
        ->and($apps->providing('kubectl', 'container_registry', 'git.example.com'))->toHaveCount(1)
        ->and($apps->providing('kubectl', 'container_registry', 'other.example.com'))->toBeEmpty();
});

test('RegistryLogin reads the declared username and the password from the providing app\'s credentials Secret', function (): void {
    providesInstallForge();
    Process::fake(['*get configmap/forge-app-spec-git-example-com*' => providesSpecConfigMap(), '*' => '']);
    $reads = [];

    $login = RegistryLogin::find('git.example.com', 'kiri', function (string $kubectl, string $namespace, string $secret, string $key) use (&$reads): ?string {
        $reads[] = "{$namespace}/{$secret}/{$key}";

        return 'pa55word';
    });

    expect($login)->toBe(['username' => 'larakube-registry', 'token' => 'pa55word', 'context' => 'kiri'])
        ->and($reads)->toBe(['larakube-shared/forge-credentials-git-example-com/registry-password']);
});

test('RegistryLogin is null when no app provides a registry at the host', function (): void {
    providesInstallForge();
    Process::fake(['*get configmap/forge-app-spec-git-example-com*' => providesSpecConfigMap(), '*' => '']);

    expect(RegistryLogin::find('registry.example.com', 'kiri', fn (): ?string => 'never'))->toBeNull();
});
