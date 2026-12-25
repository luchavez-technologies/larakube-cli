<?php

namespace App\Commands\Cloud;

use App\Services\GuestSpace;
use App\Services\Kubectl;
use App\Services\ToolRegistry;
use App\Traits\EmitsJsonOutput;
use App\Traits\FindsAppDeployments;
use App\Traits\InstallsForLaraKubeCloud;
use App\Traits\LaraKubeOutput;
use App\Traits\PicksAppPart;
use App\Traits\RunsKubectlSteps;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Throwable;

/**
 * Tells LaraKube Cloud where the parts of an installed app run: the namespace, and for each part
 * (web, worker, scheduler) the labels that pick its pods and the container to work in. LaraKube
 * Cloud remembers the answer, so opening a terminal needs no job.
 */
class CloudAppsPartsCommand extends Command
{
    use EmitsJsonOutput, FindsAppDeployments, InstallsForLaraKubeCloud, LaraKubeOutput, PicksAppPart, RunsKubectlSteps;

    protected $signature = 'cloud:apps:parts
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--domain= : The app\'s host}
        {--guest= : Guest team token when the app is in an isolated guest namespace}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Report where the parts of an installed app run, for LaraKube Cloud';

    public function handle(): int
    {
        if ((bool) $this->option('json')) {
            $this->enableJsonMode();
        }
        $result = ['success' => false, 'host' => null, 'namespace' => null, 'parts' => [], 'error' => null];

        try {
            $domain = $this->validatedCloudDomain((string) $this->option('domain'));
            $guestRaw = trim((string) ($this->option('guest') ?: ''));
            $guest = $guestRaw !== '' ? GuestSpace::validateToken($guestRaw) : '';

            $cluster = Kubectl::forContext($this->useKubeconfig((string) $this->option('kubeconfig')));
            $row = $this->pickPausableToolRow(ToolRegistry::on($cluster), $domain);
            if ($row === null) {
                throw new RuntimeException("No app is registered at {$domain}.");
            }

            ['namespace' => $namespace, 'deployments' => $deployments] = $this->resolveToolTarget($cluster, $row, $guest, stopping: false);
            // A renter's request may only ever learn about the renter's own space.
            if ($guest !== '' && $namespace !== GuestSpace::namespace($guest)) {
                throw new RuntimeException("The app at {$domain} is not in this rented space.");
            }

            $result['host'] = $domain;
            $result['namespace'] = $namespace;
            foreach (self::PARTS as $part) {
                $deployment = self::deploymentFor($deployments, $part);
                $spec = $deployment !== null ? ($cluster->raw(['get', "deployment/{$deployment}", '-n', $namespace, '-o', 'json'])->json() ?? []) : [];
                $selector = array_map(strval(...), (array) ($spec['spec']['selector']['matchLabels'] ?? []));
                $container = (string) ($spec['spec']['template']['spec']['containers'][0]['name'] ?? '');
                if ($selector !== [] && $container !== '') {
                    $result['parts'][] = ['name' => $part, 'selector' => $selector, 'container' => $container];
                }
            }
            if ($result['parts'] === []) {
                throw new RuntimeException('The app\'s parts could not be found.');
            }
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        if ($result['error'] !== null) {
            $this->laraKubeError($result['error']);
        }
        if ((bool) $this->option('json')) {
            $this->jsonOutput($result);
        }

        return $result['success'] ? 0 : 1;
    }
}
