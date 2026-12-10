<?php

namespace App\Traits;

use App\Contracts\HasHiddenComponents;
use App\Data\ConfigData;
use App\Enums\AiProvider;
use App\Enums\Blueprint;
use App\Enums\CacheDriver;
use App\Enums\DatabaseDriver;
use App\Enums\DeploymentStrategy;
use App\Enums\FrontendStack;
use App\Enums\LaravelFeature;
use App\Enums\OperatingSystem;
use App\Enums\PackageManager;
use App\Enums\PhpVersion;
use App\Enums\SearchDriver;
use App\Enums\ServerVariation;
use App\Enums\StorageDriver;
use Illuminate\Support\Arr;
use Symfony\Component\Console\Input\InputOption;

trait InteractsWithDynamicOptions
{
    use ReadsBackendFlags;

    /**
     * Define the dynamic architectural options for the command.
     */
    protected function addArchitecturalOptions(): void
    {
        $options = [
            ...Blueprint::getCommandOptionArrays(),
            ...ServerVariation::getCommandOptionArrays(),
            ...OperatingSystem::getCommandOptionArrays(),
            ...PhpVersion::getCommandOptionArrays(),
            ...DatabaseDriver::getCommandOptionArrays(),
            ...CacheDriver::getCommandOptionArrays(),
            ...LaravelFeature::getCommandOptionArrays(),
            ...FrontendStack::getCommandOptionArrays(),
            ...PackageManager::getCommandOptionArrays(),
            ...StorageDriver::getCommandOptionArrays(),
            ...SearchDriver::getCommandOptionArrays(),
            ...DeploymentStrategy::getCommandOptionArrays(),
        ];

        // First, so --queues / --scheduler take their optional backend value.
        $this->addBackendOptions();

        foreach ($options as $option) {
            // Several enums share a name (database), and backend options came first.
            if (! $this->getDefinition()->hasOption(Arr::get($option, 'name'))) {
                $this->addOption(
                    name: Arr::get($option, 'name'),
                    mode: InputOption::VALUE_NONE,
                    description: Arr::get($option, 'description'),
                );
            }
        }
    }

    /**
     * Define the dynamic AI provider options for the command.
     */
    protected function addAiProviderOptions(int $mode = InputOption::VALUE_NONE): void
    {
        foreach (AiProvider::getCommandOptionArrays() as $option) {
            $this->addOption(
                name: Arr::get($option, 'name'),
                mode: $mode,
                description: Arr::get($option, 'description'),
            );
        }
    }

