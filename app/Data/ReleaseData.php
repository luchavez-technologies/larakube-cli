<?php

namespace App\Data;

use Spatie\LaravelData\Data;

/**
 * Where new versions of a published app come from, in the publish environment. Left out, a version tag
 * such as v1.2.0 makes one. With a branch, every push to it does, numbered after the latest version.
 * Example: {"branch": "main"}
 */
class ReleaseData extends Data
{
    public function __construct(
        public ?string $branch = null,
    ) {}
}
