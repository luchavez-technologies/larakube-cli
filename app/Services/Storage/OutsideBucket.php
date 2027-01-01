<?php

namespace App\Services\Storage;

use App\Enums\AppFramework;

/**
 * An S3-compatible bucket and the key that opens it: Cloudflare R2, Amazon S3, Backblaze B2,
 * DigitalOcean Spaces, or a storage inside the cluster that files are copied out of.
 */
final readonly class OutsideBucket
{
    public function __construct(
        public string $endpoint,
        public string $bucket,
        public string $accessKey,
        public string $secretKey,
        public string $region,
        /** Where people's browsers load its files from, or null when the bucket is private. */
        public ?string $publicUrl = null,
    ) {}

    public static function regionFor(string $endpoint): string
    {
        $host = self::host($endpoint);

        if (preg_match('/(?:^|\.)s3[.-]([a-z0-9-]+)\.amazonaws\.com$/', $host, $found) === 1) {
            return $found[1];
        }

        return match (true) {
            str_ends_with($host, 'amazonaws.com') => 'us-east-1',
            preg_match('/^s3\.([a-z0-9-]+)\.backblazeb2\.com$/', $host, $found) === 1 => $found[1],
            preg_match('/^([a-z0-9-]+)\.digitaloceanspaces\.com$/', $host, $found) === 1 => $found[1],
            str_ends_with($host, '.r2.cloudflarestorage.com') => 'auto',
            default => 'us-east-1',
        };
    }

    /** Whether the address only works inside the cluster, or on this computer. */
    public static function isInside(string $endpoint): bool
    {
        $host = self::host($endpoint);

        return $host === '' || $host === 'localhost' || str_starts_with($host, '127.')
            || ! str_contains($host, '.') || str_contains($host, '.svc') || str_ends_with($host, '.local');
    }

    public function isCloudflare(): bool
    {
        return str_ends_with(self::host($this->endpoint), '.r2.cloudflarestorage.com');
    }

    /** What an app's own code must set before this storage takes its uploads, when its S3 client doesn't by itself. */
    public function codeChangeFor(?AppFramework $framework): ?string
    {
        if (! $this->isCloudflare()) {
            return null;
        }

        return match ($framework) {
            AppFramework::SPRINGBOOT => 'Cloudflare R2 refuses uploads from the AWS SDK for Java until its S3Configuration has chunkedEncodingEnabled(false).',
            AppFramework::DOTNET => 'Cloudflare R2 refuses uploads from AWSSDK.S3 until each upload request sets DisablePayloadSigning and DisableDefaultChecksumValidation to true.',
            default => null,
        };
    }

    public function sameAs(self $other): bool
    {
        return $this->bucket === $other->bucket && self::host($this->endpoint) === self::host($other->endpoint);
    }

    /**
     * What the app reads, under the names every framework's S3 storage uses. A signed link must come from
     * the storage's own address, never from a custom domain, so AWS_TEMPORARY_URL is left out.
     *
     * @return array<string, string>
     */
    public function environment(): array
    {
        return [
            'FILESYSTEM_DISK' => 's3',
            'AWS_ACCESS_KEY_ID' => $this->accessKey,
            'AWS_SECRET_ACCESS_KEY' => $this->secretKey,
            'AWS_DEFAULT_REGION' => $this->region,
            'AWS_BUCKET' => $this->bucket,
            'AWS_ENDPOINT' => $this->endpoint,
            'AWS_USE_PATH_STYLE_ENDPOINT' => str_ends_with(self::host($this->endpoint), 'amazonaws.com') ? 'false' : 'true',
            ...($this->publicUrl === null ? [] : ['AWS_URL' => $this->publicUrl]),
        ];
    }

    /** @return list<string> keys of the earlier storage that this one has no value for */
    public function unusedKeys(): array
    {
        return ['AWS_TEMPORARY_URL', ...($this->publicUrl === null ? ['AWS_URL'] : [])];
    }

    private static function host(string $endpoint): string
    {
        return strtolower((string) parse_url($endpoint, PHP_URL_HOST));
    }
}
