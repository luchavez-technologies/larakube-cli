<?php

namespace App\Traits;

use App\Contracts\HasArtisanCommands;
use App\Contracts\HasComposerDependencies;
use App\Contracts\HasJsDependencies;
use App\Contracts\HasLifecycleHooks;
use App\Data\ConfigData;
use App\Enums\AppFramework;
use App\Services\Scaffolding\BuilderImage;
use App\Support\HostNodeModules;

/**
 * Trait InteractsWithArchitecturalEngine
 *
 * This trait contains the "Heavy Logic" for resolving dependencies,
 * installing components, and hardening configurations.
 */
trait InteractsWithArchitecturalEngine
{
    use InteractsWithDocker;

    /**
     * Surgically install a single component and its dependencies.
     */
    public function installComponent(ConfigData $config, object $component): void
    {
        $projectPath = $config->getPath();
        $composerPackages = [];
        $artisanCommands = [];
        $jsCommands = [];

        if ($component instanceof HasComposerDependencies) {
            $composerPackages = $component->getComposerDependencies($config);
        }

        if ($component instanceof HasArtisanCommands) {
            foreach ($component->getArtisanCommands($config) as $cmd) {
                $artisanCommands[] = "php artisan $cmd";
            }
        }

        if ($component instanceof HasJsDependencies) {
            $jsCommands = $component->getJsDependencies($config);
        }

        if ($component instanceof HasLifecycleHooks) {
            $component->onPostInstall($projectPath, $config);
        }

        // Env values apply to every framework; the rest is PHP-only.
        if (! ($config->framework ?? AppFramework::LARAVEL)->isPhp()) {
            return;
        }

        // Execute PHP installation if needed
        if (! empty($composerPackages) || ! empty($artisanCommands)) {
            $phpCommands = [];
            $noScripts = $config->isScaffolding ? '' : ' --no-scripts';

            if (! empty($composerPackages)) {
                $phpCommands[] = 'composer require '.implode(' ', array_unique($composerPackages)).' --with-all-dependencies --ignore-platform-reqs'.$noScripts;
                $phpCommands[] = 'php artisan package:discover --ansi';
            }

            foreach ($artisanCommands as $cmd) {
                $phpCommands[] = $cmd;
            }

            // Inject a safe environment for Artisan commands to prevent connection errors on boot
            $safeEnv = '-e REDIS_CLIENT=null -e CACHE_STORE=array -e SESSION_DRIVER=array -e DB_CONNECTION=sqlite';
            $this->runInContainer(implode(' && ', $phpCommands), $projectPath, envs: $safeEnv);
        }

        // Execute JS installation if needed
        if (! empty($jsCommands)) {
            // getPackageManager(), not the raw nullable property: a command that
            // never prompted for one (statamic:new, wordpress:new — only
            // gatherConfig() asks) leaves it null, and this fataled the moment a
            // component contributed any JS. The accessor defaults to npm.
            $js = array_merge($jsCommands, [$config->getPackageManager()->buildCommand()]);
            $this->runJsInContainer($config, $projectPath, implode(' && ', $js));
        }
    }

    public function installComponents(ConfigData $config): void
    {
        $projectPath = $config->getPath();
        $pods = $config->getComponents();

        $composerPackages = [];
        $artisanCommands = [];
        $jsCommands = [];

        foreach ($pods as $pod) {
            if ($pod instanceof HasComposerDependencies) {
                $composerPackages = array_merge($composerPackages, $pod->getComposerDependencies($config));
            }

            if ($pod instanceof HasArtisanCommands) {
                foreach ($pod->getArtisanCommands($config) as $cmd) {
                    $artisanCommands[] = "php artisan $cmd";
                }
            }

            if ($pod instanceof HasJsDependencies) {
                $jsCommands = array_merge($jsCommands, $pod->getJsDependencies($config));
            }

            if ($pod instanceof HasLifecycleHooks) {
                $pod->onPostInstall($projectPath, $config);
            }
        }

        // Env values apply to every framework; the rest is PHP-only.
        if (! ($config->framework ?? AppFramework::LARAVEL)->isPhp()) {
            return;
        }

        // PHP
        if (! empty($composerPackages) || ! empty($artisanCommands)) {
            $this->laraKubeInfo('Installing PHP requirements...');

            $phpCommands = [];
            $noScripts = $config->isScaffolding ? '' : ' --no-scripts';

            if (! empty($composerPackages)) {
                $uniquePackages = array_unique($composerPackages);
                $phpCommands[] = 'composer require '.implode(' ', $uniquePackages).' --with-all-dependencies --ignore-platform-reqs'.$noScripts;
                $phpCommands[] = 'php artisan package:discover --ansi';
            }

            foreach ($artisanCommands as $cmd) {
                $phpCommands[] = $cmd;
            }

            // Inject a safe environment for Artisan commands to prevent connection errors on boot
            $safeEnv = '-e REDIS_CLIENT=null -e CACHE_STORE=array -e SESSION_DRIVER=array -e DB_CONNECTION=sqlite';
            $this->runInContainer(implode(' && ', $phpCommands), $projectPath, envs: $safeEnv);
        }

        // JS
        if (! empty($jsCommands)) {
            $this->laraKubeInfo('Installing JS packages and building assets...');
            // getPackageManager(), not the raw nullable property: a command that
            // never prompted for one (statamic:new, wordpress:new — only
            // gatherConfig() asks) leaves it null, and this fataled the moment a
            // component contributed any JS. The accessor defaults to npm.
            $js = array_merge($jsCommands, [$config->getPackageManager()->buildCommand()]);

            $this->runJsInContainer($config, $projectPath, implode(' && ', $js));
        }
    }

    /**
     * Runs JS tooling for a project. Once the project image is built it has Node; before the first build
     * (a new app being scaffolded) there is none, so the builder image `new` already pulled is used, or
     * the plain base image with Node added first.
     */
    protected function runJsInContainer(ConfigData $config, string $projectPath, string $command): void
    {
        $manager = $config->getPackageManager();
        $ownCopy = HostNodeModules::containerNeedsOwnCopy($projectPath, $manager);
        $volume = $ownCopy ? HostNodeModules::OWN_COPY : '';
        if ($ownCopy) {
            $command = $manager->installCommand().' && '.$command;
        }

        $this->runJsCommand($config, $projectPath, $command, $volume);

        // The container's copy is gone, so add the new packages to this computer's folder too.
        if ($ownCopy && ! HostNodeModules::isMissing($projectPath) && HostNodeModules::canInstallHere($manager)) {
            $this->runStreaming('cd '.escapeshellarg($projectPath).' && '.$manager->installCommand());
        }
    }

    private function runJsCommand(ConfigData $config, string $projectPath, string $command, string $volume): void
    {
        if ($this->imageExists(basename($projectPath).':local')) {
            $this->runInContainer($command, $projectPath, 'php', envs: $volume);

            return;
        }

        $builder = BuilderImage::php($config->getPhpVersion()->value);

        if ($builder !== null && $this->imageExists($builder)) {
            $this->runInContainer($command, $projectPath, 'php', envs: $volume, image: $builder);

            return;
        }

        $base = $config->getPhpImage(true);
        $this->runInContainer($this->getNodeInstallationCommand($base).' && '.$command, $projectPath, 'php', envs: $volume, image: $base);
    }
}
