<?php

use App\Services\Kubectl;
use App\Traits\ExplainsSlowStart;
use Illuminate\Support\Facades\Process;

/** @return list<string> what `up` says about an app that isn't ready */
function slowStartMessages(string $nodes, bool $fromSource, int $exitCode = 0): array
{
    Process::fake(['*' => Process::result(output: $nodes, exitCode: $exitCode)]);

    $command = new class
    {
        use ExplainsSlowStart;

        /** @var list<string> */
        public array $said = [];

        public function explain(bool $fromSource): void
        {
            $this->explainSlowStart(Kubectl::forContext('ctx'), $fromSource);
        }

        protected function laraKubeError(string $message): void
        {
            $this->said[] = $message;
        }

        protected function laraKubeInfo(string $message): void
        {
            $this->said[] = $message;
        }

        protected function laraKubeWarn(string $message): void
        {
            $this->said[] = $message;
        }

        protected function line(string $message): void
        {
            $this->said[] = $message;
        }
    };
    $command->explain($fromSource);

    return $command->said;
}

function nodesWithDiskPressure(string $status): string
{
    return (string) json_encode(['items' => [['status' => ['conditions' => [
        ['type' => 'Ready', 'status' => 'True'],
        ['type' => 'DiskPressure', 'status' => $status],
    ]]]]]);
}

test('a full disk is named as the reason', function (bool $fromSource): void {
    expect(slowStartMessages(nodesWithDiskPressure('True'), $fromSource)[0])->toContain('out of disk space');
})->with([true, false]);

test('an app that runs from source may still be compiling', function (): void {
    expect(slowStartMessages(nodesWithDiskPressure('False'), true))->toHaveCount(1)
        ->and(slowStartMessages(nodesWithDiskPressure('False'), true)[0])->toContain('still be compiling');
});

test('other apps are pointed at their logs, also when the nodes cannot be read', function (string $nodes, int $exitCode): void {
    expect(slowStartMessages($nodes, false, $exitCode)[0])->toContain('larakube logs')->not->toContain('compiling');
})->with([
    'healthy node' => [nodesWithDiskPressure('False'), 0],
    'no answer' => ['', 1],
]);
