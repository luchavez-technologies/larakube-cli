<?php

use App\Data\ConfigData;
use App\Enums\PackageManager;

/**
 * Helper: build the view-data array for the GHA workflow template.
 * Centralises the boilerplate so each test only overrides what it cares about.
 */
function ghaViewData(array $overrides = []): array
{
    $config = new ConfigData(name: 'test-app');
    $config->setPackageManager(PackageManager::NPM);
    $environment = 'production';
    $upperEnv = 'PRODUCTION';

    // Extract values that maps to separate top-level fields in the view
    $vpnHost = array_key_exists('vpnHost', $overrides) ? $overrides['vpnHost'] : null;
    $auditOverrides = array_key_exists('audit', $overrides) ? $overrides['audit'] : [];
    unset($overrides['vpnHost'], $overrides['audit']);

    // Mirrors the per-gate booleans ConfiguresCloudEnvironment passes in, which
    // already have the master `skip` folded into each of them.
    $audit = array_merge([
        'skip' => false,
        'strict' => false,
        'gitleaks' => true,
        'semgrep' => true,
        'dependencyAudit' => true,
        'trivy' => true,
        'withTests' => false,
        'failOn' => 'CRITICAL',
        'auditLevel' => 'critical',
    ], $auditOverrides);

    // `skip` is the master switch — ConfiguresCloudEnvironment folds it into
    // every per-gate boolean before handing them to the view, so a test that
    // sets only `skip` must see the same thing the command would produce.
    if ($audit['skip']) {
        foreach (['gitleaks', 'semgrep', 'dependencyAudit', 'trivy', 'withTests'] as $gate) {
            $audit[$gate] = false;
        }
    }

    $secrets = array_merge([
        'k_env' => '${{ secrets.'.$upperEnv.'_KUBECONFIG }}',
        'k_base' => '${{ secrets.KUBECONFIG }}',
        'vpn_key' => '${{ secrets.PRODUCTION_NETBIRD_SETUP_KEY }}',
    ], $overrides['secrets'] ?? []);
    unset($overrides['secrets']);

    $gha = array_merge([
        'repository' => '${{ github.repository }}',
        'actor' => '${{ github.actor }}',
        'token' => '${{ secrets.GITHUB_TOKEN }}',
        'sha' => '${{ github.sha }}',
        'registry_provider' => 'ghcr',
        'registry_host' => 'ghcr.io',
        'image_name' => '${{ github.repository }}',
        'k_data' => '${{ env.K_DATA }}',
        'image_latest' => '${{ env.REGISTRY_HOST }}/${{ env.IMAGE_NAME }}:latest',
        'image_sha' => '${{ env.REGISTRY_HOST }}/${{ env.IMAGE_NAME }}:${{ github.sha }}',
        'composer_cache_key' => "composer-\${{ hashFiles('composer.lock') }}",
        'registry_user' => '${{ secrets.'.$upperEnv.'_REGISTRY_USERNAME }}',
        'registry_password' => '${{ secrets.'.$upperEnv.'_REGISTRY_PASSWORD }}',
        'trivy_cache_key' => '${{ runner.os }}-trivy-db',
        'trivy_restore_key' => '${{ runner.os }}-trivy-',
        'push_ref_output' => '${{ steps.push.outputs.ref }}',
        'image_ref' => '${{ needs.build.outputs.image_ref }}',
    ], $overrides['gha'] ?? []);
    unset($overrides['gha']);

    // Mirrors ConfiguresCloudEnvironment::buildPublicEnvScript() — one literal
    // `echo 'KEY=VALUE' >> .env` line per public/build var, computed straight
    // from the blueprint. No .env content is ever a workflow secret.
    $publicEnv = $config->getAllPublicEnvironmentVariables($environment);
    $publicEnvScript = implode("\n          ", array_map(
        fn ($key, $value) => 'echo '.escapeshellarg("{$key}={$value}").' >> .env',
        array_keys($publicEnv),
        $publicEnv,
    ));

    return array_merge([
        'config' => $config,
        'environment' => $environment,
        'branch' => 'main',
        'appName' => 'test-app',
        'namespace' => 'test-app-production',
        'podName' => 'web',
        'upperEnv' => $upperEnv,
        'vpnHost' => $vpnHost,
        'publicEnvScript' => $publicEnvScript,
        'secrets' => $secrets,
        'gha' => $gha,
        'audit' => $audit,
    ], $overrides);
}