    /**
     * Build the configuration array from CLI flags.
     */
    protected function buildConfigFromFlags(?ConfigData $base = null): ConfigData
    {
        $config = $base ?? new ConfigData;

        // Blueprints
        foreach (Blueprint::cases() as $case) {
            if ($this->option($case->value)) {
                $config->addBlueprint($case);
            }
        }

        // Laravel Features. Additive, not a blanket replace — a $base config may
        // already carry features from disk (re-init), and CLI flags here only
        // ever mean "also enable this one", never "reset to just these".
        foreach (LaravelFeature::cases() as $case) {
            if ($case instanceof HasHiddenComponents && $case->isHidden($config)) {
                continue;
            }

            if ($this->featureFlagGiven($case->value) && ! $config->hasFeature($case)) {
                $config->addFeature($case);
            }
        }

        if ($config->hasFeature(LaravelFeature::HORIZON)) {
            $config->setCacheDriver(CacheDriver::REDIS);
        }

        // Server Variations
        foreach (ServerVariation::cases() as $case) {
            if ($case instanceof HasHiddenComponents && $case->isHidden($config)) {
                continue;
            }

            if ($this->option($case->value)) {
                $config->setServerVariation($case);

                if ($case === ServerVariation::FRANKENPHP) {
                    $config->addFeature(LaravelFeature::OCTANE);
                }
                break;
            }
        }

        // Operating Systems
        foreach (OperatingSystem::cases() as $case) {
            if ($case instanceof HasHiddenComponents && $case->isHidden($config)) {
                continue;
            }

            if ($this->option($case->value)) {
                $config->setOs($case);
                break;
            }
        }

        // PHP Versions
        foreach (PhpVersion::cases() as $case) {
            if ($case instanceof HasHiddenComponents && $case->isHidden($config)) {
                continue;
            }

            if ($this->option($case->value)) {
                $config->setPhpVersion($case);
                break;
            }
        }

        // Database Drivers
        foreach (DatabaseDriver::cases() as $case) {
            if ($case instanceof HasHiddenComponents && $case->isHidden($config)) {
                continue;
            }

            if ($this->option($case->value)) {
                $config->addDatabase($case);
            }
        }

        // Cache Drivers. --redis / --memcached / --database are shortcuts: the
        // backend for everything it can serve (cache, sessions, queues, scheduler).
        foreach (CacheDriver::cases() as $case) {
            if ($this->option($case->value)) {
                $config->useBackendEverywhere($case);
                break;
            }
        }

        // Storage Drivers
        foreach (StorageDriver::cases() as $case) {
            if ($case instanceof HasHiddenComponents && $case->isHidden($config)) {
                continue;
            }

            if ($this->option($case->value)) {
                $config->setObjectStorage($case);
                break;
            }
        }

        // Scout Drivers
        foreach (SearchDriver::cases() as $case) {
            if ($case instanceof HasHiddenComponents && $case->isHidden($config)) {
                continue;
            }

            if ($this->option($case->value)) {
                $config->setScoutDriver($case);
                break;
            }
        }

        // Frontend Stacks
        foreach (FrontendStack::cases() as $case) {
            if ($case instanceof HasHiddenComponents && $case->isHidden($config)) {
                continue;
            }

            if ($this->option($case->value)) {
                $config->setFrontend($case);
                break;
            }
        }

        // Package Managers
        foreach (PackageManager::cases() as $case) {
            if ($case instanceof HasHiddenComponents && $case->isHidden($config)) {
                continue;
            }

            if ($this->option($case->value)) {
                $config->setPackageManager($case);
                break;
            }
        }

        // Deployment Strategy
        foreach (DeploymentStrategy::cases() as $case) {
            if ($this->option($case->value)) {
                $config->setStrategy($case);
                break;
            }
        }

        // Default to fast-mode compatible values if not provided
        if ($this->option('fast')) {
            if (! $config->hasBlueprints()) {
                $config->addBlueprint(Blueprint::LARAVEL);
            }

            if (! $config->hasServerVariation()) {
                $config->setServerVariation(ServerVariation::FRANKENPHP);
            }

            if (! $config->hasPhpVersion()) {
                $config->setPhpVersion(PhpVersion::PHP_8_5);
            }

            if (! $config->hasOs()) {
                $config->setOs(OperatingSystem::ALPINE);
            }

            if (! $config->hasPackageManager()) {
                $config->setPackageManager(PackageManager::NPM);
            }

            if (empty($config->getDatabases())) {
                // Laravel Go and Rust default to Postgres (ADR 0051).
                $config->addDatabase($config->framework?->usesDatabaseUrl() ? DatabaseDriver::POSTGRESQL : DatabaseDriver::MYSQL);
            }

            if (! $config->hasCacheDriver()) {
                $config->useBackendEverywhere(CacheDriver::DATABASE);
            }

            if (! $config->hasStrategy()) {
                $config->setStrategy(DeploymentStrategy::SINGLE_NODE);
            }

            if (! $config->hasGithubActions()) {
                $config->setGithubActions(true);
            }
        }

        foreach ($this->applyBackendFlags($config) as $note) {
            $this->laraKubeInfo($note);
        }

        $config->resolveDependencies();

        return $config;
    }
}
