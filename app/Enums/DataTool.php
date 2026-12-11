<?php

namespace App\Enums;

use App\Contracts\ClusterToolVendor;
use App\Contracts\HasCommonsBuckets;
use App\Contracts\HasCommonsDatabases;
use App\Contracts\HasDbSecretRef;
use App\Contracts\HasDeploymentBaseName;
use App\Contracts\HasImages;
use App\Contracts\HasOidcWiring;
use App\Contracts\HasRotatableDatabasePassword;
use App\Contracts\HasSmtpWiring;
use App\Tools\Concerns\PinsImages;

/** The vendor enum backing WORDPRESS — 'Headless CMS & Data API'. */
enum DataTool: string implements ClusterToolVendor, HasCommonsBuckets, HasCommonsDatabases, HasDbSecretRef, HasDeploymentBaseName, HasImages, HasOidcWiring, HasRotatableDatabasePassword, HasSmtpWiring
{
    use PinsImages;

    /**
     * Pinned here so each release records the images and their digests; the templates use the same tags.
     *
     * @return array<string, string>
     */
    public function images(): array
    {
        return match ($this) {
            self::WORDPRESS => ['wordpress' => 'wordpress:7.1-php8.3-apache', 'busybox' => 'busybox:1.36'],
        };
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::WORDPRESS => 'WordPress',
        };
    }

    public function baseDeploymentName(): string
    {
        return match ($this) {
            self::WORDPRESS => 'data-wordpress',
        };
    }

    public function canonicalComponentName(): string
    {
        return match ($this) {
            self::WORDPRESS => 'wordpress',
        };
    }

    public function smtpEnv(?string $instance = null): ?array
    {
        $tool = ClusterTool::from($this->value);
        $names = ($instance === null || $instance === '') ? null : \App\Data\ToolInstance::forInstance($tool, $instance, $this->value);
        $base = $tool->deploymentName();

        return match ($this) {
            self::WORDPRESS => [
                'deployment' => $names?->deployment() ?? $base,
                'secret' => $names?->secret(SecretKind::SMTP) ?? $base.'-'.SecretKind::SMTP->value,
                'static' => [
                    'WORDPRESS_SMTP_ENABLED' => 'true',
                ],
                'vars' => [
                    'host' => 'WORDPRESS_SMTP_HOST',
                    'port' => 'WORDPRESS_SMTP_PORT',
                    'user' => 'WORDPRESS_SMTP_USER',
                    'password' => 'WORDPRESS_SMTP_PASSWORD',
                    'from' => 'WORDPRESS_SMTP_FROM',
                ],
            ],
        };
    }

    /** @see self::smtpEnv() for the same ToolInstance derivation. */
    public function oidcEnv(?string $instance = null): ?array
    {
        $tool = ClusterTool::from($this->value);
        $names = ($instance === null || $instance === '') ? null : \App\Data\ToolInstance::forInstance($tool, $instance, $this->value);
        $base = $tool->deploymentName();

        return match ($this) {
            self::WORDPRESS => null,
        };
    }

    public function dbSecretRef(): ?array
    {
        return match ($this) {
            self::WORDPRESS => ['secret' => 'data-wordpress-secrets', 'key' => 'db-password'],
        };
    }

    public function commonsDatabaseList(): array
    {
        return match ($this) {
            self::WORDPRESS => ['data_wordpress'],
        };
    }

    public function canonicalDatabaseList(): array
    {
        return match ($this) {
            self::WORDPRESS => ['wordpress'],
        };
    }

    public function commonsBucketList(): array
    {
        return match ($this) {
            self::WORDPRESS => ['data-wordpress-storage'],
        };
    }

    public function canonicalBucketList(): array
    {
        return match ($this) {
            self::WORDPRESS => ['wordpress-storage'],
        };
    }

    case WORDPRESS = 'wordpress';
}
