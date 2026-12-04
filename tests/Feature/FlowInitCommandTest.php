<?php

use Illuminate\Support\Facades\Process;

/** Extract the JSON body a tool-registry write handed to `--from-file=registry.json=<tmpfile>`, before the trait unlinks it. Named distinctly from DeploysClusterToolRegistrationTest's own copy — Pest loads every file's top-level functions into one shared namespace per parallel worker process, and the two files don't always land in the same one. */
function flowRegistryWrite(string $command): ?array
{
    if (! preg_match('/--from-file=registry\.json=(\S+)/', $command, $m)) {
        return null;
    }

    return json_decode(file_get_contents($m[1]), true);
}

/**
 * Fakes a cluster for tool:init --tool=n8n. $secret seeds the instance's existing
 * credentials Secret; $liveDeployments are Deployments already running.
 *
 * `secrets` is keyed by Secret name — tool:init now applies more than one
 * (the credentials Secret, and the always-created custom-env overlay
 * Secret), so a single last-one-wins slot can't tell them apart.
 *
 * @param  array<string, string>  $secret
 * @param  list<string>  $liveDeployments
 * @param  array{manifest: ?string, secrets: array<string, array<string, mixed>>, configMaps: array<string, array<string, mixed>>, commands: list<string>, registryWrite: ?array}|null  $seen
 */
function fakeFlowInitCluster(?array &$seen, array $secret = [], array $liveDeployments = [], bool $rolloutFails = false, ?array $capacity = null): void
{
    $seen = ['manifest' => null, 'secrets' => [], 'configMaps' => [], 'commands' => [], 'registryWrite' => null];

    Process::fake(function ($process) use (&$seen, $secret, $liveDeployments, $rolloutFails, $capacity) {
        $cmd = (string) $process->command;
        $seen['commands'][] = $cmd;

        if ($capacity !== null && str_contains($cmd, 'get nodes -o json')) {
            return Process::result(output: (string) json_encode(['items' => $capacity['nodes']]));
        }

        if ($capacity !== null && str_contains($cmd, 'get pods -A -o json')) {
            return Process::result(output: (string) json_encode(['items' => $capacity['pods']]));
        }

        if (str_contains($cmd, 'create secret generic larakube-tools-registry')) {
            $seen['registryWrite'] = flowRegistryWrite($cmd);

            return Process::result();
        }

        if (str_contains($cmd, ' apply -f -')) {
            $input = (string) $process->input;
            $object = json_decode($input, true);
            if (($object['kind'] ?? null) === 'Secret') {
                $seen['secrets'][(string) ($object['metadata']['name'] ?? '')] = $object;
            } elseif (($object['kind'] ?? null) === 'ConfigMap') {
                $seen['configMaps'][(string) ($object['metadata']['name'] ?? '')] = $object;
            } elseif (str_contains($input, 'kind: Deployment')) {
                $seen['manifest'] = $input;
            }

            return Process::result(output: 'configured');
        }

        if (preg_match('#get deployment/([a-z0-9-]+) #', $cmd, $m) === 1) {
            return Process::result(output: in_array($m[1], $liveDeployments, true) ? "deployment/{$m[1]}" : '');
        }

        if (preg_match("#get secret n8n-secrets-flow-example-com .*jsonpath='?\\{\\.data\\.([a-z-]+)\\}#", $cmd, $m) === 1) {
            return Process::result(output: isset($secret[$m[1]]) ? base64_encode($secret[$m[1]]) : '');
        }

        return match (true) {
            str_contains($cmd, 'get configmap plex-commons') => Process::result(output: json_encode(['services' => ['postgres' => ['enabled' => true]]])),
            str_contains($cmd, 'get configmap plex-registry') => Process::result(output: '', exitCode: 1),
            str_contains($cmd, ' rollout status ') && $rolloutFails => Process::result(errorOutput: 'deployment exceeded its progress deadline', exitCode: 1),
            str_contains($cmd, ' rollout status ') => Process::result(output: 'successfully rolled out'),
            default => Process::result(output: ''),
        };
    });
}

