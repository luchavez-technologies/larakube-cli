<?php

namespace App\Http\Integrations\CloudTerminal\Requests;

use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Body\HasJsonBody;
use Saloon\Traits\Plugins\HasTimeout;

/** Asks LaraKube Cloud to sign this runner's connection onto its terminal session's private channel. */
class JoinChannelRequest extends Request implements HasBody
{
    use HasJsonBody, HasTimeout;

    protected int $connectTimeout = 10;

    protected int $requestTimeout = 20;

    protected Method $method = Method::POST;

    public function __construct(protected readonly string $token, protected readonly string $socketId) {}

    public function resolveEndpoint(): string
    {
        return '';
    }

    protected function defaultHeaders(): array
    {
        return ['X-Terminal-Token' => $this->token];
    }

    protected function defaultBody(): array
    {
        return ['socket_id' => $this->socketId];
    }
}
