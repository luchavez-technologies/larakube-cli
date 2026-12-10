<?php

namespace App\Services\Databases;

/** What ensure()/check()/rotate() found: ok, or the step that failed and the command that fixes it. */
final readonly class LoginResult
{
    private function __construct(
        public bool $ok,
        public ?LoginOwner $owner,
        public ?string $failedStep = null,
        public ?string $reason = null,
        public ?string $fix = null,
    ) {}

    public static function ok(LoginOwner $owner): self
    {
        return new self(true, $owner);
    }

    public static function failed(?LoginOwner $owner, string $step, string $reason, ?string $fix = null): self
    {
        return new self(false, $owner, $step, $reason, $fix);
    }
}
