<?php

namespace App\Services\Onboarding;

use App\Data\ConfigData;
use App\Data\DeployData;
use App\Data\EnvironmentData;
use App\Data\RegistryData;
use App\Data\ReleaseData;
use App\Enums\RegistryProvider;
use InvalidArgumentException;
use stdClass;

/** The reserved environment that describes the version of an app people install (ADR 0058). */
final class PublishEnvironment
{
    /** @param  array{slug: string, host: string, secret: string, cliVersion: string, cliSha256: string}|null  $deploy */
    public static function make(?string $image = null, ?string $branch = null, ?array $deploy = null): EnvironmentData
    {
        return new EnvironmentData(
            registry: new RegistryData(provider: RegistryProvider::GHCR, image: $image),
            release: $branch === null ? null : new ReleaseData(branch: $branch, deploy: $deploy === null ? null : DeployData::from($deploy)),
        );
    }

    /**
     * A blueprint's JSON with the publish environment added, or with the publisher's settings in the one it has.
     * Without settings, one it has stays exactly as it was. Everything else is kept, including keys this
     * version of the CLI doesn't know.
     */
    public static function addTo(string $blueprint, ?PublishSettings $settings = null): string
    {
        $data = json_decode($blueprint);
        if (! $data instanceof stdClass) {
            throw new InvalidArgumentException('The repo\'s '.ConfigData::CONFIG_FILE.' is not valid JSON.');
        }

        $environments = (array) ($data->environments ?? []);
        $publish = $environments[ConfigData::PUBLISH_ENVIRONMENT] ?? null;
        if ($publish instanceof stdClass) {
            if ($settings === null) {
                return $blueprint;
            }

            $publish->registry = (object) [...(array) ($publish->registry ?? []), 'provider' => RegistryProvider::GHCR->value, 'image' => $settings->image];
            if ($settings->branch === null) {
                unset($publish->release);
            } else {
                $release = [...(array) ($publish->release ?? []), 'branch' => $settings->branch, 'deploy' => $settings->deploy];
                if ($settings->deploy === null) {
                    unset($release['deploy']);
                }
                $publish->release = (object) $release;
            }

            return self::encode($data, $blueprint);
        }

        // A blueprint that names no environment has the default ones, until one is written down.
        if ($environments === []) {
            $environments = array_fill_keys((new ConfigData)->getEnvironments(), new stdClass);
        }

        $environment = array_intersect_key(self::make($settings?->image, $settings?->branch, $settings?->deploy)->toArray(), array_flip(ConfigData::PUBLISH_FIELDS));
        if ($environment['release'] === null) {
            unset($environment['release']);
        } elseif ($environment['release']['deploy'] === null) {
            unset($environment['release']['deploy']);
        }
        $environments[ConfigData::PUBLISH_ENVIRONMENT] = $environment;
        $data->environments = $environments;

        return self::encode($data, $blueprint);
    }

    private static function encode(stdClass $data, string $blueprint): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)
            .(str_ends_with($blueprint, "\n") ? "\n" : '');
    }
}
