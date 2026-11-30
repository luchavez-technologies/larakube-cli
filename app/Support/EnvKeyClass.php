<?php

namespace App\Support;

final readonly class EnvKeyClass
{
    public function __construct(
        public string $key,
        public bool $managed,
        public bool $secret,
        public bool $build,
        public string $reason,
    ) {}
}
