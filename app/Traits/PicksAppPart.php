<?php

namespace App\Traits;

use App\Services\Kubectl;
use RuntimeException;

/**
 * Picks the part of an installed app to work in: its web app, queue worker or scheduler.
 */
trait PicksAppPart
{
    /** The web app is the app's first Deployment; the others carry their role in their name. */
    public const PARTS = ['web', 'worker', 'scheduler'];

    /**
     * The Deployment of one part of an app, or null when the app has no such part.
     *
     * @param  list<string>  $deployments  in the order the app created them, the web app first
     */
    public static function deploymentFor(array $deployments, string $part): ?string
    {
        if ($part === 'web') {
            return $deployments[0] ?? null;
        }

        return array_find(
            array_slice($deployments, 1),
            fn (string $deployment): bool => preg_match('/-'.preg_quote($part, '/').'(-|$)/', $deployment) === 1,
        );
    }

    /**
     * The running Deployment of the part asked for. It never falls back to another part: work meant
     * for one part must not happen somewhere else unasked.
     *
     * @param  list<string>  $deployments
     */
    private function runningPart(Kubectl $cluster, string $namespace, array $deployments, string $part): string
    {
        $deployment = self::deploymentFor($deployments, $part);
        if ($deployment === null) {
            throw new RuntimeException("This app has no {$part} part.");
        }
        if (($this->liveReplicas($cluster, $namespace, $deployment) ?? 0) < 1) {
            throw new RuntimeException("The app's {$part} part is paused or not running. Resume the app, then try again.");
        }

        return $deployment;
    }
}
