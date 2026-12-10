<?php

namespace App\Traits;

use App\Data\ConfigData;
use App\Enums\CacheDriver;
use InvalidArgumentException;
use Symfony\Component\Console\Input\InputOption;

/**
 * The backend flags every "new app" command shares: --cache=, --sessions=,
 * and --queues / --scheduler, which are feature flags that can also take a
 * backend (--queues=redis).
 */
trait ReadsBackendFlags
{
    /** Register the four backend options. Call before other feature flags. */
    protected function addBackendOptions(): void
    {
        $options = [
            // Default false so "absent" (false) differs from a bare flag (null).
            ['queues', InputOption::VALUE_OPTIONAL, 'Queues (database by default, or =redis)', false],
            ['scheduler', InputOption::VALUE_OPTIONAL, 'Task Scheduling (database locks by default, or =redis)', false],
            ['cache', InputOption::VALUE_REQUIRED, 'Where the cache lives: database, redis or memcached', null],
            ['sessions', InputOption::VALUE_REQUIRED, 'Where sessions live: database, redis or memcached', null],
        ];

        foreach ($options as [$name, $mode, $description, $default]) {
            if (! $this->getDefinition()->hasOption($name)) {
                $this->addOption(name: $name, mode: $mode, description: $description, default: $default);
            }
        }
    }

    /** Whether a feature flag was passed, including --queues and --queues=redis. */
    protected function featureFlagGiven(string $name): bool
    {
        if (! $this->input->hasOption($name)) {
            return false;
        }

        $value = $this->input->getOption($name);

        return in_array($name, ['queues', 'scheduler'], true) ? $value !== false : $value === true;
    }

    /**
     * The backends named with --cache, --sessions, --queues and --scheduler.
     *
     * @return array<string, CacheDriver>
     */
    protected function backendFlagChoices(): array
    {
        $choices = [];

        foreach (ConfigData::BACKEND_CHOICES as $name => $allowed) {
            $value = $this->input->hasOption($name) ? $this->input->getOption($name) : false;
            if (! is_string($value) || $value === '') {
                continue;
            }

            $driver = CacheDriver::tryFrom($value);
            if (! in_array($driver, $allowed, true)) {
                $names = implode(' or ', array_map(fn (CacheDriver $d) => $d->value, $allowed));

                throw new InvalidArgumentException("--{$name} takes {$names}, not '{$value}'.");
            }

            $choices[$name] = $driver;
        }

        return $choices;
    }

    /**
     * Apply --cache / --sessions / --queues= / --scheduler= to a config.
     *
     * @return array<int, string> notes worth telling the user
     */
    protected function applyBackendFlags(ConfigData $config): array
    {
        $notes = [];

        foreach ($this->backendFlagChoices() as $what => $driver) {
            $notes = [...$notes, ...$config->chooseBackend($what, $driver)];
        }

        return $notes;
    }
}
