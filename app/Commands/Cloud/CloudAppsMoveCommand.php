<?php

namespace App\Commands\Cloud;

use App\Apps\AppLifecycleManager;
use App\Apps\RenderContext;
use App\Services\GuestSpace;
use Throwable;

/**
 * Moves an installed app to a new main address for LaraKube Cloud, the way `tool:rebind` does: its
 * parts, data and logins keep their names, and the app is applied again so it knows its address.
 */
class CloudAppsMoveCommand extends AbstractCloudAppEnvCommand
{
    private const int START_TIMEOUT_SECONDS = 300;

    protected $signature = 'cloud:apps:move
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--domain= : The app\'s host}
        {--to= : The address the app should have as its main one}
        {--keep-old : Keep answering on the old address as an extra one}
        {--guest= : Guest team token when the app is in an isolated guest namespace}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Move an installed app to a new main address, for LaraKube Cloud';

    public function handle(): int
    {
        if ((bool) $this->option('json')) {
            $this->enableJsonMode();
        }
        $result = ['success' => false, 'host' => null, 'from' => null, 'addresses' => [], 'applied' => false, 'error' => null];

        try {
            $to = $this->validatedCloudDomain((string) ($this->option('to') ?: ''));
            $target = $this->target();
            $from = (string) $target['row']['host'];
            $result['from'] = $from;
            $result['host'] = $from;

            if ($to !== $from) {
                // In a rented space the new copies start beside the old ones, so the room for that is brought up to date first.
                $space = app(GuestSpace::class);
                $space->refreshAllowance($target['cluster'], $target['namespace']);

                $moved = app(AppLifecycleManager::class)->moveToAddress(
                    $target['cluster'],
                    $target['spec'],
                    $target['meta'],
                    $target['row'],
                    'production',
                    $to,
                    (bool) $this->option('keep-old'),
                );
                $result['host'] = $moved['host'];
                $result['addresses'] = $moved['aliasHosts'];
                $result['applied'] = true;

                $stuck = $this->partNotStarted($target['cluster'], $target['namespace'], $target['app']->slug(), $target['app']->instance(), self::START_TIMEOUT_SECONDS);
                if ($stuck !== null) {
                    $result['error'] = "The app now answers on {$to}, but {$stuck} didn't start within ".intdiv(self::START_TIMEOUT_SECONDS, 60).' minutes.';
                }
                $space->refreshAllowance($target['cluster'], $target['namespace']);
            } else {
                $result['addresses'] = RenderContext::savedAliasHosts($target['row'], $target['meta']);
            }
            $result['success'] = $result['error'] === null;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        return $this->finish($result);
    }
}
