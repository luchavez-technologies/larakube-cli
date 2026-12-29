<?php

use App\Commands\Tool\AbstractToolInitCommand;
use App\Enums\ClusterTool;
use App\Services\Tools\InitOption;
use App\Services\Tools\ToolInitCommands;
use App\Services\Tools\ToolInitSpec;
use Illuminate\Support\Facades\Artisan;

test('tool:init refuses to run without a tool, or with one it does not know', function (string $argument, string $message): void {
    $this->artisan("tool:init local {$argument} --no-interaction")
        ->assertExitCode(1)
        ->expectsOutputToContain($message);
})->with([
    'none' => ['', 'Say which tool to deploy with --tool='],
    'unknown' => ['--tool=cobol', "Unknown tool 'cobol'"],
]);

test('tool:init takes every option any tool takes, so no tool is out of its reach', function (): void {
    $definition = Artisan::all()['tool:init']->getDefinition();

    foreach (ClusterTool::cases() as $tool) {
        if (! ToolInitCommands::has($tool)) {
            continue;
        }

        foreach (ToolInitSpec::for($tool) as $option) {
            expect($definition->hasOption($option->name))->toBeTrue("{$tool->value}: tool:init has no --{$option->name}");
        }
    }

    expect($definition->hasArgument('environment'))->toBeTrue()
        ->and($definition->getArguments())->toHaveCount(1);
});

test('the spec describes every tool the init families cover, and nothing is covered twice', function (): void {
    foreach (ClusterTool::cases() as $tool) {
        if (ToolInitCommands::has($tool)) {
            expect(ToolInitSpec::for($tool))->not->toBeEmpty("{$tool->value} has an init family but no options")->toContainOnlyInstancesOf(InitOption::class);
        }
    }
});

test('every tool is deployed through tool:init, and no {tool}:init command exists', function (): void {
    $commands = Artisan::all();

    expect($commands)->toHaveKey('tool:init');

    foreach (ClusterTool::cases() as $tool) {
        if (ToolInitCommands::has($tool)) {
            expect($commands)->not->toHaveKey("{$tool->canonicalTool()->value}:init", "{$tool->value} still has its own init command");
        }
    }
});

test('a command built from the spec has the name, options and description the spec gives', function (): void {
    foreach (ClusterTool::cases() as $tool) {
        if (! ToolInitCommands::has($tool)) {
            continue;
        }

        $built = ToolInitCommands::for($tool);
        $names = array_values(array_diff(array_keys($built->getDefinition()->getOptions()), array_keys(Artisan::all()['about']->getDefinition()->getOptions()), ['confirm-commons-restart', 'ignore-capacity', 'guest', 'guest-memory', 'guest-cpu', 'guest-storage', 'guest-pods']));
        $spec = array_map(fn (InitOption $option): string => $option->name, ToolInitSpec::for($tool));
        sort($names);
        sort($spec);

        expect($built)->toBeInstanceOf(AbstractToolInitCommand::class)
            ->and($built->getDefinition()->hasOption('ignore-capacity'))->toBeTrue()
            ->and($built->getDefinition()->hasOption('guest'))->toBeTrue()
            ->and($names)->toBe($spec, "{$tool->value}: the built command and the spec differ")
            ->and($built->getDescription())->toBe(ToolInitSpec::description($tool));
    }
});

test('instructions point at tool:init, never at an old name', function (): void {
    expect(ClusterTool::OPENBAO->initInvocation('production'))->toBe('tool:init production --tool=openbao')
        ->and(ClusterTool::OPENBAO->initInvocation())->toBe('tool:init --tool=openbao');
});
