<?php

namespace App\Data;

/**
 * Room a rented space gets on top of its plan for the moment an app is replaced: the new copy
 * starts beside the old one, so for a few seconds both are counted. It is the most any one app in
 * the space needs for that, and none of it is for installing more.
 */
final readonly class RestartAllowance
{
    public function __construct(
        public int $memoryBytes = 0,
        public int $memoryLimitBytes = 0,
        public int $cpuMillicores = 0,
    ) {}

    public function isNone(): bool
    {
        return $this->memoryBytes === 0 && $this->memoryLimitBytes === 0 && $this->cpuMillicores === 0;
    }

    /** The larger of two allowances, figure by figure. */
    public function atLeast(self $other): self
    {
        return new self(
            max($this->memoryBytes, $other->memoryBytes),
            max($this->memoryLimitBytes, $other->memoryLimitBytes),
            max($this->cpuMillicores, $other->cpuMillicores),
        );
    }

    public function plus(self $other): self
    {
        return new self(
            $this->memoryBytes + $other->memoryBytes,
            $this->memoryLimitBytes + $other->memoryLimitBytes,
            $this->cpuMillicores + $other->cpuMillicores,
        );
    }
}
