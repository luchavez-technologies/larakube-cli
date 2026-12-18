<?php

namespace App\Services\Onboarding;

use InvalidArgumentException;

/**
 * What LaraKube Cloud knows about one version of a store app that .larakube.json doesn't say: how it's
 * listed, and the image the repo's own workflow built for it.
 */
final readonly class ReleaseListing
{
    private const int MAX_BYTES = 100_000;

    public function __construct(
        public string $slug,
        public string $name,
        public string $description,
        public string $category,
        public string $prefix,
        public string $repository,
        public string $tag,
    ) {}

    public static function fromFile(string $path): self
    {
        if (! is_file($path) || filesize($path) > self::MAX_BYTES) {
            throw new InvalidArgumentException('The release file is missing or too large.');
        }

        $data = json_decode((string) file_get_contents($path), true);

        return self::fromArray(is_array($data) ? $data : []);
    }

    /** @param  array<mixed>  $data */
    public static function fromArray(array $data): self
    {
        $text = function (string $key, string $pattern, string $about) use ($data): string {
            $value = $data[$key] ?? null;
            if (! is_string($value) || preg_match($pattern, $value) !== 1) {
                throw new InvalidArgumentException("The release file needs {$about}.");
            }

            return $value;
        };

        return new self(
            slug: $text('slug', '/^[a-z][a-z0-9-]{0,62}$/', 'a "slug" in lowercase letters, digits and dashes'),
            name: trim($text('name', '/^\S.{0,79}$/u', 'a "name" up to 80 characters')),
            description: trim($text('description', '/^\S[\s\S]{0,499}$/u', 'a "description" up to 500 characters')),
            category: $text('category', '/^[a-z][a-z0-9-]{0,39}$/', 'a "category"'),
            prefix: $text('prefix', '/^[a-z0-9]([a-z0-9-]{0,28}[a-z0-9])?$/', 'a host "prefix"'),
            repository: $text('repository', '#^[a-z0-9.-]+(:[0-9]+)?/[a-z0-9._/-]+$#', 'an image "repository" such as ghcr.io/owner/app'),
            tag: $text('tag', '/^v?\d+\.\d+\.\d+$/', 'a version "tag" such as v1.2.0'),
        );
    }

    /** The version in app.yaml: the tag without its v. */
    public function version(): string
    {
        return ltrim($this->tag, 'v');
    }
}
