<?php

use App\Enums\ClusterTool;
use App\Services\Tools\ToolInitCommands;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Process;

/**
 * `{tool}:remove {environment}` replaces `{tool}:init --remove`. These cover
 * the behaviour the shared base owns for all 23 tools, plus the per-tool
 * teardown details that were previously only exercised through the init
 * command's --remove branch.
 */
test('tool:remove takes the environment as its only positional', function (): void {
    foreach (ClusterTool::cases() as $tool) {
        $definition = $this->app
            ->make(Kernel::class)
            ->all()[$tool->removeCommand()]
            ->getDefinition();

        expect(array_keys($definition->getArguments()))->toBe(['environment']);
    }
});

test('every tool has a remove command and none of them still accept --remove on init', function (): void {
    $commands = $this->app->make(Kernel::class)->all();

    foreach (ClusterTool::cases() as $tool) {
        expect($commands)->toHaveKey($tool->removeCommand());

        if (ToolInitCommands::has($tool)) {
            expect(ToolInitCommands::for($tool)->getDefinition()->hasOption('remove'))->toBeFalse("{$tool->value}'s init still carries the decoupled --remove flag");
        }
    }
});

/**
 * A registered grafana instance at jobs.example.com, as the live cluster reports
 * it to App\Services\Kubectl (quoted arguments).
 */
function flowRemoveFakes(array $extra = [], bool $bundled = false, string $tool = 'openbao'): array
{
    $deployment = "{$tool}-jobs-example-com";

    return [...registeredToolRemoveFakes("{$tool}:remove", 'jobs-example-com', 'jobs.example.com'),
        "*get deployment/{$deployment} *-o json*" => Process::result(output: json_encode([
            'kind' => 'Deployment',
            'metadata' => ['name' => $deployment, 'labels' => $bundled ? ['luchtech.dev/storage' => 'bundled'] : []],
        ])),
        "*get deployment/{$deployment} *-o name*" => Process::result(output: "deployment/{$deployment}"),
        '*get deployment/*' => Process::result(output: ''),
        ...$extra,
        '*' => Process::result(output: ''),
    ];
}

test('a removal keeps the database, the passwords and the data volume by default', function (): void {
    Process::fake(flowRemoveFakes(['* delete *' => Process::result(output: 'deleted')], false, 'openbao'));

    $this->artisan('openbao:remove local --force')
        ->assertExitCode(0)
        ->doesntExpectOutputToContain('Dropping database')
        ->expectsOutputToContain('Its data (database, files and volumes) was kept.');

    Process::assertRan(fn ($p) => str_contains($p->command, 'delete namespace larakube-secrets'));
    Process::assertNotRan(fn ($p) => str_contains($p->command, 'DROP DATABASE'));
});

test('a failed delete exits non-zero instead of reporting success', function (): void {
    // The bug this guards: every tool's remove path used to discard the step
    // result and print "removed" regardless of what kubectl actually did.
    Process::fake(flowRemoveFakes([
        '* delete *' => Process::result(output: '', errorOutput: 'forbidden', exitCode: 1),
    ]));

    $this->artisan('openbao:remove local --force')
        ->assertExitCode(1)
        ->expectsOutputToContain('failed to remove');
});

test('namespace-wholesale tools delete their own namespace and nothing shared', function (): void {
    foreach ([ClusterTool::OPENBAO] as $tool) {
        Process::fake([...registeredToolRemoveFakes($tool->removeCommand()),
            '*delete namespace*' => Process::result(output: 'deleted'),
            '*' => Process::result(output: ''),
        ]);

        $this->artisan("{$tool->removeCommand()} local --force")->assertExitCode(0);

        Process::assertRan(fn ($process) => str_contains($process->command, "delete namespace {$tool->namespace()}")
            && ! str_contains($process->command, 'larakube-shared'));
    }
});

test('--domain on a single-instance tool errors instead of silently no-opping', function (): void {
    $this->artisan('openbao:remove local --domain=foo.example.com --force')
        ->assertExitCode(1)
        ->expectsOutputToContain('does not support multiple instances');
});

test('omitting --domain is always allowed, even for single-instance tools', function (): void {
    Process::fake([...registeredToolRemoveFakes('openbao:remove'), '*' => Process::result(output: '')]);

    $this->artisan('openbao:remove local --force')->assertExitCode(0);
});

