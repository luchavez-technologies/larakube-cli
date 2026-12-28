<?php

namespace App\Commands;

use App\Contracts\HasHiddenComponents;
use App\Enums\Blueprint;
use App\Enums\CacheDriver;
use App\Enums\DatabaseDriver;
use App\Enums\LaravelFeature;
use App\Enums\RenderDriver;
use App\Enums\SearchDriver;
use App\Enums\StorageDriver;
use App\Traits\GeneratesProjectInfrastructure;
use App\Traits\HasConsoleInteraction;
use App\Traits\InteractsWithDocker;
use App\Traits\InteractsWithDynamicOptions;
use App\Traits\InteractsWithProjectConfig;
use App\Traits\LaraKubeOutput;
use App\Traits\ManagesArchitecturalComponents;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\select;

use LaravelZero\Framework\Commands\Command;

class FeatureRemoveCommand extends Command
{
    use GeneratesProjectInfrastructure, HasConsoleInteraction, InteractsWithDocker, InteractsWithDynamicOptions, InteractsWithProjectConfig, LaraKubeOutput, ManagesArchitecturalComponents;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'feature:remove {items?* : The database(s), feature(s), blueprint(s), or storage to remove}
                            {--dry-run : Show what will be removed without making changes}';

    /**
     * The console command description.
     */
    protected $description = 'Remove architectural components (DB, Features, Storage, etc.)';

    /**
     * Command aliases for backwards compatibility.
     *
     * @var array<string>
     */
    protected $aliases = ['remove'];

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->renderHeader();

        if (! $this->isLaraKubeProject()) {
            return 1;
        }

        $projectPath = getcwd();
        $config = $this->getProjectConfig($projectPath);
        $selectedItems = $this->argument('items');

        // 1. Collect items from flags (Skipping hidden components to avoid "option does not exist" errors)
        foreach (DatabaseDriver::cases() as $case) {
            if ($case instanceof HasHiddenComponents && $case->isHidden($config)) {
                continue;
            }
            if ($this->option($case->value)) {
                $selectedItems[] = $case->value;
            }
        }
        foreach (LaravelFeature::cases() as $case) {
            if ($case instanceof HasHiddenComponents && $case->isHidden($config)) {
                continue;
            }
            if ($this->option($case->value)) {
                $selectedItems[] = $case->value;
            }
        }
        foreach (CacheDriver::cases() as $case) {
            if ($case instanceof HasHiddenComponents && $case->isHidden($config)) {
                continue;
            }
            if ($this->option($case->value)) {
                $selectedItems[] = $case->value;
            }
        }
        foreach (StorageDriver::cases() as $case) {
            if ($case instanceof HasHiddenComponents && $case->isHidden($config)) {
                continue;
            }
            if ($this->option($case->value)) {
                $selectedItems[] = $case->value;
            }
        }
        foreach (SearchDriver::cases() as $case) {
            if ($case instanceof HasHiddenComponents && $case->isHidden($config)) {
                continue;
            }
            if ($this->option($case->value)) {
                $selectedItems[] = $case->value;
            }
        }
        foreach (Blueprint::cases() as $case) {
            if ($case === Blueprint::LARAVEL) {
                continue;
            }
            if ($this->option($case->value)) {
                $selectedItems[] = $case->value;
            }
        }

        if (empty($selectedItems)) {
            $this->laraKubeInfo('Welcome to the De-Architectural Wizard.');

            $options = [];
            if ($config->isLaravel()) {
                $options['blueprint'] = 'Specialized Blueprint';
            }
            $options['database'] = 'Database Engine';
            $options['cache'] = 'Cache Driver';
            if ($config->isLaravel()) {
                $options['feature'] = 'Laravel Feature';
            }
            $options['storage'] = 'Object Storage';
            if ($config->isPhp()) {
                $options['extension'] = 'PHP Extension';
            }

            $type = select(
                label: 'What would you like to remove?',
                options: $options,
            );

            if ($type === 'extension') {
                $current = $config->getAdditionalExtensions();
                if (empty($current)) {
                    $this->laraKubeInfo('No additional PHP extensions installed.');

                    return 0;
                }
                $selected = multiselect(label: 'Select extensions to remove:', options: array_combine($current, $current), required: true);

                foreach ($selected as $ext) {
                    $this->call('ext:remove', ['extension' => $ext]);
                }

                return 0;
            }

            if ($type === 'blueprint') {
                $current = array_map(fn ($b) => $b->value, $config->getBlueprints());
                if (empty($current)) {
                    $this->laraKubeInfo('No specialized blueprints installed.');

                    return 0;
                }
                $selectedItems = multiselect(label: 'Select blueprints to remove:', options: array_combine($current, $current), required: true);
            }

            if ($type === 'database') {
                $current = array_map(fn ($d) => $d->value, $config->getDatabases());
                $selectedItems = multiselect(label: 'Select databases to remove:', options: array_combine($current, $current), required: true);
            }

            if ($type === 'cache') {
                $current = array_map(fn ($d) => $d->value, $config->getCacheDrivers());
                $selectedItems = multiselect(label: 'Select cache drivers to remove:', options: array_combine($current, $current), required: true);
            }

            if ($type === 'feature') {
                $current = array_map(fn ($f) => $f->value, $config->getFeatures());
                $selectedItems = multiselect(label: 'Select features to remove:', options: array_combine($current, $current), required: true);
            }

            if ($type === 'storage') {
                $current = array_map(fn ($s) => $s->value, $config->getObjectStorages());
                $selectedItems = multiselect(label: 'Select storage engines to remove:', options: array_combine($current, $current), required: true);
            }
        }

        $items = array_unique($selectedItems);
        $this->laraKubeInfo('Architectural Preview: Service Removal');
        foreach ($items as $item) {
            $this->line("  <fg=red>[REMOVE]</> {$item}");
        }

        if ($this->option('dry-run')) {
            return 0;
        }
        if (! $this->option('no-interaction') && ! confirm('Apply these architectural removals?', true)) {
            return 0;
        }

        foreach ($items as $item) {
            $database = DatabaseDriver::tryFrom($item);
            if ($database) {
                $this->removeDatabase($database, $config);

                continue;
            }

            $cache = CacheDriver::tryFrom($item);
            if ($cache) {
                $this->removeCache($cache, $config);

                continue;
            }

            $feature = LaravelFeature::tryFrom($item);
            if ($feature) {
                $this->removeFeature($feature, $config);

                continue;
            }

            $storage = StorageDriver::tryFrom($item);
            if ($storage) {
                $this->removeStorage($storage, $config);

                continue;
            }

            if (RenderDriver::fromFeature($item)) {
                $this->removeBrowser($config);

                continue;
            }

            $blueprint = Blueprint::tryFrom($item);
            if ($blueprint) {
                $this->removeBlueprint($blueprint, $config);
            }
        }

        $this->withSpin('Updating infrastructure DNA...', function () use ($config) {
            $this->saveProjectConfig($config->getPath(), $config);
            $this->orchestrateProjectScaffolding($config, false, false);
            if ($config->id) {
                $this->logToConsole($config->id, 'remove', 'Architectural components removed');
            }

            return true;
        });

        $this->laraKubeInfo('Removal complete. Please run "larakube up" to sync the cluster.');

        return 0;
    }

    /**
     * Configure the command to ignore validation errors so we can forward arbitrary flags.
     */
    protected function configure(): void
    {
        $this->ignoreValidationErrors();
        $this->addArchitecturalOptions();
    }
}
