<?php

namespace App\Services\Images;

use App\Data\ConfigData;
use App\Enums\AppFramework;
use App\Enums\DatabaseDriver;
use App\Enums\LaravelFeature;
use LogicException;

/**
 * Renders Dockerfile.php for a project. The template lives in larakube/frameworks and knows nothing of
 * the LaraKube CLI, so this says what the project chose in the plain values the template takes.
 */
final class PhpDockerfile
{
    public static function render(ConfigData $config): string
    {
        // A project that names no framework is a Laravel PHP one.
        $framework = $config->framework?->isPhp() ? $config->framework : AppFramework::LARAVEL;

        return view(self::view($framework), [
            'phpVersion' => $config->getPhpVersion()->value,
            'serverVariation' => $config->getServerVariation()->value,
            'osSuffix' => $config->getOsSuffix(),
            'phpExtensions' => $config->getAllPhpExtensions(),
            'nodeInstall' => $config->getOs()->getNodeInstallCommand(),
            'ssr' => $config->hasFeature(LaravelFeature::SSR),
            'sqlite' => $config->hasDatabase(DatabaseDriver::SQLITE),
            'bedrock' => $framework === AppFramework::WORDPRESS,
        ])->render();
    }

    private static function view(AppFramework $framework): string
    {
        return $framework->definition()?->dockerfileView()
            ?? throw new LogicException('larakube/frameworks has no Dockerfile template for PHP apps.');
    }
}