test('a WordPress workflow installs composer but never sets up Node or audits npm', function (): void {
    $wordpress = new ConfigData(name: 'test-app');
    $wordpress->framework = App\Enums\AppFramework::WORDPRESS;
    $wordpress->setPackageManager(PackageManager::NPM);

    $workflow = view('k8s.cloud-pilot-deploy', ghaViewData(['config' => $wordpress]))->render();
    $laravel = view('k8s.cloud-pilot-deploy', ghaViewData())->render();

    expect($workflow)->toContain('composer install')
        ->not->toContain('Setup Node.js')
        ->not->toContain('Install Node dependencies')
        ->not->toContain('npm audit')
        ->and($laravel)->toContain('Setup Node.js')
        ->toContain('npm audit');
});

test('an npm workflow audits the lock file without installing packages, and other package managers still install', function (): void {
    $npm = new ConfigData(name: 'test-app');
    $npm->setPackageManager(PackageManager::NPM);
    $pnpm = new ConfigData(name: 'test-app');
    $pnpm->setPackageManager(PackageManager::PNPM);

    $npmWorkflow = view('k8s.cloud-pilot-deploy', ghaViewData(['config' => $npm]))->render();
    $pnpmWorkflow = view('k8s.cloud-pilot-deploy', ghaViewData(['config' => $pnpm]))->render();

    expect($npmWorkflow)->toContain('npm audit')
        ->not->toContain('Install Node dependencies')
        ->not->toContain("cache: 'npm'")
        ->and($pnpmWorkflow)->toContain('Install Node dependencies')
        ->toContain("cache: 'pnpm'");
});

test('GHA workflow generation uses correct literal injection syntax', function (): void {
    $workflowContent = view('k8s.cloud-pilot-deploy', ghaViewData())->render();

    // Verify Literal Injections
    expect($workflowContent)->toContain('FINAL_KUBE="${{ secrets.PRODUCTION_KUBECONFIG }}"');
    // No .env content is ever a workflow secret — public/build vars are baked
    // as literal `echo` lines instead (see the dedicated test below).
    expect($workflowContent)
        ->not->toContain('ENV_FILE_BASE64')
        ->not->toContain('FINAL_ENV');
    expect($workflowContent)->toContain('REGISTRY_HOST: ghcr.io')
        ->toContain('IMAGE_NAME: ${{ github.repository }}')
        ->toContain('REGISTRY_PROVIDER: ghcr')
        ->toContain('kubeconfig: ${{ env.K_DATA }}');

    // The runner uses a namespace-scoped credential, so the apply must strip the
    // cluster-scoped Namespace doc (the scoped SA can't apply it).
    expect($workflowContent)
        ->toContain('if (kind == "Namespace") { drop = 1 }')
        ->toContain('kind:[ \\t]+Namespace');

    // The image tags must render as real GitHub expressions — NOT mangled into
    // compiled Blade (the bug: literal {{ }} inside {!! '…' !!} gets post-processed)
    expect($workflowContent)
        ->not->toContain('<?php')      // no compiled-Blade leakage
        ->not->toContain('echo e(');

    // Verify no Blade '@' symbols leaked into the GitHub syntax
    expect($workflowContent)->not->toContain('@{{');

    // Verify no unresolved variable placeholders
    expect($workflowContent)->not->toContain('{{ $upperEnv }}');
});

