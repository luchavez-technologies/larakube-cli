<?php

namespace LaraKube\AppSchema;

/**
 * Outcome of validating an app release against AppSchema rules.
 */
final readonly class ValidationResult
{
    /**
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     */
    public function __construct(
        public array $errors = [],
        public array $warnings = [],
    ) {}

    public function isValid(): bool
    {
        return $this->errors === [];
    }
}
