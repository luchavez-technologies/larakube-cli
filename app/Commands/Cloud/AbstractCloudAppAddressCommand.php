<?php

namespace App\Commands\Cloud;

use App\Apps\AppLifecycleManager;
use App\Apps\RenderContext;
use Throwable;

/**
 * Shared by `cloud:apps:address:add` and `cloud:apps:address:remove`: changes the extra addresses an
 * installed app answers on, beside its main one, the way `tool:alias` does. No part restarts.
 */
abstract class AbstractCloudAppAddressCommand extends AbstractCloudAppEnvCommand
{
    public function handle(): int
    {
        if ((bool) $this->option('json')) {
            $this->enableJsonMode();
        }
        $result = ['success' => false, 'host' => null, 'addresses' => [], 'error' => null];

        try {
            $address = $this->validatedCloudDomain((string) ($this->option('address') ?: ''));
            $target = $this->target();
            // Whichever of its addresses named the app, the main one is what the record is kept under.
            $result['host'] = (string) $target['row']['host'];

            $result['addresses'] = app(AppLifecycleManager::class)->setExtraAddresses(
                $target['cluster'],
                $target['spec'],
                $target['meta'],
                $target['row'],
                'production',
                $this->wanted(RenderContext::savedAliasHosts($target['row'], $target['meta']), $address),
            );
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        return $this->finish($result);
    }

    /**
     * @param  list<string>  $current
     * @return list<string> the extra addresses the app should have
     */
    abstract protected function wanted(array $current, string $address): array;
}