test('GHA workflow with default audit config emits security gates and scans the image before pushing it', function (): void {
    $workflowContent = view('k8s.cloud-pilot-deploy', ghaViewData())->render();

    // Phase 1 — Audit gates are present. Gitleaks runs as the MIT-licensed
    // binary, not gitleaks/gitleaks-action, which demands a paid licence on
    // organisation-owned repos and fails the build without one.
    expect($workflowContent)
        ->toContain('gitleaks/releases/download/v8.30.1/')
        ->toContain('/tmp/gitleaks git --redact')
        ->not->toContain('uses: gitleaks/gitleaks-action')
        ->toContain('composer audit --locked')
        ->toContain('npm audit --audit-level=critical')
        ->toContain('semgrep scan --config=auto --severity=ERROR --error')
        ->toContain('/tmp/trivy fs --timeout 20m --quiet --ignore-unfixed --exit-code 0 .')
        ->not->toContain('aquasecurity/trivy-action')
        ->toContain('fetch-depth: 0');

    // Phase 2 — the image builds, is scanned in the builder's own store, and only then pushed.
    $build = strpos($workflowContent, 'podman build');
    $scan = strpos($workflowContent, 'Trivy image scan');
    $push = strpos($workflowContent, 'podman push --digestfile');

    expect($workflowContent)
        ->toContain('--target deploy')
        ->toContain('--file Dockerfile.php')
        ->toContain('--image-src docker --ignore-unfixed --severity CRITICAL --exit-code 1')
        ->toContain('--image-src podman --ignore-unfixed --severity CRITICAL --exit-code 1')
        ->not->toContain('$BUILDER save -o image.tar')
        ->not->toContain('docker/build-push-action')
        ->and($build)->toBeLessThan($scan)
        ->and($scan)->toBeLessThan($push);

    // The gates are a job of their own, beside the build.
    expect($workflowContent)->toContain('Security audit')
        ->toContain('Build & Push');
});

test('GHA workflow with --skip-audit produces the lean pipeline without gates', function (): void {
    $workflowContent = view('k8s.cloud-pilot-deploy', ghaViewData([
        'audit' => ['skip' => true],
    ]))->render();

    // No audit steps
    expect($workflowContent)
        ->not->toContain('gitleaks')
        ->not->toContain('semgrep')
        ->not->toContain('Trivy')
        ->not->toContain('composer audit')
        ->not->toContain('npm audit')
        ->not->toContain('podman save');

    // Still builds and pushes by digest.
    expect($workflowContent)
        ->toContain('podman build')
        ->toContain('podman push --digestfile');

    // No audit job at all, and the deploy waits on the build alone.
    $jobs = Symfony\Component\Yaml\Yaml::parse($workflowContent)['jobs'];
    expect(array_keys($jobs))->toBe(['build', 'deploy'])
        ->and($jobs['deploy']['needs'])->toBe(['build'])
        ->and($workflowContent)->not->toContain('Security audit');
});

test('a single gate can be dropped without losing the rest of the audit', function (): void {
    // The point of the per-gate switches: Gitleaks' Action needs a paid licence
    // on org repos, and before this the only escape was --skip-audit, which
    // also threw away dependency auditing, SAST, Trivy and the tests.
    $workflowContent = view('k8s.cloud-pilot-deploy', ghaViewData([
        'audit' => ['gitleaks' => false],
    ]))->render();

    $audit = Symfony\Component\Yaml\Yaml::parse($workflowContent)['jobs']['audit'];

    expect($workflowContent)->not->toContain('gitleaks')
        // The audit's full-history checkout exists only so Gitleaks can scan
        // history — it goes too.
        ->and($audit['steps'][0])->not->toHaveKey('with');

    // Everything else survives.
    expect($workflowContent)
        ->toContain('composer audit --locked')
        ->toContain('semgrep scan')
        ->toContain('Trivy image scan')
        ->toContain('Security audit');
});

test('each remaining gate can be dropped on its own', function (): void {
    $render = fn (string $gate) => view('k8s.cloud-pilot-deploy', ghaViewData([
        'audit' => [$gate => false],
    ]))->render();

    expect($render('semgrep'))
        ->not->toContain('semgrep scan')
        ->toContain('composer audit --locked')
        ->toContain('Trivy image scan')
        ->and($render('dependencyAudit'))->not->toContain('composer audit')->not->toContain('npm audit')
        ->toContain('semgrep scan')
        ->and($render('trivy'))->not->toContain('Trivy')
        ->toContain('semgrep scan')
        ->toContain('composer audit --locked');
});

