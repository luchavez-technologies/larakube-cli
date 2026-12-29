<?php

use App\Data\ConfigData;
/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "uses()" function to bind a different classes or traits.
|
*/

use App\Traits\GeneratesProjectInfrastructure;
use App\Traits\InteractsWithArchitecturalEngine;
use Laravel\Prompts\Prompt;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

// Declares App\Traits's exec() override (namespaced functions need their own
// file — can't live inline here without wrapping this whole file's existing
// global-namespace code in a matching `namespace { ... }` block).
require_once __DIR__.'/Support/KubectlExecMock.php';

// openBaoFake() — path-pattern-keyed Saloon fake for openBaoApi(), used
// across every test that exercises the OpenBao-backed secrets manager.
require_once __DIR__.'/Support/OpenBaoFakes.php';

pest()->extend(TestCase::class)->in('Feature', 'Unit', 'Integration');

// Prompt::interactive(false) and Sleep::fake() both live in
// Tests\TestCase::setUp(), not here — a standalone top-level beforeEach()
// in this file did not reliably take effect for either (confirmed live:
// real interactive prompts still rendered and blocked on Enter in a real
// terminal, and polling loops still slept for real), while the identical
// calls inside setUp() do. See TestCase.php for the full note.

/**
 * Helper to generate manifests and return their content as a string for snapshotting.
 */
function generateManifests(ConfigData $config): string
{
    // Bypass all interactive prompts during tests
    Prompt::fallbackUsing(fn () => true);

    // A UNIQUE directory per call, not a shared fixed name — the old fixed
    // 'larakube-snapshot-stable-test' path was never actually required for
    // the snapshot normalization below (that already keys off the real
    // $tempDir value, whatever it is), but it did mean two of these running
    // concurrently under `pest --parallel` raced the same rm-rf/mkdir/write
    // cycle (confirmed live: "No such file or directory" on
    // kustomization.yaml, worker-order-dependent).
    // deleteWhenDestroyed(): a safety net for the NO_MANIFESTS_GENERATED
    // early return below, which (same as the pre-existing behavior) skips
    // the explicit delete() at the bottom of this function.
    $temporaryDirectory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $tempDir = $temporaryDirectory->path();

    $config->setPath($tempDir);

    // Ensure dependencies are resolved (e.g. Octane -> FrankenPHP)
    $config->resolveDependencies();

    // We need to mock some properties that the trait expects
    $test = new class
    {
        use GeneratesProjectInfrastructure, InteractsWithArchitecturalEngine;

        // Proxy to protected method
        public function runScaffolding(ConfigData $config)
        {
            $this->orchestrateProjectScaffolding($config, installFeatures: false, buildImage: false, dryRun: false);
        }

        // Mocking methods used in the trait
        public function line($string, $style = null, $verbosity = null) {}

        public function info($string, $verbosity = null) {}

        public function warn($string, $verbosity = null) {}

        public function error($string, $verbosity = null) {}

        public function newLine($count = 1) {}

        public function withSpin($text, $callback)
        {
            return $callback();
        }

        public function laraKubeInfo($text) {}
    };

    $test->runScaffolding($config);

    $k8sPath = $config->getK8sPath();
    $combined = '';

    if (! is_dir($k8sPath)) {
        return 'NO_MANIFESTS_GENERATED';
    }

    // Collect all generated files recursively
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($k8sPath));
    $fileList = [];
    foreach ($files as $file) {
        if ($file->isFile() && $file->getExtension() === 'yaml') {
            $fileList[] = $file->getPathname();
        }
    }
    sort($fileList);

    foreach ($fileList as $filePath) {
        $relative = str_replace($tempDir.'/.infrastructure/k8s/', '', $filePath);
        $content = file_get_contents($filePath);

        // NORMALIZE: Replace the dynamic temp dir path with a placeholder
        $content = str_replace($tempDir, '/STABLE_TEST_PATH', $content);

        // NORMALIZE: Replace random APP_KEY with a placeholder
        $content = preg_replace('/APP_KEY: "base64:.*?"/', 'APP_KEY: "PLACEHOLDER_KEY"', $content);
        $content = preg_replace('/APP_KEY: base64:.*? /', 'APP_KEY: PLACEHOLDER_KEY ', $content);

        $combined .= "--- FILE: {$relative} ---\n";
        $combined .= $content."\n\n";
    }

    $temporaryDirectory->delete();

    return $combined;
}

/**
 * Generate manifests and return them as an array of parsed YAML objects.
 */
