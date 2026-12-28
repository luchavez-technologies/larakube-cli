<?php

namespace App\Commands\Cloud;

class CloudAppsAddressAddCommand extends AbstractCloudAppAddressCommand
{
    protected $signature = 'cloud:apps:address:add
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--domain= : The app\'s host}
        {--address= : The extra address the app should also answer on}
        {--guest= : Guest team token when the app is in an isolated guest namespace}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Make an installed app answer on one more address, for LaraKube Cloud';

    protected function wanted(array $current, string $address): array
    {
        return [...$current, $address];
    }
}
