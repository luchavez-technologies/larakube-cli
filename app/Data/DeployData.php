<?php

namespace App\Data;

use Spatie\LaravelData\Data;

/**
 * An install the repo's own workflow deploys after each version it builds (ADR 0062).
 * Example: {"slug": "acme-blog", "host": "blog.example.com", "secret": "PRODUCTION_KUBECONFIG", "cliVersion": "v0.55.0", "cliSha256": "<64 hex>"}
 */
class DeployData extends Data
{
    public function __construct(
        /** The app's slug in its listing. */
        public string $slug,
        /** The install's address. */
        public string $host,
        /** The CI secret holding the deploy-only kubeconfig. */
        public string $secret,
        /** The LaraKube CLI release the workflow installs. */
        public string $cliVersion,
        /** The sha256 of that release's Linux x64 binary, which the workflow checks. */
        public string $cliSha256,
    ) {}
}
