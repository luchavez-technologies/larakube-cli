<?php

namespace App\Support;

use App\Data\ConfigData;
use App\Services\Kubectl;

/**
 * Says whether a cluster's router (Traefik) is the one this release would set up. Each template stamps
 * the router with a fingerprint of itself, so a change that keeps the same image, such as a new flag,
 * still shows as behind (ADR 0069).
 */
final class RouterRevision
{
    public const string ANNOTATION = 'larakube.io/router-revision';

    /** @var list<string> */
    public const array VIEWS = ['k8s.traefik-install', 'k8s.traefik-managed', 'k8s.traefik-cloud'];

    /** The fingerprint of one template as this release ships it. */
    public static function of(string $view): string
    {
        $source = (string) @file_get_contents(base_path('resources/views/'.str_replace('.', '/', $view).'.blade.php'));

        return substr(hash('sha256', $source.ConfigData::TRAEFIK_IMAGE), 0, 12);
    }

    /**
     * The router on a cluster next to what this release ships.
     *
     * @return array{installed: bool, image: ?string, version: ?string, wanted_image: string, wanted_version: string, up_to_date: bool, reason: ?string}
     */
    public static function state(string $context): array
    {
        $wanted = ConfigData::TRAEFIK_IMAGE;
        $state = [
            'installed' => false, 'image' => null, 'version' => null,
            'wanted_image' => $wanted, 'wanted_version' => self::version($wanted), 'up_to_date' => false, 'reason' => null,
        ];

        $read = Kubectl::forContext($context)->raw(['get', 'deployment', 'traefik', '-n', 'traefik', '-o', 'json', '--ignore-not-found']);
        $deployment = json_decode(trim($read->output), true);
        if (! is_array($deployment)) {
            return [...$state, 'reason' => 'This server has no router that LaraKube set up.'];
        }

        $image = (string) ($deployment['spec']['template']['spec']['containers'][0]['image'] ?? '');
        $revision = (string) ($deployment['metadata']['annotations'][self::ANNOTATION] ?? '');
        $current = in_array($revision, array_map(self::of(...), self::VIEWS), true);

        return [
            ...$state,
            'installed' => true,
            'image' => $image,
            'version' => self::version($image),
            'up_to_date' => $image === $wanted && $current,
            'reason' => match (true) {
                $image !== $wanted => 'A newer version of the router is available.',
                ! $current => 'The router\'s settings changed in this release.',
                default => null,
            },
        ];
    }

    private static function version(string $image): string
    {
        return ltrim((string) substr((string) strrchr($image, ':'), 1), 'v');
    }
}