function runFlowInit(string $engine = 'n8n', array $extra = []): Illuminate\Testing\PendingCommand
{
    return test()->artisan('tool:init', [
        '--tool' => $engine === 'windmill' ? 'windmill' : 'n8n',
        'environment' => 'local',
        '--domain' => 'flow.example.com',
        '--force' => true,
        '--no-interaction' => true,
        ...$extra,
    ]);
}

test('tool:init --tool=n8n names every n8n resource after its host and pins the image from the N8n class', function (): void {
    fakeFlowInitCluster($seen);

    runFlowInit()->assertExitCode(0);

    expect($seen['manifest'])->toContain('name: n8n-flow-example-com')
        ->toContain('name: n8n-secrets-flow-example-com')
        ->toContain('claimName: n8n-storage-flow-example-com')
        ->toContain('value: n8n_flow_example_com')
        ->toContain('image: '.(new App\Tools\N8n)->image('n8n'))
        // The old labels said `larakube-tool: flow` — a leftover category name
        // that never matched the real tool. The modern `luchtech.dev/*` labels
        // (from $names->labels()) must say n8n, not the category it dispatches from.
        ->toContain('luchtech.dev/tool: n8n')
        ->not->toContain('larakube-tool: flow')
        ->not->toContain('flow-secrets')
        ->not->toContain('  name: n8n'.PHP_EOL)
        ->and($seen['secrets'])->toHaveKey('n8n-secrets-flow-example-com');
});

test('tool:init --tool=n8n reuses the instance\'s encryption key and never puts it in argv', function (): void {
    fakeFlowInitCluster($seen, ['encryption-key' => 'kept-encryption-key', 'db-password' => 'kept-db-password']);

    runFlowInit()->assertExitCode(0);

    $credentials = $seen['secrets']['n8n-secrets-flow-example-com'];

    expect(base64_decode($credentials['data']['encryption-key']))->toBe('kept-encryption-key')
        ->and(base64_decode($credentials['data']['db-password']))->toBe('kept-db-password')->and($seen['commands'])->each->not->toContain('kept-encryption-key');
});

test('tool:init --tool=n8n --custom-env/--custom-env-secret seed the overlay before the Deployment is first applied', function (): void {
    fakeFlowInitCluster($seen);

    runFlowInit(extra: ['--custom-env' => ['FEATURE_X=true'], '--custom-env-secret' => ['WEBHOOK_SECRET=super-secret']])
        ->assertExitCode(0);

    $configMap = $seen['configMaps']['n8n-custom-flow-example-com'] ?? null;
    $secret = $seen['secrets']['n8n-custom-flow-example-com'] ?? null;

    expect($configMap)->not->toBeNull()
        ->and($configMap['data']['FEATURE_X'])->toBe('true')
        ->and($secret)->not->toBeNull()
        ->and(base64_decode($secret['data']['WEBHOOK_SECRET']))->toBe('super-secret')
        ->and($seen['manifest'])->toContain('name: n8n-custom-flow-example-com');
});

test('tool:init --tool=n8n still creates the (empty) custom env overlay when no --custom-env is given', function (): void {
    fakeFlowInitCluster($seen);

    runFlowInit()->assertExitCode(0);

    expect($seen['configMaps'])->toHaveKey('n8n-custom-flow-example-com')
        ->and($seen['secrets'])->toHaveKey('n8n-custom-flow-example-com');
});

test('tool:init --tool=n8n refuses a malformed --custom-env pair before touching the cluster', function (): void {
    fakeFlowInitCluster($seen);

    runFlowInit(extra: ['--custom-env' => ['NOEQUALSSIGN']])
        ->assertExitCode(1)
        ->expectsOutputToContain('Malformed --custom-env/--custom-env-secret');

    expect($seen['commands'])->toBeEmpty();
});

// n8n and Windmill are fully independent now (SharedClusterService::N8N /
// ::WINDMILL, not a shared FLOW category), so the cross-engine same-host
// exclusivity check this used to assert is gone by design — each install
// now only ever touches its own tool's resources.