test('--domain on a tool without real per-instance teardown errors instead of silently deleting the one real install', function (): void {
    // ClusterTool::supportsMultipleInstances() defaults `true` for these —
    // "no known architectural blocker", not "already built". Their :remove
    // commands' teardown() is fully hardcoded and ignores $instance/--domain
    // entirely, so --domain=anything used to be silently accepted and then
    // silently ignored: it always deleted the one real installation
    // regardless of what host was passed. hasInstanceAwareRemoval() closes
    // that gap for every tool except the 4 with real per-instance logic.
    $groupB = array_filter(
        ClusterTool::cases(),
        fn (ClusterTool $tool) => ! $tool->hasInstanceAwareRemoval(),
    );

    expect($groupB)->not->toBeEmpty();

    foreach ($groupB as $tool) {
        $this->artisan("{$tool->value}:remove local --domain=foo.example.com --force")
            ->assertExitCode(1)
            ->expectsOutputToContain('does not support multiple instances');
    }
});

test('a tool with no registered instance reports nothing to remove and deletes nothing', function (): void {
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode('[]')),
        '*' => Process::result(output: ''),
    ]);

    $this->artisan('openbao:remove local')
        ->expectsOutputToContain("instances are registered in 'local', so there is nothing to remove.")
        ->assertExitCode(0);

    Process::assertNotRan(fn ($process) => str_contains($process->command, 'delete'));
});

test('the confirmation names the host of the registered instance being removed', function (): void {
    Process::fake([...registeredToolRemoveFakes('openbao:remove', 'notes-example-com', 'notes.example.com'),
        '*delete*' => Process::result(output: 'deleted'),
        '*' => Process::result(output: ''),
    ]);

    $this->artisan('openbao:remove local')
        ->expectsOutputToContain('Instance(s): notes.example.com')
        ->expectsQuestion('Type confirm to proceed', 'confirm')
        ->assertExitCode(0);

    Process::assertRan(fn ($process) => str_contains($process->command, 'delete namespace larakube-secrets'));
});

test('removing an SSO-wired tool deletes its Zitadel app, then the Secret recording it', function (): void {
    Saloon\Laravel\Facades\Saloon::fake([
        App\Http\Integrations\Zitadel\Requests\DeleteProjectAppRequest::class => Saloon\Http\Faking\MockResponse::make([]),
    ]);
    Process::fake([...registeredToolRemoveFakes('openbao:remove', 'sign-example-com', 'sign.example.com'),
        '*get secret openbao-sso-sign-example-com*project-id*' => Process::result(output: base64_encode('111')),
        '*get secret openbao-sso-sign-example-com*app-id*' => Process::result(output: base64_encode('222')),
        '*get secret zitadel-credentials-sso-example-com*machine-pat*' => Process::result(output: base64_encode('pat')),
        '*' => Process::result(output: ''),
    ]);

    $this->artisan('openbao:remove local --force')->assertExitCode(0);

    Saloon\Laravel\Facades\Saloon::assertSent(fn ($request) => $request instanceof App\Http\Integrations\Zitadel\Requests\DeleteProjectAppRequest
        && str_contains($request->resolveEndpoint(), '/projects/111/apps/222'));
    Process::assertRan(fn ($process) => str_contains($process->command, 'delete secret openbao-sso-sign-example-com'));
    Saloon\Http\Faking\MockClient::destroyGlobal();
});

test('if OpenBao can\'t be reached, removal keeps the Secret so the app can still be found', function (): void {
    Process::fake([...registeredToolRemoveFakes('openbao:remove', 'sign-example-com', 'sign.example.com'),
        '*get secret openbao-sso-sign-example-com*project-id*' => Process::result(output: base64_encode('111')),
        '*get secret openbao-sso-sign-example-com*app-id*' => Process::result(output: base64_encode('222')),
        '*get secret zitadel-credentials-sso-example-com*' => Process::result(output: ''),
        '*' => Process::result(output: ''),
    ]);

    $this->artisan('openbao:remove local --force')->assertExitCode(0);

    Process::assertNotRan(fn ($process) => str_contains($process->command, 'delete secret openbao-sso'));
});
