<?php

namespace App\Apps\Commons;

use App\Enums\RenderDriver;
use RuntimeException;

/**
 * The Commons headless Chrome, for apps that render PDFs (`requires.headless_chrome`). Chrome's
 * DevTools endpoint answers only requests addressed to an IP address or localhost, so the binding
 * names the Service's cluster IP, not its DNS name. Chrome has no logins: every app shares it.
 */
final class BrowserHandler implements CommonsHandler
{
    public function allocate(CommonsRequest $request): array
    {
        $ip = $request->plex->serviceClusterIp($request->service);
        if ($ip === null) {
            throw new RuntimeException("The Plex Commons has no {$request->service} Service to give {$request->spec->name}. Re-run plex:init.");
        }

        $port = RenderDriver::HEADLESS_CHROME->port();

        return [
            'source' => 'commons',
            'host' => $ip,
            'port' => (string) $port,
            'url' => "http://{$ip}:{$port}",
        ];
    }
}
