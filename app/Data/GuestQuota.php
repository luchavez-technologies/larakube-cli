<?php

namespace App\Data;

use App\Support\Quantity;
use InvalidArgumentException;

/**
 * Resource ceilings for a single isolated guest namespace on a shared server.
 */
final readonly class GuestQuota
{
    private const string MEMORY_PATTERN = '/^\d+(?:\.\d+)?(?:Ki|Mi|Gi|Ti|K|M|G|T)?$/';

    private const string CPU_PATTERN = '/^\d+(?:\.\d+)?m?$/';

    public function __construct(
        public string $memory = '1Gi',
        public string $cpu = '1',
        public string $storage = '5Gi',
        public int $pods = 20,
        public int $pvcs = 10,
        public RestartAllowance $allowance = new RestartAllowance,
    ) {
        self::assertValid($this->memory, self::MEMORY_PATTERN, 'memory');
        self::assertValid($this->cpu, self::CPU_PATTERN, 'cpu');
        self::assertValid($this->storage, self::MEMORY_PATTERN, 'storage');

        if ($this->pods < 1) {
            throw new InvalidArgumentException('Guest pod quota must be at least 1.');
        }

        if ($this->pvcs < 1) {
            throw new InvalidArgumentException('Guest PVC quota must be at least 1.');
        }
    }

    public static function fromOptions(
        ?string $memory = null,
        ?string $cpu = null,
        ?string $storage = null,
        mixed $pods = null,
        mixed $pvcs = null,
    ): self {
        return new self(
            memory: is_string($memory) && trim($memory) !== '' ? trim($memory) : '1Gi',
            cpu: is_string($cpu) && trim($cpu) !== '' ? trim($cpu) : '1',
            storage: is_string($storage) && trim($storage) !== '' ? trim($storage) : '5Gi',
            pods: is_numeric($pods) && (int) $pods > 0 ? (int) $pods : 20,
            pvcs: is_numeric($pvcs) && (int) $pvcs > 0 ? (int) $pvcs : 10,
        );
    }

    public function withAllowance(RestartAllowance $allowance): self
    {
        return new self($this->memory, $this->cpu, $this->storage, $this->pods, $this->pvcs, $allowance);
    }

    /** What the space's parts may reserve in memory: the plan, plus room to replace an app. */
    public function memoryCeiling(): string
    {
        return $this->allowance->memoryBytes === 0 ? $this->memory : Quantity::mebibytes(Quantity::bytes($this->memory) + $this->allowance->memoryBytes);
    }

    public function memoryLimitCeiling(): string
    {
        return $this->allowance->memoryLimitBytes === 0 ? $this->memoryLimit() : Quantity::mebibytes(Quantity::bytes($this->memoryLimit()) + $this->allowance->memoryLimitBytes);
    }

    public function cpuCeiling(): string
    {
        return $this->allowance->cpuMillicores === 0 ? $this->cpu : (Quantity::millicores($this->cpu) + $this->allowance->cpuMillicores).'m';
    }

    /** Twice the memory request cap so burstable containers aren't unnecessarily blocked by limit ceilings. */
    public function memoryLimit(): string
    {
        return self::scaleQuantity($this->memory, 2);
    }

    private static function scaleQuantity(string $quantity, int $factor): string
    {
        if (preg_match('/^(\d+)(.*)$/', $quantity, $matches) === 1) {
            return ((int) $matches[1] * $factor).$matches[2];
        }

        return $quantity;
    }

    private static function assertValid(string $value, string $pattern, string $label): void
    {
        if (preg_match($pattern, $value) !== 1) {
            throw new InvalidArgumentException("Invalid Kubernetes {$label} quantity '{$value}'.");
        }
    }
}
