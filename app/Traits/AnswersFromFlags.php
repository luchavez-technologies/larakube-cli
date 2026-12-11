<?php

namespace App\Traits;

use App\Enums\StorageDriver;
use BackedEnum;
use InvalidArgumentException;
use Symfony\Component\Console\Input\InputOption;

/**
 * Lets a scaffolding command's wizard questions be answered by flags, the way
 * `larakube new` already does (`--postgres`, `--redis`, `--seaweedfs`, `--8.4`).
 * Each answer is one on/off flag per enum case, so a headless run (LaraKube
 * Desktop, CI) never has to prompt. A question with no flag is asked as before.
 */
trait AnswersFromFlags
{
    /**
     * Register one flag per case of each enum. A name another enum already took is skipped.
     *
     * @param  class-string<BackedEnum>  ...$enums
     */
    protected function addAnswerFlags(string ...$enums): void
    {
        try {
            $this->addOption('no-storage', null, InputOption::VALUE_NONE, 'No object storage');
        } catch (InvalidArgumentException) {
            // Already registered.
        }

        try {
            $this->addOption('no-cache', null, InputOption::VALUE_NONE, 'No cache driver');
        } catch (InvalidArgumentException) {
            // Already registered.
        }

        foreach ($enums as $enum) {
            foreach ($enum::cases() as $case) {
                // Already registered by an earlier enum, or as a backend option.
                if (! $this->getDefinition()->hasOption((string) $case->value)) {
                    $this->addOption((string) $case->value, null, InputOption::VALUE_NONE, method_exists($case, 'getLabel') ? (string) $case->getLabel() : (string) $case->value);
                }
            }
        }
    }

    /**
     * The first case of $enum whose flag was given, limited to $allowed when set.
     *
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @param  list<T>|null  $allowed
     * @return T|null
     */
    protected function flaggedCase(string $enum, ?array $allowed = null): ?BackedEnum
    {
        return $this->flaggedCases($enum, $allowed)[0] ?? null;
    }

    /**
     * Every case of $enum whose flag was given.
     *
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @param  list<T>|null  $allowed
     * @return list<T>
     */
    protected function flaggedCases(string $enum, ?array $allowed = null): array
    {
        $given = [];

        foreach ($allowed ?? $enum::cases() as $case) {
            $value = $this->input->hasOption((string) $case->value) ? $this->input->getOption((string) $case->value) : false;

            // --queues and --scheduler may carry a backend (--queues=redis).
            if ($value === true || (in_array($case->value, ['queues', 'scheduler'], true) && $value !== false)) {
                $given[] = $case;
            }
        }

        return $given;
    }

    /**
     * The cache driver answered by a flag: one of $allowed, or `none` for
     * `--no-cache`. Null when no flag was given, so the wizard asks.
     *
     * @param  list<\App\Enums\CacheDriver>  $allowed
     */
    protected function answeredCache(array $allowed): ?string
    {
        if ($this->input->hasOption('no-cache') && $this->input->getOption('no-cache') === true) {
            return 'none';
        }

        return $this->flaggedCase(\App\Enums\CacheDriver::class, $allowed)?->value;
    }

    /**
     * The object storage answered by a flag: one of $allowed, or `none` for
     * `--no-storage`. Null when no flag was given, so the wizard asks.
     *
     * @param  list<StorageDriver>  $allowed
     */
    protected function answeredStorage(array $allowed): ?string
    {
        if ($this->input->hasOption('no-storage') && $this->input->getOption('no-storage') === true) {
            return 'none';
        }

        return $this->flaggedCase(StorageDriver::class, $allowed)?->value;
    }
}
