<?php

namespace App\Services\Onboarding;

use App\Data\ConfigData;
use App\Data\EnvironmentData;
use App\Data\RegistryData;
use App\Enums\RegistryProvider;
use InvalidArgumentException;
use stdClass;

/** The reserved environment that describes the version of an app people install (ADR 0058). */
final class PublishEnvironment
{
    public static function make(): EnvironmentData
    {
        return new EnvironmentData(registry: new RegistryData(provider: RegistryProvider::GHCR));
    }

    /**
     * A blueprint's JSON with the publish environment added, or exactly as it was when it has one.
     * Everything else in it is kept, including keys this version of the CLI doesn't know.
     */
    public static function addTo(string $blueprint): string
    {
        $data = json_decode($blueprint);
        if (! $data instanceof stdClass) {
            throw new InvalidArgumentException('The repo\'s '.ConfigData::CONFIG_FILE.' is not valid JSON.');
        }

        $environments = (array) ($data->environments ?? []);
        if (isset($environments[ConfigData::PUBLISH_ENVIRONMENT])) {
            return $blueprint;
        }

        // A blueprint that names no environment has the default ones, until one is written down.
        if ($environments === []) {
            $environments = array_fill_keys((new ConfigData)->getEnvironments(), new stdClass);
        }

        $environments[ConfigData::PUBLISH_ENVIRONMENT] = array_intersect_key(self::make()->toArray(), array_flip(ConfigData::PUBLISH_FIELDS));
        $data->environments = $environments;

        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)
            .(str_ends_with($blueprint, "\n") ? "\n" : '');
    }
}
