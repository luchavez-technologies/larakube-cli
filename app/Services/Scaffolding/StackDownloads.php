<?php

namespace App\Services\Scaffolding;

use App\Contracts\HasDockerImage;
use App\Data\ConfigData;
use App\Support\Os;
use App\Support\Templates\ImageDigestResolver;
use Throwable;

/**
 * What a new project's services download the first time they run: each service's image and its
 * size, read from the registry for this machine's architecture. Nothing is estimated: a size the
 * registry doesn't give is left out.
 */
final readonly class StackDownloads
{
    public function __construct(private ImageDigestResolver $registry) {}

    /** @return list<array{service: string, image: string, bytes: int|null}> */
    public function for(ConfigData $config): array
    {
        $rows = [];

        foreach ([$config->getDatabase(), $config->getCacheDriver(), $config->getScoutDriver(), $config->getObjectStorage()] as $driver) {
            if (! $driver instanceof HasDockerImage) {
                continue;
            }

            $image = (string) $driver->getDockerImage($config);
            if ($image === '') {
                continue;
            }

            $rows[] = ['service' => (string) $driver->getLabel(), 'image' => $image, 'bytes' => $this->size($image)];
        }

        return $rows;
    }

    public static function megabytes(int $bytes): string
    {
        return number_format($bytes / 1_000_000, $bytes < 10_000_000 ? 1 : 0).' MB';
    }

    /** The registry's own architecture name for this machine. */
    public static function architecture(): string
    {
        return in_array(strtolower(Os::machine()), ['arm64', 'aarch64'], true) ? 'arm64' : 'amd64';
    }

    private function size(string $image): ?int
    {
        try {
            return $this->registry->downloadSize($image, self::architecture());
        } catch (Throwable) {
            // Offline, a rate limit, or a registry that isn't on the list: the table shows a dash.
            return null;
        }
    }
}