test('windmill names its resources after its host too', function (): void {
    fakeFlowInitCluster($seen);

    runFlowInit('windmill')->assertExitCode(0);

    expect($seen['manifest'])->toContain('name: windmill-flow-example-com')
        ->toContain('name: windmill-secrets-flow-example-com')
        ->toContain('windmill_flow_example_com')
        ->toContain('image: '.(new App\Tools\Windmill)->image('windmill'))
        ->not->toContain('flow-secrets');
});

test('tool:init deploys each engine locally at its default host using Plex Commons Postgres', function (string $engine, string $label): void {
    fakeFlowInitCluster($seen);

    $this->artisan("tool:init --tool={$engine} local")
        ->assertExitCode(0)
        ->expectsOutputToContain("Applying {$label} manifests...")
        ->expectsOutputToContain("{$label} stack is live.");

    expect($seen['manifest'])->toContain("name: {$engine}-")
        ->toContain('postgres.larakube-plex.svc.cluster.local');
})->with([['n8n', 'n8n'], ['windmill', 'Windmill']]);

test('tool:init --tool=n8n stops, instead of reporting it live, when the rollout fails', function (): void {
    fakeFlowInitCluster($seen, rolloutFails: true);

    runFlowInit()
        ->expectsOutputToContain('deployment exceeded its progress deadline')
        ->doesntExpectOutputToContain('stack is live')
        ->assertExitCode(1);
});

// n8n:remove's own coverage lives in ToolRemoveCommandTest.php (shared
// AbstractToolRemoveCommand behavior tested once across tools, including
// flow) rather than duplicated here.

/** A single, nearly-full node — too small for n8n's real resources: block to fit. */
function tinyOneNodeCapacity(): array
{
    return [
        'nodes' => [['status' => ['allocatable' => ['cpu' => '1', 'memory' => '1Gi']]]],
        'pods' => [[
            'status' => ['phase' => 'Running'],
            'spec' => ['containers' => [['resources' => ['requests' => ['cpu' => '900m', 'memory' => '900Mi']]]]],
        ]],
    ];
}

test('tool:init --tool=n8n refuses on a cluster without enough free capacity, non-interactively and without --ignore-capacity', function (): void {
    fakeFlowInitCluster($seen, capacity: tinyOneNodeCapacity());

    test()->artisan('tool:init', [
        '--tool' => 'n8n',
        'environment' => 'local',
        '--domain' => 'flow.example.com',
        '--no-interaction' => true,
        '--force' => true,
    ])
        ->assertExitCode(1)
        ->expectsOutputToContain('This cluster does not have enough free capacity for this install');

    expect($seen['manifest'])->toBeNull();
});

test('tool:init --tool=n8n --ignore-capacity proceeds past a cluster without enough free capacity', function (): void {
    fakeFlowInitCluster($seen, capacity: tinyOneNodeCapacity());

    runFlowInit('n8n', ['--ignore-capacity' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('Proceeding despite insufficient cluster capacity (--ignore-capacity).');

    expect($seen['manifest'])->not->toBeNull();
});

test('tool:init --tool=n8n --no-plex records the choice in the tool registry, so tool:list never reports a Commons tenant it never got', function (): void {
    fakeFlowInitCluster($seen);

    test()->artisan('tool:init', [
        '--tool' => 'n8n',
        'environment' => 'local',
        '--domain' => 'flow.example.com',
        '--no-plex' => true,
        '--force' => true,
        '--no-interaction' => true,
    ])->assertExitCode(0);

    expect($seen['registryWrite'])->not->toBeNull()
        ->and($seen['registryWrite'][0]['noPlex'] ?? null)->toBeTrue();
});

test('tool:init --tool=n8n --db=sqlite skips Commons Postgres and records noPlex just like --no-plex', function (): void {
    fakeFlowInitCluster($seen);

    test()->artisan('tool:init', [
        '--tool' => 'n8n',
        'environment' => 'local',
        '--domain' => 'flow.example.com',
        '--db' => 'sqlite',
        '--force' => true,
        '--no-interaction' => true,
    ])->assertExitCode(0);

    expect($seen['registryWrite'])->not->toBeNull()
        ->and($seen['registryWrite'][0]['noPlex'] ?? null)->toBeTrue();
});
