<?php

namespace App\Http\Integrations\CloudTerminal;

use Saloon\Http\Connector;
use Saloon\Traits\Plugins\AcceptsJson;

/** LaraKube Cloud's own endpoint for a terminal session a runner is carrying. */
class CloudTerminalConnector extends Connector
{
    use AcceptsJson;

    public function __construct(protected readonly string $baseUrl) {}

    public function resolveBaseUrl(): string
    {
        return $this->baseUrl;
    }
}
