<?php

namespace App\Http\Integrations\CloudUpload;

use Saloon\Http\Connector;

/** LaraKube Cloud's own endpoint that hands a runner the archive a person uploaded for one job. */
class CloudUploadConnector extends Connector
{
    public function __construct(protected readonly string $baseUrl) {}

    public function resolveBaseUrl(): string
    {
        return $this->baseUrl;
    }
}
