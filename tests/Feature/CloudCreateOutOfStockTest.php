<?php

use App\Commands\Cloud\CloudCreateCommand;
use App\Data\GlobalConfigData;
use App\Facades\State;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Process;
use Laravel\Prompts\Prompt;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function (): void {
    Prompt::interactive(false);
});

/** Google's own words when a zone has run out of a disk type. */
const NO_DISKS = 'Error: Error waiting for instance to create: A 30GB pd-balanced disk is currently unavailable in the asia-southeast1-a zone. Please try your request again in another zone.';

/** Runs the apply step with a fake OpenTofu, and reports the commands it ran. */
function applyInZone(string $failure, string $stateList = '', string $provider = 'gcp', int $stateCode = 0, string $stateError = ''): array
{
    $ran = new ArrayObject;

    Process::fake(function ($process) use ($failure, $stateList, $stateCode, $stateError, $ran) {
        $command = (string) $process->command;
        $verb = collect(['state list', 'init', 'apply', 'destroy'])->first(fn (string $verb): bool => str_contains($command, " {$verb}"));
        $ran->append($verb);

        if ($verb === 'state list') {
            return Process::result($stateList, $stateError, $stateCode);
        }
        if ($verb === 'apply') {
            preg_match("/> '([^']+)' 2>&1/", $command, $log);
            file_put_contents($log[1], $failure);

            return Process::result('', '', 1);
        }

        return Process::result();
    });

    $command = new class extends CloudCreateCommand
    {
        public function line($string, $style = null, $verbosity = null) {}

        public function newLine($count = 1)
        {
            return $this;
        }

        public function apply(string $provider): ?string
        {
            $this->input = new ArrayInput([], $this->getDefinition());
            $this->output = new OutputStyle($this->input, new BufferedOutput);
            $this->applyStack(['path' => 'tofu', 'isOpenTofu' => false], 'shop', 'a server', $provider, 'asia-southeast1-a');

            return $this->result['reason'] ?? null;
        }

        protected function getGlobalConfig(): GlobalConfigData
        {
            return new GlobalConfigData;
        }
    };

    return [$command->apply($provider), array_values(array_filter($ran->getArrayCopy()))];
}

test('a zone with no fast disks is named, and what was made for the new server is removed', function (): void {
    [$reason, $ran] = applyInZone(NO_DISKS);

    expect($reason)->toBe('out_of_stock')
        ->and($ran)->toContain('destroy')
        ->and(State::lastError())->toContain('no fast disks available in asia-southeast1-a')
        ->toContain('Nothing was left behind')
        ->toContain('another zone in the same region');
});

test('a stack not made yet has no state file, and counts as empty', function (): void {
    [, $ran] = applyInZone(NO_DISKS, stateCode: 1, stateError: 'No state file was found!');

    expect($ran)->toContain('destroy');
});

test('a stack that already had something, or can\'t be read, is never removed', function (string $list, int $code, string $error): void {
    [$reason, $ran] = applyInZone(NO_DISKS, $list, stateCode: $code, stateError: $error);

    expect($reason)->toBe('out_of_stock')
        ->and($ran)->not->toContain('destroy')
        ->and(State::lastError())->toContain('Parts of it may have been made');
})->with([
    'a server is in it' => ['google_compute_instance.larakube', 0, ''],
    'its state can\'t be read' => ['', 1, 'Error: Failed to load state: decryption failed'],
]);

test('a zone with no servers of that size says so', function (): void {
    [$reason] = applyInZone("The zone 'projects/example/zones/asia-southeast1-a' does not have enough resources available to fulfill the request.");

    expect($reason)->toBe('out_of_stock')
        ->and(State::lastError())->toContain('no servers of this size available');
});

test('any other failure, or another provider, removes nothing', function (string $failure, string $provider): void {
    [$reason, $ran] = applyInZone($failure, provider: $provider);

    expect($reason)->toBeNull()
        ->and($ran)->not->toContain('destroy')
        ->and(State::lastError())->toContain('tofu apply failed');
})->with([
    'a permission problem' => ['Error 403: Required compute.instances.create permission', 'gcp'],
    'another provider' => [NO_DISKS, 'do'],
]);
