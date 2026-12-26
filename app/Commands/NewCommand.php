<?php

namespace App\Commands;

use App\Contracts\HasLifecycleHooks;
use App\Data\ConfigData;
use App\Enums\AppFramework;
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
use App\Services\Scaffolding\BuilderImage;
use App\Services\Scaffolding\HostLaravelCli;
use App\Services\Scaffolding\StackDownloads;
use App\Traits\CheckPrerequisites;
use App\Traits\GathersInfrastructureConfig;
use App\Traits\GeneratesProjectInfrastructure;
use App\Traits\HasConsoleInteraction;
use App\Traits\InteractsWithArchitecturalEngine;
use App\Traits\InteractsWithDocker;
use App\Traits\InteractsWithDynamicOptions;
use App\Traits\InteractsWithPlex;
use App\Traits\InteractsWithProjectConfig;
use App\Traits\LaraKubeOutput;
use App\Traits\RequiresFlagsWhenNonInteractive;
use App\Traits\StreamsProcessOutput;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Str;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\info;
use function Laravel\Prompts\select;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\table;
use function Laravel\Prompts\text;

use LaravelZero\Framework\Commands\Command;
use Random\RandomException;
use RuntimeException;
use Symfony\Component\Console\Input\InputOption;

class NewCommand extends Command
{
    use CheckPrerequisites, GathersInfrastructureConfig, GeneratesProjectInfrastructure, HasConsoleInteraction, InteractsWithArchitecturalEngine, InteractsWithDocker, InteractsWithDynamicOptions, InteractsWithPlex, InteractsWithProjectConfig, LaraKubeOutput, RequiresFlagsWhenNonInteractive, StreamsProcessOutput;

