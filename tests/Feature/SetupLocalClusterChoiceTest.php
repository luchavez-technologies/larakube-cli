<?php

use App\Commands\SetupCommand;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** The command line of a faked process, however it was given. */
function setupLocalClusterCommandLine($process): string
{
    return is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;
}

/** `setup` makes a running local cluster the current context, since local Traefik and `up` use the current one. */
function setupLocalClusterChoice(string $current, array $answering): bool
{
    $fakes = [
        '*config current-context*' => Process::result(output: $current."\n"),
        '*config get-contexts -o name*' => Process::result(output: "larakube-203.0.113.10\norbstack\nkiri\n"),
        '*config use-context*' => Process::result(output: 'Switched'),
    ];
    $fakes['*cluster-info*'] = function ($process) use ($answering) {
        $command = setupLocalClusterCommandLine($process);
        foreach ($answering as $context) {
            if (str_contains($command, $context)) {
                return Process::result(output: 'running');
            }
        }

        return Process::result(output: '', exitCode: 1);
    };
    Process::fake($fakes + ['*' => Process::result(output: '')]);

    $command = new class extends SetupCommand
    {
        public function choose(): bool
        {
            return $this->useReachableLocalCluster();
        }
    };
    $input = new ArrayInput([]);
    $input->bind($command->getDefinition());
    $input->setInteractive(false);
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, new BufferedOutput));

    return $command->choose();
}

test('setup switches to the local cluster that answers when the current one is down', function (): void {
    expect(setupLocalClusterChoice('orbstack', ['kiri']))->toBeTrue();

    Process::assertRan(fn ($process): bool => str_contains(setupLocalClusterCommandLine($process), 'use-context') && str_contains(setupLocalClusterCommandLine($process), 'kiri'));
});

test('setup keeps the current local cluster when it answers', function (): void {
    expect(setupLocalClusterChoice('kiri', ['kiri', 'orbstack']))->toBeTrue();

    Process::assertDidntRun(fn ($process): bool => str_contains(setupLocalClusterCommandLine($process), 'use-context'));
});

test('setup stops when no local cluster answers, and never picks a remote one', function (): void {
    expect(setupLocalClusterChoice('larakube-203.0.113.10', []))->toBeFalse();

    Process::assertDidntRun(fn ($process): bool => str_contains(setupLocalClusterCommandLine($process), 'use-context'));
});
