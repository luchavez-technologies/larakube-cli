<?php

namespace App\Http\Integrations\CloudUpload\Requests;

use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Plugins\HasTimeout;

/** Downloads the archive of one job, streamed so a file over the limit is never held in memory. */
class DownloadUploadRequest extends Request
{
    use HasTimeout;

    protected int $connectTimeout = 10;

    protected int $requestTimeout = 300;

    protected Method $method = Method::GET;

    public function __construct(protected readonly string $token) {}

    public function resolveEndpoint(): string
    {
        return '';
    }

    protected function defaultHeaders(): array
    {
        return ['X-Upload-Token' => $this->token];
    }

    protected function defaultConfig(): array
    {
        return ['stream' => true];
    }
}