    /**
     * Native `laravel new` PHP options (Laravel CLI, e.g. v0.5.2), declared here so Symfony
     * can BIND them. ignoreValidationErrors() alone is not enough: binding
     * aborts at the first unknown option, so `larakube new --teams myapp`
     * would silently lose `myapp` (and any later flag like --fast) and fall
     * into the name prompt — a hard NonInteractiveValidationException under
     * --no-interaction. Options the architectural enums already register
     * (--react, --vue, --npm, …) are skipped at add time; value-taking
     * options are marked so their values are consumed correctly.
     *
     * Deliberately absent: `--database`. That name already belongs to
     * LaraKube CLI semantics (CacheDriver/SearchDriver's boolean "use the
     * database as this driver" flag), and database selection for the app
     * itself goes through the per-driver flags (--mysql, --pgsql, …) —
     * runLaravelNew() always scaffolds with --database=sqlite and
     * reconfigures afterwards.
     *
     * Parity with the Laravel CLI: only flags the CLI actually supports are
     * forwarded. The old installer v5 flags (--dev, --git, --branch, --github,
     * --organization, --pnpm, --bun, --yarn) are intentionally not forwarded.
     *
     * @var array<string, int>
     */
    private const LARAVEL_NEW_OPTIONS = [
        'react' => InputOption::VALUE_NONE,
        'svelte' => InputOption::VALUE_NONE,
        'vue' => InputOption::VALUE_NONE,
        'livewire' => InputOption::VALUE_NONE,
        'livewire-class-components' => InputOption::VALUE_NONE,
        'workos' => InputOption::VALUE_NONE,
        'teams' => InputOption::VALUE_NONE,
        'no-authentication' => InputOption::VALUE_NONE,
        'pest' => InputOption::VALUE_NONE,
        'phpunit' => InputOption::VALUE_NONE,
        'npm' => InputOption::VALUE_NONE,
        'no-node' => InputOption::VALUE_NONE,
        'boost' => InputOption::VALUE_NONE,
        'no-boost' => InputOption::VALUE_NONE,
        'using' => InputOption::VALUE_OPTIONAL,
        'force' => InputOption::VALUE_NONE,
    ];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'new {name? : The name of the app}
                            {--fast : Skip the LaraKube wizard and use ideal defaults}
                            {--email= : Email for Let\'s Encrypt certificates (skips the email prompt)}
                            {--no-plex : Skip Plex Commons auto-provisioning and use self-hosted databases}
                            {--php : Scaffold a Laravel PHP application}
                            {--go : Scaffold a Laravel Go application}
                            {--rust : Scaffold a Laravel Rust application}
                            {--container : Create a Go or Rust app in the builder container, even when its tools are on this computer}';

    /**
     * The console command description.
     */
    protected $description = 'Create a new Laravel application with a custom Kubernetes architecture';

    /**
     * Execute the console command.
     *
     * @throws RandomException
     */
    public function handle(): int
    {
        $this->renderHeader();
        $this->plexContext = null;

        $projectPath = getcwd();

        // 1. Nesting Protection
        if (file_exists("$projectPath/.larakube.json")) {
            $this->newLine();
            $this->warn(' ⚠ NESTING WARNING: You are already inside a LaraKube CLI project.');
            $this->line('   Running "new" here will create a nested project structure.');
            $this->newLine();

            if (! confirm('Are you sure you want to proceed with a nested project?')) {
                $this->laraKubeInfo('Action cancelled to prevent project nesting.');

                return 0;
            }

            $this->logActivity('Project nesting warning ignored', ['action' => 'new'], $projectPath);
        }

        if (! $this->checkPrerequisites(false)) {
            return 1;
        }

        $inputName = $this->argument('name') ?? text(
            label: 'What is the name of your app?',
            placeholder: 'my-laravel-app',
            required: true,
            validate: fn (string $value) => match (true) {
                strtolower($value) === 'console' => 'The name "console" is reserved for the LaraKube Console.',
                default => null,
            },
        );

        // Language selection (PHP, Go, Rust) — required for headless runs. It
        // comes first so the flag defaults below know the framework.
        $language = $this->selectLanguage();
        $base = new ConfigData;
        $base->framework = match ($language) {
            'go' => AppFramework::LARAVEL_GO,
            'rust' => AppFramework::LARAVEL_RUST,
            default => AppFramework::LARAVEL,
        };

        $config = $this->buildConfigFromFlags($base);
        $config->setIsScaffolding(true);

        $config->framework = match ($language) {
            'go' => AppFramework::LARAVEL_GO,
            'rust' => AppFramework::LARAVEL_RUST,
            default => AppFramework::LARAVEL,
        };
        if (! $this->configureDatabaseForFramework($config)) {
            return 1;
        }

        if (! $this->applyEmailOption($config)) {
            return 1;
        }

        if ($language === 'php') {
            $config = $this->gatherConfig($config);
        }

        if ($this->input->isInteractive()) {
            $this->showStackDownloads($config);
        }

        // Preserve framework chosen by language selection.
        $config->framework = match ($language) {
            'go' => AppFramework::LARAVEL_GO,
            'rust' => AppFramework::LARAVEL_RUST,
            default => AppFramework::LARAVEL,
        };

        // Architectural Guard: FrankenPHP + SQLite (PHP only)
        if ($config->framework === AppFramework::LARAVEL
            && $config->getServerVariation() === ServerVariation::FRANKENPHP
            && in_array(DatabaseDriver::SQLITE, $config->getDatabases())) {
            $this->laraKubeError('Architectural Incompatibility Detected:');
            $this->line('  FrankenPHP keeps persistent workers that lock SQLite files, causing issues for other pods.');
            $this->newLine();

            if (confirm('Would you like to switch to MySQL instead?', true)) {
                $config->setDatabases([DatabaseDriver::MYSQL]);
            } else {
                $this->laraKubeInfo('Action cancelled. Please choose a different database or server.');

                return 1;
            }
        }
        $config->setName(Str::slug($inputName));

        $appName = $config->getName();
        $projectPath .= "/$appName";

        $config->setPath($projectPath, true);
        // Environments are opt-in: a fresh project starts with `local` only.
        // Cloud environments (production, staging, …) are created on demand
        // via `larakube env` or `cloud:configure`.
        $config->setEnvironments(['local']);

        $this->laraKubeInfo("Scaffolding architectural masterpiece: $appName...");

        // Run "laravel new" command. Plex is joined AFTER scaffolding, not
        // before: provisioning here would run against a project directory that
        // does not exist yet, so the installer's own fresh .env would overwrite
        // any Commons wiring anyway (see the plex:join call below).
        $this->runLaravelNew($inputName, $config);

        if (! is_dir($projectPath)) {
            $this->laraKubeError('Failed to create Laravel application.');

            return 1;
        }

        if ($config->framework === AppFramework::LARAVEL_GO || $config->framework === AppFramework::LARAVEL_RUST) {
            $this->ensureLaravelCliAppKey($projectPath);
        }

        $scaffolded = $this->withSpin('Orchestrating infrastructure manifests...', function () use ($config): void {
            $this->orchestrateProjectScaffolding($config, buildImage: false);

            if ($config->id) {
                $this->logToConsole($config->id, 'new', 'New architectural masterpiece created', [
                    'name' => $config->getName(),
                    'blueprints' => $config->getBlueprints(),
                    'server' => $config->getServerVariation()?->value,
                ]);
            }
        });

        if (! $scaffolded) {
            $this->laraKubeError("Failed to orchestrate infrastructure manifests for {$appName}.");

            return 1;
        }

        // Join the Commons through plex:join itself rather than reimplementing
        // it here. plex:join is the one path that writes the tenant .env AND
        // sets `managed` (which is what the manifest generator honours when it
        // decides to skip a self-hosted Deployment) and then regenerates the
        // manifests. Setting only `plex` here — as this command used to — left
        // a provisioned Commons tenant nobody used while the app kept talking
        // to its own pods.
        if (! $this->option('no-plex')) {
            $this->joinPlexCommons($config, $projectPath);

            // plex:join rewrote the blueprint; what is printed below must be
            // read from it, not from the config as it was before the join.
            $config = ConfigData::loadFromFile($projectPath);
        }

        $this->laraKubeInfo("Project $appName created successfully!");

        // Register with Console
        $this->registerWithConsole([
            'uuid' => $config->id,
            'name' => $appName,
            'path' => $projectPath,
            'blueprints' => $config->getBlueprints(), // Note: I should check if ConfigData has a getter for array or just use raw property if accessible
            'config' => $config->toArray(),
        ]);

        $this->newLine();
        // Only offered to a person: a scripted run (the desktop app, CI) must
        // not have a local cluster started for it by a defaulted answer.
        if ($this->input->isInteractive() && confirm('Would you like to start your application now with `larakube up`?', true)) {
            chdir($projectPath);

            return $this->call('up');
        }

        info('First, start your application:');
        $this->line("  cd {$appName} && larakube up");
        $this->newLine();
        $this->line('  <fg=gray>Ready to deploy? Create a cloud environment first:</>');
        $this->line('  <fg=yellow>larakube env production</> <fg=gray>(or</> <fg=yellow>larakube cloud:configure</><fg=gray>)</>');

        // Collect instructions from all components
        $allInstructions = [];
        foreach ($config->getComponents() as $component) {
            // Skip Commons-backed components: plex:join already created their
            // bucket and database, so the walkthrough would name ones the app never uses.
            if ($component instanceof HasLifecycleHooks && ! $config->isPlexBacked($component, 'local')) {
                $allInstructions = array_merge($allInstructions, $component->getPostInstallInstructions($config));
            }
        }

        if (! empty($allInstructions)) {
            $this->newLine();
            $this->warn('Then, perform these one-time architectural steps:');
            foreach ($allInstructions as $line) {
                $this->line("  $line");
            }
        }

        $this->renderStarPrompt();

        return 0;
    }

    /**
     * Define the command's schedule.
     */
    public function schedule(Schedule $schedule): void
    {
        // $schedule->command(static::class)->everyMinute();
    }

    /**
     * Whether `laravel new` gets the terminal (`docker run -it`) to ask its own
     * questions. `-t` fails outright without a TTY on stdin, so a headless run
     * (LaraKube Desktop, CI) gets a plain container and a non-interactive
     * installer instead. Free of globals so it can be tested directly.
     */
    public function installerCanPrompt(bool $noInteraction, bool $hasTty): bool
    {
        return $hasTty && ! $noInteraction;
    }

    /**
     * Declare every flag `laravel new` understands (so binding completes and
     * the name argument + later flags parse), and still ignore validation
     * errors as a forward-compatibility net for installer flags added after
     * this list was written.
     */
    protected function configure(): void
    {
        $this->ignoreValidationErrors();
        $this->addArchitecturalOptions();

        foreach (self::LARAVEL_NEW_OPTIONS as $name => $mode) {
            if (! $this->getDefinition()->hasOption($name)) {
                $this->addOption(name: $name, mode: $mode, description: "Forwarded to 'laravel new'");
            }
        }
    }

    protected function runLaravelNew($inputName, ConfigData $config): void
    {
        $appName = $config->getName();
        $projectPath = $config->getPath();

        // Language-specific setup
        $isPhp = $config->framework === AppFramework::LARAVEL;
        $isGo = $config->framework === AppFramework::LARAVEL_GO;
        $isRust = $config->framework === AppFramework::LARAVEL_RUST;

        $language = $isGo ? 'go' : ($isRust ? 'rust' : 'php');

        // Skip LaraKube-specific flags (Dynamic from Enums)
        $larakubeFlags = array_merge(
            ['fast', 'force', 'no-interaction', 'no-plex', 'email', 'php', 'go', 'rust', 'container', 'cache', 'sessions'],
            Blueprint::getCommandOptions(),
            array_column(CacheDriver::getCommandOptionArrays(), 'name'),
            DeploymentStrategy::getCommandOptions(),
            ServerVariation::getCommandOptions(),
            OperatingSystem::getCommandOptions(),
            PackageManager::getCommandOptions(),
            FrontendStack::getCommandOptions(),
            PhpVersion::getCommandOptions(),
            DatabaseDriver::getCommandOptions(),
            LaravelFeature::getCommandOptions(),
            StorageDriver::getCommandOptions(),
            SearchDriver::getCommandOptions(),
        );

        // Filter out LaraKube flags AND the project name to forward only native Laravel flags
        $extraArgs = array_filter(array_slice($_SERVER['argv'], 2), function ($arg) use ($inputName, $larakubeFlags) {
            // Skip if it's the original project name argument
            if ($inputName && $arg === $inputName) {
                return false;
            }

            if (str_starts_with($arg, '--')) {
                return ! in_array(strtok(ltrim($arg, '-'), '='), $larakubeFlags);
            }

            // Keep any other positional arguments or unknown flags (to be safe)
            return true;
        });

        // Add Frontend Stack (the Laravel CLI accepts starter-kit flags; LaraKube owns package-manager choice).
        if ($frontendFlag = $config->getFrontend()?->getOptionFlag()) {
            $extraArgs[] = $frontendFlag;
        }

        // Language-specific scaffolding flags
        if ($isPhp) {
            // Always disable Boost during scaffolding (handled by orchestration) and avoid interactive npm prompts.
            $extraArgs[] = '--no-boost';
            $extraArgs[] = '--no-node';

            // Always scaffold with sqlite first to ensure migrations succeed without a running database;
            // LaraKube pre-provisions Plex database/redis/S3 and reconfigures .env during orchestration.
            $extraArgs[] = '--database=sqlite';
        }

        $interactive = $this->installerCanPrompt((bool) $this->option('no-interaction'), ! app()->runningUnitTests() && stream_isatty(STDIN));

        if (! $isPhp && ! $this->option('container') && HostLaravelCli::canCreate($language)) {
            $this->laraKubeInfo('Creating the app with the Laravel CLI on this computer...');
            $command = HostLaravelCli::command(dirname($projectPath), $appName, $language, array_values($extraArgs));
            $exitCode = $interactive ? $this->runInteractive($command) : $this->runStreaming($command);

            if ($exitCode !== 0 && is_dir($projectPath)) {
                $this->laraKubeWarn('The Laravel CLI stopped with an error (shown above), so the app may not compile yet.');
            }

            return;
        }

        $builder = $this->selectBuilderImage($config, $language);
        $prebuilt = false;

        if ($builder !== null) {
            $this->laraKubeInfo("Pulling builder image: $builder...");
            $pull = $this->pullImage($builder);
            $prebuilt = $pull->successful();

            if (! $prebuilt) {
                $this->laraKubeWarn('Could not pull the prebuilt builder image ('.BuilderImage::pullFailure($pull->errorOutput()).'); setting one up from the base image instead.');
            }
        }

        if ($prebuilt) {
            $image = $builder;
        } else {
            $fallbackImage = $isPhp ? $config->getPhpImage(true) : ($isGo ? 'docker.io/library/golang:1.27-bookworm' : 'docker.io/library/rust:1.100-bookworm');
            $this->laraKubeInfo("Pulling builder image: $fallbackImage...");
            $this->pullImage($fallbackImage);
            $image = $fallbackImage;
        }

        $runtime = $this->containerRuntime();

        $extraFlags = implode(' ', $extraArgs);
        $ttyFlag = $interactive ? '-it ' : '';

        $baseDir = dirname($projectPath);
        $script = BuilderImage::laravelNewScript($prebuilt, $appName, $extraFlags, $language);

        $workdir = $isPhp ? '/var/www/html' : '/app';
        $cmd = "$runtime run --rm {$ttyFlag}-v $baseDir:$workdir --workdir $workdir ".BuilderImage::cacheArguments($language)." -e COMPOSER_ALLOW_SUPERUSER=1 -e SHOW_WELCOME_MESSAGE=false --user root $image ".
               "sh -c '$script'";

        $this->runInteractive($cmd);

        // Hand ownership of the scaffolded project back to the host user. Done in a SEPARATE,
        // non-interactive container — not chained inside the -it run above, where the chown
        // could silently no-op (notably on WSL) and leave a root-owned project you'd need
        // sudo to manage. Uses the host user's real uid/gid (see InteractsWithDocker::hostUid).
        if (is_dir($projectPath)) {
            $uid = $this->hostUid();
            $gid = $this->hostGid();
            $this->runStreaming("$runtime run --rm -v $baseDir:$workdir --user root -e SHOW_WELCOME_MESSAGE=false $image chown -R {$this->containerChownSpec($uid, $gid)} $workdir/$appName");
        }
    }

    protected function configureDatabaseForFramework(ConfigData $config): bool
    {
        $framework = $config->framework;
        if (! $framework?->usesDatabaseUrl()) {
            return true;
        }

        $databases = array_values($config->getDatabases());
        if (count($databases) > 1) {
            $this->laraKubeError("{$framework->getLabel()} connects to one database through DATABASE_URL. Choose one database flag.");

            return false;
        }

        $database = $databases[0] ?? DatabaseDriver::POSTGRESQL;
        if (! in_array($database, $framework->supportedDatabaseDrivers(), true)) {
            $this->laraKubeError("{$framework->getLabel()} does not support the {$database->getLabel()} database driver.");

            return false;
        }

        // The one database is the primary; none is left in the extras list,
        // where env sync would write a second, self-hosted connection.
        $config->setDatabases([]);
        $config->setDatabase($database);

        return true;
    }

    /**
     * Select the appropriate builder image for the given language.
     */
    private function selectBuilderImage(ConfigData $config, string $language): ?string
    {
        return match ($language) {
            'go' => BuilderImage::go('1.27'),
            'rust' => BuilderImage::rust('1.100'),
            default => BuilderImage::php($config->getPhpVersion()->value),
        };
    }

    private function ensureLaravelCliAppKey(string $projectPath): void
    {
        $envPath = "{$projectPath}/.env";
        if (! is_file($envPath)) {
            $examplePath = "{$projectPath}/.env.example";
            if (! is_file($examplePath)) {
                throw new RuntimeException('The Laravel CLI scaffold did not create an .env or .env.example file.');
            }

            if (! copy($examplePath, $envPath)) {
                throw new RuntimeException('Could not create .env from .env.example.');
            }
        }

        $existingKey = $this->readDotEnv($envPath)['APP_KEY'] ?? '';
        if ($existingKey !== '' && $existingKey !== 'base64:') {
            return;
        }

        $this->syncEnvFile($projectPath, [
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
        ]);
    }

    /**
     * Select the Laravel language (PHP, Go, or Rust).
     * In headless mode, a language flag is required.
     */
    private function selectLanguage(): string
    {
        $php = $this->option('php');
        $go = $this->option('go');
        $rust = $this->option('rust');

        $given = array_filter(['php' => $php, 'go' => $go, 'rust' => $rust], fn ($value) => (bool) $value);
        if (count($given) > 1) {
            $this->laraKubeError('Only one of --php, --go, --rust may be given.');

            throw new \Symfony\Component\Console\Exception\RuntimeException('Only one of --php, --go, --rust may be given.');
        }

        if (count($given) === 1) {
            return array_key_first($given);
        }

        if (! $this->input->isInteractive()) {
            throw new \App\Exceptions\MissingFlagException(
                flag: 'php|go|rust',
                purpose: 'choose the Laravel language to scaffold',
                example: 'larakube new my-app --go --no-interaction',
            );
        }

        // Interactive: ask the user.
        return select(
            label: 'Which Laravel language would you like?',
            options: [
                'php' => 'Laravel (PHP)',
                'go' => 'Laravel Go (Go)',
                'rust' => 'Laravel Rust (Rust)',
            ],
            default: 'php',
        );
    }

    /** What the chosen services download the first time they run, with sizes read from the registry. */
    private function showStackDownloads(ConfigData $config): void
    {
        $rows = spin(fn (): array => app(StackDownloads::class)->for($config), 'Checking how much your services download...');

        if ($rows === []) {
            return;
        }

        $known = array_filter(array_column($rows, 'bytes'), is_int(...));

        table(
            headers: ['Service', 'Image', 'Download'],
            rows: [
                ...array_map(static fn (array $row): array => [$row['service'], $row['image'], $row['bytes'] === null ? '-' : StackDownloads::megabytes($row['bytes'])], $rows),
                ...($known === [] ? [] : [['Total', '', StackDownloads::megabytes((int) array_sum($known))]]),
            ],
        );
        $this->line('  <fg=gray>Downloaded once, the first time each service runs on this machine. A service this machine already shares between projects is not downloaded again.</>');
        $this->newLine();
    }
}