function generateManifestsAsArray(ConfigData $config): array
{
    // Bypass all interactive prompts during tests
    Prompt::fallbackUsing(fn () => true);

    $temporaryDirectory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $tempDir = $temporaryDirectory->path();

    $config->setPath($tempDir);
    $config->resolveDependencies();

    $test = new class
    {
        use GeneratesProjectInfrastructure, InteractsWithArchitecturalEngine;

        public function runScaffolding(ConfigData $config)
        {
            $this->orchestrateProjectScaffolding($config, installFeatures: false, buildImage: false, dryRun: false);
        }

        public function line($string, $style = null, $verbosity = null) {}

        public function info($string, $verbosity = null) {}

        public function warn($string, $verbosity = null) {}

        public function error($string, $verbosity = null) {}

        public function newLine($count = 1) {}

        public function withSpin($text, $callback)
        {
            return $callback();
        }

        public function laraKubeInfo($text) {}
    };

    $test->runScaffolding($config);

    $k8sPath = $config->getK8sPath();
    $manifests = [];

    if (is_dir($k8sPath)) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($k8sPath));
        foreach ($files as $file) {
            if ($file->isFile() && $file->getExtension() === 'yaml') {
                $relative = str_replace($tempDir.'/.infrastructure/k8s/', '', $file->getPathname());
                $content = file_get_contents($file->getPathname());

                if (str_contains($content, '---')) {
                    $docs = explode('---', $content);
                    $parsedDocs = [];
                    foreach ($docs as $doc) {
                        if (trim($doc)) {
                            try {
                                $parsedDocs[] = Yaml::parse($doc);
                            } catch (Exception) {
                                // Skip unparseable docs (e.g. comments only)
                            }
                        }
                    }
                    $manifests[$relative] = $parsedDocs;
                } else {
                    try {
                        $manifests[$relative] = Yaml::parse($content);
                    } catch (Exception) {
                        $manifests[$relative] = null;
                    }
                }
            }
        }
    }

    $temporaryDirectory->delete();

    return $manifests;
}

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something(): void
{
    // ..
}

/**
 * Process fakes for a `{tool}:remove` run against one registered instance:
 * removal targets come from the tool registry, so an empty registry means
 * nothing to remove. Spread first into Process::fake() so these win.
 *
 * @return array<string, mixed>
 */
function registeredToolRemoveFakes(string $removeCommand, string $instance = '', string $host = 'tool.example.com'): array
{
    $tool = collect(App\Enums\ClusterTool::cases())->first(fn ($t) => $t->removeCommand() === $removeCommand || "{$t->value}:remove" === $removeCommand);

    return [
        '*get secret larakube-tools-registry*' => Illuminate\Support\Facades\Process::result(output: base64_encode(json_encode([
            ['tool' => $tool->value, 'instance' => $instance, 'host' => $host],
            ssoRegistryRow(),
        ]))),
        ...ssoSpecFakes(),
        '*create namespace larakube-shared*' => Illuminate\Support\Facades\Process::result(),
        '*create secret generic larakube-tools-registry*' => Illuminate\Support\Facades\Process::result(),
    ];
}

/**
 * The Secret a process applied on stdin (Kubectl::putSecret()), with its values
 * decoded, or null when the process applied something else.
 *
 * @return array{name: string, namespace: string, data: array<string, string>, labels: array<string, string>}|null
 */
function appliedSecret(Illuminate\Process\PendingProcess $process): ?array
{
    $manifest = json_decode((string) $process->input, true);
    if (! is_array($manifest) || ($manifest['kind'] ?? null) !== 'Secret') {
        return null;
    }

    return [
        'name' => (string) $manifest['metadata']['name'],
        'namespace' => (string) ($manifest['metadata']['namespace'] ?? ''),
        'data' => array_map(fn ($value) => (string) base64_decode((string) $value), $manifest['data'] ?? []),
        'labels' => $manifest['metadata']['labels'] ?? [],
    ];
}

/**
 * Registers an OpenBao install in the fake tool registry, so the Secrets helpers
 * resolve its names (openbao-secrets-example-com, openbao-secrets-secrets-example-com),
 * beside the Zitadel sign-on app.
 */
function openBaoRegistered(string $host = 'secrets.example.com'): Tests\Support\FakeToolRegistry
{
    fakeSsoSpec();

    return Tests\Support\FakeToolRegistry::install([
        ['tool' => 'openbao', 'instance' => 'secrets-example-com', 'host' => $host],
        ssoRegistryRow(),
    ]);
}

/**
 * Registers Zitadel as an installed sign-on app (a store package that
 * `provides: oidc_provider`) in the fake tool registry and on the faked cluster,
 * so the SSO helpers resolve its names (zitadel-sso-example-com,
 * zitadel-credentials-sso-example-com), beside the OpenBao one every Secrets
 * helper needs.
 */
function ssoRegistered(): Tests\Support\FakeToolRegistry
{
    return openBaoRegistered();
}

/**
 * The registry row for the Zitadel install ssoRegistered() fakes, for tests that
 * feed the registry through a faked `get secret larakube-tools-registry`. Those
 * tests call fakeSsoSpec() first, or spread ssoSpecFakes() into a closure-free
 * Process::fake().
 *
 * @return array<string, string>
 */
