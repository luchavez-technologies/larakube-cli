<?php

namespace App\Traits;

use App\Services\Kubectl;

/** Says why an app isn't ready yet after `up` has waited for it. */
trait ExplainsSlowStart
{
    protected function explainSlowStart(Kubectl $kubectl, bool $fromSource): void
    {
        $nodes = (array) ($kubectl->raw(['get', 'nodes', '-o', 'json'], timeoutSeconds: 15)->json()['items'] ?? []);

        foreach ($nodes as $node) {
            foreach ((array) ($node['status']['conditions'] ?? []) as $condition) {
                if (($condition['type'] ?? '') === 'DiskPressure' && ($condition['status'] ?? '') === 'True') {
                    $this->laraKubeError('Your local cluster is out of disk space, so it stops apps and won\'t start new ones.');
                    $this->line('  <fg=gray>Delete Docker images you don\'t use, or give your container app a bigger disk. The app starts by itself a few minutes later.</>');

                    return;
                }
            }
        }

        $fromSource
            ? $this->laraKubeInfo('The app isn\'t ready yet. It may still be compiling: follow it with `larakube logs`.')
            : $this->laraKubeWarn('The app isn\'t ready yet. See why with `larakube logs`.');
    }
}
