<?php

namespace App\Http\Integrations\Registry\Requests;

use Saloon\Enums\Method;

/** Reads a manifest's body: an image's layers, or the list of images a multi-platform tag points at. */
class GetManifestRequest extends HeadManifestRequest
{
    protected Method $method = Method::GET;
}
