<?php

namespace App\Traits;

use App\Apps\InstalledDataApps;
use App\Enums\ClusterTool;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * vpn:wire and vpn:unwire for a data app: re-render it at its installed release with `vpn_only`
 * switched, so the setting is saved with the app and its Middleware comes and goes with it.
 */
trait SetsDataAppVpn
{
    /** Null when --tool isn't a data app, so the caller carries on with the built-in path. */
    protected function setDataAppVpn(string $env, ?string $context, string $kubectl, bool $vpnOnly): ?int
    {
        $slug = (string) ($this->option('tool') ?: '');
        if ($slug === '' || ClusterTool::tryFrom($slug) !== null) {
            return null;
        }

        $domain = (string) ($this->option('domain') ?: '');
        try {
            $app = app(InstalledDataApps::class)->find($kubectl, $slug, $domain);
        } catch (RuntimeException $e) {
            $this->laraKubeError($e->getMessage());

            return 1;
        }
        if ($app === null) {
            $this->laraKubeError("Unknown tool '{$slug}': no built-in tool or installed app has that name.");

            return 1;
        }

        $arguments = array_filter([
            'environment' => $env,
            '--app' => $slug,
            '--domain' => $app->host() ?? ($domain !== '' ? $domain : null),
            '--release' => $app->version(),
            '--input' => ['vpn_only='.($vpnOnly ? 'true' : 'false')],
            '--context' => $context,
            '--force' => true,
            '--no-interaction' => true,
        ], static fn (mixed $value): bool => $value !== null);

        $output = new BufferedOutput;
        if (Artisan::call('app:update', $arguments, $output) !== 0) {
            $this->laraKubeError("Re-rendering {$app->label()} failed:\n".trim($output->fetch()));

            return 1;
        }

        $this->refreshVpnSplitDns($kubectl, $env);
        $this->laraKubeInfo($vpnOnly
            ? "✅ {$app->label()} is now restricted to NetBird VPN peers only."
            : "✅ {$app->label()} is reachable without the VPN again.");

        return 0;
    }
}