test('dropping Trivy skips exporting the image, and it is still built once and pushed', function (): void {
    $workflowContent = view('k8s.cloud-pilot-deploy', ghaViewData([
        'audit' => ['trivy' => false],
    ]))->render();

    expect($workflowContent)
        ->not->toContain('podman save')
        ->not->toContain('Trivy image scan')
        ->and(substr_count($workflowContent, 'podman build'))->toBe(1)
        ->and(substr_count($workflowContent, 'podman push --digestfile'))->toBe(1);
});

test('GHA workflow with --strict uses CRITICAL,HIGH severity', function (): void {
    $workflowContent = view('k8s.cloud-pilot-deploy', ghaViewData([
        'audit' => [
            'strict' => true,
            'failOn' => 'CRITICAL,HIGH',
            'auditLevel' => 'high',
        ],
    ]))->render();

    // Trivy image scan severity escalates
    expect($workflowContent)->toContain('--severity CRITICAL,HIGH --exit-code 1');

    // NPM audit level escalates
    expect($workflowContent)->toContain('npm audit --audit-level=high');
});

test('the workflow connects to NetBird VPN before touching kubectl when the cluster has one', function (): void {
    $workflowContent = view('k8s.cloud-pilot-deploy', ghaViewData(['vpnHost' => 'vpn.example.com']))->render();

    expect($workflowContent)
        ->toContain('Connect to NetBird VPN')
        ->toContain('sudo netbird up --management-url https://vpn.example.com --setup-key ${{ secrets.PRODUCTION_NETBIRD_SETUP_KEY }}');

    $vpnPos = strpos($workflowContent, 'Connect to NetBird VPN');
    $contextPos = strpos($workflowContent, 'Set Kubernetes context');
    expect($vpnPos)->not->toBeFalse()->and($contextPos)->not->toBeFalse()
        ->and($vpnPos)->toBeLessThan($contextPos);
});

test('the workflow has no VPN step at all when the environment has no VPN', function (): void {
    $workflowContent = view('k8s.cloud-pilot-deploy', ghaViewData(['vpnHost' => null]))->render();

    expect($workflowContent)->not->toContain('Connect to NetBird VPN')
        ->not->toContain('netbird up');
});

test('the workflow bakes public env vars as literal echo lines, never a secret', function (): void {
    $workflowContent = view('k8s.cloud-pilot-deploy', ghaViewData())->render();

    expect($workflowContent)
        ->toContain("echo 'APP_URL=")
        ->toContain("echo 'ASSET_URL=")
        ->not->toContain('ENV_FILE_BASE64')
        ->not->toContain('E_DATA');
});

test('the deploy job refuses to proceed when laravel-secrets is missing, and never creates it', function (): void {
    $workflowContent = view('k8s.cloud-pilot-deploy', ghaViewData())->render();

    expect($workflowContent)
        ->toContain('kubectl get secret laravel-secrets -n test-app-production')
        ->toContain('dotenv:push production')
        ->not->toContain('kubectl create secret generic laravel-secrets');

    // Runtime settings come from dotenv:push (ADR 0041): the workflow only checks the ConfigMap exists.
    expect($workflowContent)->not->toContain('kubectl create configmap')
        ->and($workflowContent)->toContain('kubectl get configmap laravel-config -n test-app-production');
});

test('the deploy job pins the image to the digest the build job pushed', function (): void {
    $workflowContent = view('k8s.cloud-pilot-deploy', ghaViewData())->render();

    expect($workflowContent)
        ->toContain('image_ref: ${{ steps.push.outputs.ref }}')
        ->toContain('echo "ref=$IMAGE@$(cat digest)" >> "$GITHUB_OUTPUT"')
        ->toContain('s|image: test-app:production-latest|image: ${{ needs.build.outputs.image_ref }}|g');
});

