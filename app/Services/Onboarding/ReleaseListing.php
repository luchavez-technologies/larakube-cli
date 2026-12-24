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
        /** @var array<string, array{as: string, label?: string, help?: string, length?: int, required?: bool}> where the publisher put each .env.example key */
        public array $env = [],
        /** The image's sha256 digest, when the caller knows it: an update of a live app needs one. */
        public ?string $digest = null,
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
            env: self::envChoices($data['env'] ?? []),
            digest: self::digest($data['digest'] ?? null),
        );
    }

    /** The version in app.yaml: the tag without its v. */
    public function version(): string
    {
        return ltrim($this->tag, 'v');
    }

    private static function digest(mixed $digest): ?string
    {
        if ($digest === null || $digest === '') {
            return null;
        }
        if (! is_string($digest) || preg_match('/^sha256:[a-f0-9]{64}$/', $digest) !== 1) {
            throw new InvalidArgumentException('The release file\'s "digest" must look like sha256: followed by 64 hex characters.');
        }

        return $digest;
    }

    /** @return array<string, array{as: string, label?: string, help?: string, length?: int, required?: bool}> */
    private static function envChoices(mixed $env): array
    {
        if (! is_array($env)) {
            throw new InvalidArgumentException('The release file\'s "env" must map keys to choices.');
        }

        $choices = [];
        foreach ($env as $key => $choice) {
            if (! is_string($key) || preg_match('/^[A-Z][A-Z0-9_]{0,99}$/', $key) !== 1 || ! is_array($choice) || ! in_array($choice['as'] ?? null, EnvExamplePlan::CHOICES, true)) {
                throw new InvalidArgumentException('Each "env" entry needs a key like APP_TITLE and "as" set to one of: '.implode(', ', EnvExamplePlan::CHOICES).'.');
            }

            $entry = ['as' => (string) $choice['as']];
            foreach (['label' => 80, 'help' => 300] as $field => $max) {
                if (is_string($choice[$field] ?? null) && trim($choice[$field]) !== '') {
                    $entry[$field] = mb_substr(trim($choice[$field]), 0, $max);
                }
            }
            if (($choice['required'] ?? false) === true) {
                $entry['required'] = true;
            }
            if (isset($choice['length'])) {
                $length = filter_var($choice['length'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 16, 'max_range' => 128]]);
                if ($length === false) {
                    throw new InvalidArgumentException("The length for {$key} must be from 16 to 128.");
                }
                $entry['length'] = $length;
            }
            $choices[$key] = $entry;
        }

        return $choices;
    }
}
