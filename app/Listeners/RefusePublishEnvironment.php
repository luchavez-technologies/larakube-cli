<?php

namespace App\Listeners;

use App\Data\ConfigData;
use App\Exceptions\ReservedEnvironmentException;
use Illuminate\Console\Events\CommandStarting;

/**
 * Stops a command aimed at the reserved publish environment before it does anything. One check here covers
 * every command that takes an environment, including the ones added later.
 */
final class RefusePublishEnvironment
{
    /** The commands that edit the publish environment's settings and never touch a cluster. */
    private const array ALLOWED = ['resources', 'replicas'];

    public function handle(CommandStarting $event): void
    {
        if (in_array($event->command, self::ALLOWED, true)) {
            return;
        }

        $names = [];
        if ($event->input->hasArgument('environment')) {
            $names[] = $event->input->getArgument('environment');
        }
        if ($event->input->hasOption('environment')) {
            $names[] = $event->input->getOption('environment');
        }
        if ($event->command === 'env' && $event->input->hasArgument('name')) {
            $names[] = $event->input->getArgument('name');
        }

        foreach ($names as $name) {
            if (is_string($name) && ($reason = ConfigData::reservedEnvironmentName($name)) !== null) {
                throw new ReservedEnvironmentException($reason);
            }
        }
    }
}
