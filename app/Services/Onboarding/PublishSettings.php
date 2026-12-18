<?php

namespace App\Services\Onboarding;

use InvalidArgumentException;

/** What the publisher picked in LaraKube Cloud: the image's name, and where new versions come from. */
final readonly class PublishSettings
{
    private function __construct(
        /** owner/name, without the registry, in lowercase. */
        public string $image,
        /** The branch whose pushes make versions, or null for version tags. */
        public ?string $branch,
    ) {}

    /** @param  array<mixed>  $data */
    public static function fromArray(string $repository, array $data): self
    {
        $owner = strtolower(explode('/', $repository)[0]);
        $image = is_string($data['image'] ?? null) ? $data['image'] : '';
        if (preg_match('#^[a-z0-9]+(?:[._-][a-z0-9]+)*/[a-z0-9]+(?:[._-][a-z0-9]+)*$#', $image) !== 1 || explode('/', $image)[0] !== $owner) {
            throw new InvalidArgumentException("The image needs a name like {$owner}/app, in lowercase and under {$owner}, the repo's owner.");
        }

        $branch = $data['branch'] ?? null;
        if ($branch !== null && (! is_string($branch) || preg_match('#^(?!-|/)(?!.*(?:\.\.|//|@\{|\.lock$|/$))[A-Za-z0-9._/-]{1,200}$#', $branch) !== 1)) {
            throw new InvalidArgumentException('That branch name is not one GitHub allows.');
        }

        return new self($image, $branch);
    }
}
