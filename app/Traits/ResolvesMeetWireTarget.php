<?php

namespace App\Traits;

use App\Apps\InstalledApp;
use App\Apps\InstalledDataApps;
use App\Exceptions\MissingFlagException;
use App\Services\Kubectl;

use function Laravel\Prompts\select;

/**
 * The `--tool=` resolution shared by `meet:wire` and `meet:unwire`, discovering
 * deployed chat data apps (`provides: chat`) via `InstalledDataApps`.
 */
trait ResolvesMeetWireTarget
{
    protected function resolveMeetWireTarget(string $kubectl, string $verb): ?InstalledApp
    {
        $domain = (string) ($this->option('domain') ?: '');
        $candidates = app(InstalledDataApps::class)->providing($kubectl, 'chat', $domain !== '' ? $domain : null);
        $cluster = Kubectl::fromPrefix($kubectl);

        $installed = array_values(array_filter(
            $candidates,
            function (InstalledApp $app) use ($cluster): bool {
                $spec = $app->appSpec();

                return $spec !== null && $cluster->hasDeployment($app->namespace(), $spec->resourceStem($app->instance()));
            },
        ));

        $slug = (string) ($this->option('tool') ?: '');
        if ($slug !== '') {
            foreach ($installed as $app) {
                if ($app->slug() === $slug) {
                    return $app;
                }
            }

            foreach ($candidates as $app) {
                if ($app->slug() === $slug) {
                    $this->laraKubeError("{$app->label()} is not installed on this cluster.");

                    return null;
                }
            }

            if ($slug === 'matrix') {
                $this->laraKubeError('Matrix is not installed on this cluster.');

                return null;
            }

            $this->laraKubeError("'{$slug}' cannot be wired to Meet. Laravel apps use `larakube add meet` instead.");

            return null;
        }

        if ($installed === []) {
            $this->laraKubeError('No Meet-capable tools are installed on this cluster.');

            return null;
        }

        $options = [];
        $byKey = [];
        foreach ($installed as $app) {
            $key = $app->slug().'|'.$app->host();
            $options[$key] = $app->host() !== '' ? "{$app->label()} ({$app->host()})" : $app->label();
            $byKey[$key] = $app;
        }

        if ($this->cannotPrompt()) {
            throw new MissingFlagException('tool', "which tool to {$verb}", "larakube meet:{$verb} production --tool=…");
        }

        $picked = select(
            label: "Which tool would you like to {$verb} ".($verb === 'wire' ? 'to' : 'from').' Meet?',
            options: $options,
            scroll: count($options),
        );

        return $byKey[$picked];
    }
}