function ssoRegistryRow(): array
{
    return [
        'tool' => 'zitadel',
        'source' => 'data',
        'instance' => 'sso-example-com',
        'host' => 'sso.example.com',
        'namespace' => 'larakube-sso',
        'spec_configmap' => 'zitadel-app-spec-sso-example-com',
    ];
}

/** The package spec of the Zitadel install ssoRegistryRow() describes. */
function ssoSpecYaml(): string
{
    $digest = 'sha256:'.str_repeat('a', 64);

    return <<<YAML
schema: 1
name: Zitadel
slug: zitadel
version: 1.0.0
category: security
description: Identity provider with single sign-on
namespace: larakube-sso
images:
  zitadel:
    repository: ghcr.io/zitadel/zitadel
    tag: v4.21.0
    digest: {$digest}
provides:
  oidc_provider: {}
components:
  - name: zitadel
hosts:
  - prefix: auth
    port: 8080
manifests:
  - file: manifests/zitadel.yaml
YAML;
}

/**
 * Process fakes for the spec ConfigMap of the Zitadel install ssoRegistryRow()
 * describes. Spread first into a Process::fake() so these win.
 *
 * @return array<string, mixed>
 */
function ssoSpecFakes(): array
{
    return [
        '*get configmap/zitadel-app-spec-sso-example-com*' => Illuminate\Support\Facades\Process::result(
            output: (string) json_encode(['data' => ['spec.yaml' => ssoSpecYaml()]]),
        ),
    ];
}

/**
 * Puts ssoSpecFakes() ahead of every other Process fake, whether the test's own
 * Process::fake([...]) runs before or after this. A test that fakes Process with
 * a closure replaces every handler, so it answers the ConfigMap read itself.
 */
function fakeSsoSpec(): void
{
    $factory = Illuminate\Support\Facades\Process::getFacadeRoot();
    Illuminate\Support\Facades\Process::fake(ssoSpecFakes());

    $handlers = new ReflectionProperty($factory, 'fakeHandlers');
    $all = $handlers->getValue($factory);
    $first = array_intersect_key($all, ssoSpecFakes());
    $handlers->setValue($factory, $first + array_diff_key($all, $first));
}

/**
 * The registry row for the OpenBao install openBaoRegistered() fakes, for tests
 * that feed the registry through a faked `get secret larakube-tools-registry`.
 *
 * @return array<string, string>
 */
function openBaoRegistryRow(): array
{
    return ['tool' => 'openbao', 'instance' => 'secrets-example-com', 'host' => 'secrets.example.com'];
}

/**
 * Fakes for a DatabaseLogins check on a cluster without OpenBao: the owner Secret and the
 * delivered database-login Secret hold the same password. Spread first into a Process::fake().
 *
 * @return array<string, mixed>
 */
function databaseLoginWorksFakes(): array
{
    return [
        '*get secret login-*' => base64_encode('login-pw'),
        '*get secret database-login*DB_PASSWORD*' => base64_encode('login-pw'),
        '*get secret database-login*--ignore-not-found*' => 'secret/database-login',
    ];
}

/**
 * Process fakes under which an app's own S3 key on the Commons already exists, is mounted by
 * SeaweedFS, and passes the signed check. Spread these BEFORE broader patterns.
 *
 * @return array<string, string>
 */
function storageLoginWorksFakes(): array
{
    return [
        '*get deploy seaweedfs*secret.secretName*' => 'plex-public-buckets plex-s3-keys',
        '*get secret plex-s3-keys*' => base64_encode('GKexisting'),
        '*run s3-check-*' => '',
    ];
}

/** A data-app spec named `forge` with $provides appended (tests for `provides:`). */
function providesSpecYaml(string $provides = ''): string
{
    $digest = 'sha256:'.str_repeat('a', 64);

    return <<<YAML
schema: 1
name: Forge
slug: forge
version: 1.0.0
category: development
description: A forge
namespace: larakube-shared
images:
  forge:
    repository: example/forge
    tag: 1.0.0
    digest: {$digest}
secrets:
  - name: registry-password
    kind: password
    length: 32
components:
  - name: forge
manifests:
  - file: manifests/forge.yaml
{$provides}
YAML;
}

function providesForgeSpec(): string
{
    return providesSpecYaml(<<<'YAML'
provides:
  container_registry:
    username: larakube-registry
    password_secret:
      key: registry-password
  git_forge:
    api: forgejo
YAML);
}

/** A forge installed at $host, as the tool registry and its spec ConfigMap describe it. */
function providesInstallForge(string $host = 'git.example.com', string $instance = 'git-example-com'): void
{
    Tests\Support\FakeToolRegistry::install([
        ['tool' => 'forge', 'instance' => $instance, 'host' => $host, 'namespace' => 'larakube-shared', 'spec_configmap' => "forge-app-spec-{$instance}"],
        ['tool' => 'grafana', 'instance' => 'jobs-example-com', 'host' => 'jobs.example.com'],
    ]);
}

function providesSpecConfigMap(): string
{
    return (string) json_encode(['data' => ['spec.yaml' => providesForgeSpec()]]);
}
