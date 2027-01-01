<?php

namespace App\Http\Integrations\Zitadel\Requests;

use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Body\HasJsonBody;
use Saloon\Traits\Plugins\HasTimeout;

/**
 * $name filters by exact name (zitadelFindOrgByName()); omitted, every org
 * is returned (zitadelListOrgs()'s interactive-picker listing). $default asks for the instance's
 * default organization only, the one Zitadel was set up with.
 */
class SearchOrganizationsRequest extends Request implements HasBody
{
    use HasJsonBody, HasTimeout;

    protected int $connectTimeout = 60;

    protected int $requestTimeout = 120;

    /**
     * The HTTP method of the request
     */
    protected Method $method = Method::POST;

    public function __construct(protected readonly ?string $name = null, protected readonly bool $default = false) {}

    /**
     * The endpoint for the request
     */
    public function resolveEndpoint(): string
    {
        return 'v2/organizations/_search';
    }

    protected function defaultBody(): array
    {
        if ($this->default) {
            return ['queries' => [['defaultQuery' => (object) []]]];
        }

        return [
            'queries' => $this->name !== null
                ? [['nameQuery' => ['name' => $this->name, 'method' => 'TEXT_QUERY_METHOD_EQUALS']]]
                : [],
        ];
    }
}