test('GHCR logs in with the workflow token, any other registry with the uploaded registry secrets', function (): void {
    $ghcr = view('k8s.cloud-pilot-deploy', ghaViewData())->render();
    $forgejo = view('k8s.cloud-pilot-deploy', ghaViewData(['gha' => [
        'registry_provider' => 'forgejo',
        'registry_host' => 'git.example.com',
        'image_name' => 'acme/site',
    ]]))->render();

    expect($ghcr)
        ->toContain('REGISTRY_USER: ${{ github.actor }}')
        ->toContain('REGISTRY_PASSWORD: ${{ secrets.GITHUB_TOKEN }}')
        ->and($forgejo)
        ->toContain('REGISTRY_HOST: git.example.com')
        ->toContain('REGISTRY_USER: ${{ secrets.PRODUCTION_REGISTRY_USERNAME }}')
        ->toContain('REGISTRY_PASSWORD: ${{ secrets.PRODUCTION_REGISTRY_PASSWORD }}');
});

test('every audit combination renders a workflow that parses as YAML', function (): void {
    foreach ([[], ['skip' => true], ['trivy' => false], ['gitleaks' => false], ['withTests' => true]] as $audit) {
        $parsed = Symfony\Component\Yaml\Yaml::parse(view('k8s.cloud-pilot-deploy', ghaViewData(['audit' => $audit, 'vpnHost' => 'vpn.example.com']))->render());

        $expected = array_values(array_filter([
            ($audit['skip'] ?? false) ? null : 'audit',
            ($audit['withTests'] ?? false) ? 'test' : null,
            'build',
            'deploy',
        ]));

        expect(array_keys($parsed['jobs']))->toBe($expected)
            ->and($parsed['jobs']['deploy']['needs'])->toBe(array_slice($expected, 0, -1))
            ->and(collect($parsed['jobs']['build']['steps'])->pluck('name')->filter()->count())->toBeGreaterThan(3);
    }
});

test('the CI test step makes a throwaway APP_KEY, so no key is committed and a public-only .env still runs the suite', function (): void {
    $parsed = Symfony\Component\Yaml\Yaml::parse(view('k8s.cloud-pilot-deploy', ghaViewData(['audit' => ['withTests' => true]]))->render());
    $step = collect($parsed['jobs']['test']['steps'])->firstWhere('name', '🧪 Application tests');

    expect($step['run'])->toContain('APP_KEY="base64:$(php -r \'echo base64_encode(random_bytes(32));\')" php artisan test')
        ->toContain('$([ -d vendor/brianium/paratest ] && echo --parallel)');
});

test('the tests run in their own job beside the build, and the build waits only for the security audit', function (): void {
    $jobs = Symfony\Component\Yaml\Yaml::parse(view('k8s.cloud-pilot-deploy', ghaViewData(['audit' => ['withTests' => true]]))->render())['jobs'];

    $buildSteps = collect($jobs['build']['steps'])->pluck('name');

    expect($jobs['test'])->not->toHaveKey('needs')
        ->and($jobs['build']['needs'])->toBe(['audit'])
        ->and($jobs['audit'])->not->toHaveKey('needs')
        ->and($jobs['deploy']['needs'])->toBe(['audit', 'test', 'build'])
        ->and($buildSteps)->not->toContain('🧪 Application tests')
        ->and($buildSteps)->not->toContain('🔑 Gitleaks (secret gate)')
        ->and($buildSteps)->not->toContain('🛡 Semgrep (SAST, ERROR-only gate)');
});

test('one deploy per environment runs at a time, and a running one is never cancelled', function (): void {
    $parsed = Symfony\Component\Yaml\Yaml::parse(view('k8s.cloud-pilot-deploy', ghaViewData())->render());

    expect($parsed['concurrency'])->toBe(['group' => 'larakube-deploy-production', 'cancel-in-progress' => false]);
});

test('the image build reads and writes a layer cache in the registry, keyed on the injected env', function (): void {
    $workflow = view('k8s.cloud-pilot-deploy', ghaViewData())->render();

    expect($workflow)
        ->toContain('--cache-from "$IMAGE" --cache-to "$IMAGE" --cache-ttl 168h')
        ->toContain('--cache-from "type=registry,ref=$IMAGE:buildcache-production"')
        ->toContain('--cache-to "type=registry,ref=$IMAGE:buildcache-production,mode=max"')
        ->toContain('BUILD_ENV_HASH=$(sha256sum .env | cut -d\' \' -f1)')
        ->toContain('--build-arg "BUILD_ENV_HASH=$BUILD_ENV_HASH"')
        // A refused cache export must not fail an image that already built.
        ->toContain('exporting the build cache failed')
        ->toContain('if: steps.builder.outputs.builder == \'docker\'');
});

