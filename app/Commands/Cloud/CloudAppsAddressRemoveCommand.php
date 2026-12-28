<?php

namespace App\Commands\Cloud;

class CloudAppsAddressRemoveCommand extends AbstractCloudAppAddressCommand
{
    protected $signature = 'cloud:apps:address:remove
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--domain= : The app\'s host}
        {--address= : The extra address the app should stop answering on}
        {--guest= : Guest team token when the app is in an isolated guest namespace}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Stop an installed app answering on one of its extra addresses, for LaraKube Cloud';

    protected function wanted(array $current, string $address): array
    {
        return array_values(array_filter($current, static fn (string $host): bool => $host !== $address));
    }
}