test('the deploy splits the manifests and rolls out web before the workers', function (): void {
    $config = new ConfigData(name: 'test-app');
    $config->setPackageManager(PackageManager::NPM);
    $config->features = [App\Enums\LaravelFeature::HORIZON, App\Enums\LaravelFeature::REVERB];

    $workflow = view('k8s.cloud-pilot-deploy', ghaViewData(['config' => $config]))->render();
    $steps = collect(Symfony\Component\Yaml\Yaml::parse($workflow)['jobs']['deploy']['steps'])->pluck('name')->values()->all();

    $infra = array_search('🧱 Apply supporting objects', $steps, true);
    $web = array_search('🚀 Roll out web', $steps, true);
    $workers = array_search('⚙️ Roll out workers', $steps, true);

    expect($infra)->not->toBeFalse()
        ->and($web)->toBeGreaterThan($infra)
        ->and($workers)->toBeGreaterThan($web)
        ->and($workflow)->toContain('-v workers=" horizon reverb "')
        ->toContain('kubectl rollout status deployment/horizon -n "$NAMESPACE" --timeout=240s || failed=1')
        ->toContain('kubectl rollout status deployment/reverb -n "$NAMESPACE" --timeout=240s || failed=1')
        ->not->toContain('deployment/queues');
});

test('a failed web rollout goes back automatically only when the release changes no migrations', function (): void {
    $workflow = view('k8s.cloud-pilot-deploy', ghaViewData())->render();
    $deploy = Symfony\Component\Yaml\Yaml::parse($workflow)['jobs']['deploy'];
    $roll = collect($deploy['steps'])->firstWhere('name', '🚀 Roll out web')['run'];

    expect($deploy['steps'][0]['with'])->toMatchArray(['fetch-depth' => 0])
        ->and($deploy['steps'][0]['with']['sparse-checkout'])->toContain('database/migrations')
        ->and($workflow)->toContain('git diff --quiet "$prev_commit" "$GITHUB_SHA" -- database/migrations')
        ->and($roll)->toContain('if [ "$MIGRATIONS_CHANGED" = "no" ]; then')
        ->toContain('kubectl rollout undo deployment/web -n "$NAMESPACE"')
        // The live commit is recorded only once the new pods are ready.
        ->toContain('"larakube.app/commit=$GITHUB_SHA"');
});

test('the smoke test runs only once the environment has a public address', function (): void {
    $withoutHost = view('k8s.cloud-pilot-deploy', ghaViewData())->render();

    $config = new ConfigData(name: 'test-app');
    $config->setPackageManager(PackageManager::NPM);
    $config->setHost('production', 'web', 'app.example.com');
    $withHost = view('k8s.cloud-pilot-deploy', ghaViewData(['config' => $config]))->render();

    $smoke = collect(Symfony\Component\Yaml\Yaml::parse($withHost)['jobs']['deploy']['steps'])->firstWhere('name', '🩺 Smoke test the live site');

    expect($withoutHost)->not->toContain('Smoke test the live site')
        ->and($smoke['env']['PUBLIC_URL'])->toBe('https://app.example.com')
        ->and($smoke['run'])->toContain('path=/up')
        ->toContain('home=$(http_code "$PUBLIC_URL/")')
        // An unreachable site is inconclusive, never a failed deploy.
        ->toContain('so the smoke test is inconclusive');
});

test('with the audit skipped, the build waits for nothing', function (): void {
    $jobs = Symfony\Component\Yaml\Yaml::parse(view('k8s.cloud-pilot-deploy', ghaViewData(['audit' => ['skip' => true, 'gitleaks' => false, 'semgrep' => false, 'dependencyAudit' => false, 'trivy' => false]]))->render())['jobs'];

    expect($jobs)->not->toHaveKey('audit')
        ->and($jobs['build'])->not->toHaveKey('needs');
});
