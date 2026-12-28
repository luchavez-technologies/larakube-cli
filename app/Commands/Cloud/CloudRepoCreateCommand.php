<?php

namespace App\Commands\Cloud;

use App\Data\ConfigData;
use App\Enums\LaravelFeature;
use App\Enums\PackageManager;
use App\Services\Scaffolding\InstallerCommand;
use App\Traits\EmitsJsonOutput;
use App\Traits\LaraKubeOutput;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use LaraKube\Frameworks\Framework;
use LaraKube\Frameworks\Frameworks;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Throwable;

/**
 * Makes a new app for LaraKube Cloud and pushes it to an empty GitHub repo. It runs the official
 * installer that `larakube new` and `larakube statamic:new` hand off to, in place, so it must run in a
 * builder image, where the installers are. The app is the installer's own output; the LaraKube files
 * are added when the repo is set up for publishing.
 */
class CloudRepoCreateCommand extends Command
{
    use EmitsJsonOutput, LaraKubeOutput;

    /**
     * This command is a Laravel app too, and the app it makes runs `artisan` while it is installed.
     * Its own settings are taken out of the installer's environment, so the new app never reads them.
     *
     * @var array<string, false>
     */
    private const array OWN_SETTINGS = [
        'APP_ENV' => false, 'APP_DEBUG' => false, 'APP_KEY' => false,
        'LARAVEL_STORAGE_PATH' => false, 'VIEW_COMPILED_PATH' => false,
        'APP_CONFIG_CACHE' => false, 'APP_SERVICES_CACHE' => false, 'APP_PACKAGES_CACHE' => false,
        'APP_ROUTES_CACHE' => false, 'APP_EVENTS_CACHE' => false,
    ];

    protected $signature = 'cloud:repo:create
        {--framework= : A framework whose installer is in a builder image, such as laravel or statamic}
        {--name= : The app\'s name, which is also its folder}
        {--kit= : A starter kit the installer offers; vendor/package for Statamic}
        {--features= : What the app starts with besides the installer choices, as names with commas between them}
        {--repo= : The empty GitHub repo to push to, as owner/name}
        {--branch=main : The branch to push}
        {--token-file= : A file holding a GitHub token that may push to the repo}
        {--author-name= : Who the first commit is by}
        {--author-email= : Their email}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Make a new app with its official installer and push it to a GitHub repo, for LaraKube Cloud';

    public function handle(): int
    {
        if ($this->option('json')) {
            $this->enableJsonMode();
        }

        $token = '';
        $work = null;

        try {
            $framework = (string) $this->option('framework');
            $name = (string) $this->option('name');
            $repo = (string) $this->option('repo');
            $branch = (string) $this->option('branch');
            $installer = $this->installer($framework, $name, $this->option('kit') === null ? null : (string) $this->option('kit'));

            if (preg_match('#^[A-Za-z0-9-]+/[A-Za-z0-9._-]+$#', $repo) !== 1) {
                throw new InvalidArgumentException('Pass --repo=<owner>/<name>.');
            }
            if (preg_match('#^[A-Za-z0-9._/-]+$#', $branch) !== 1 || str_contains($branch, '..')) {
                throw new InvalidArgumentException("{$branch} is not a branch name.");
            }
            foreach (['author-name', 'author-email'] as $option) {
                if (trim((string) $this->option($option)) === '') {
                    throw new InvalidArgumentException("Pass --{$option}.");
                }
            }

            $tokenFile = (string) $this->option('token-file');
            $token = is_file($tokenFile) ? trim((string) file_get_contents($tokenFile)) : '';
            if ($token === '') {
                throw new InvalidArgumentException('Pass --token-file with a GitHub token that may push to the repo.');
            }

            $features = $this->features($framework);
            $this->requireInstaller($installer);

            $this->laraKubeInfo('Making the app with its official installer. This takes a few minutes...');
            $work = sys_get_temp_dir().'/larakube-new-'.bin2hex(random_bytes(6));
            File::ensureDirectoryExists($work, 0700);

            $made = Process::path($work)->timeout(1800)
                ->env(['COMPOSER_ALLOW_SUPERUSER' => '1', 'SHOW_WELCOME_MESSAGE' => 'false', 'CI' => '1', ...self::OWN_SETTINGS])
                ->run($installer, $this->progress(...));
            $app = "{$work}/{$name}";

            if (! $made->successful() || ! is_dir($app)) {
                throw new RuntimeException('The installer did not make the app. '.$this->lastLines($made->output().$made->errorOutput()));
            }

            $this->installFeatures($app, $name, $features);
            $this->installBrowserPackages($app);
            $this->laraKubeInfo("Putting the app in {$repo}...");

            $commit = $this->push($app, $repo, $branch, $token);
        } catch (Throwable $e) {
            $this->jsonOutput(['success' => false, 'error' => $token === '' ? $e->getMessage() : str_replace($token, '***', $e->getMessage())]);

            return self::FAILURE;
        } finally {
            if ($work !== null) {
                File::deleteDirectory($work);
            }
        }

        $this->jsonOutput(['success' => true, 'repository' => $repo, 'branch' => $branch, 'commit' => $commit, 'framework' => $framework]);
        if (! $this->option('json')) {
            $this->laraKubeInfo("{$name} is in {$repo}.");
        }

        return self::SUCCESS;
    }

    /**
     * The installer command for this framework, as `larakube new` and `larakube statamic:new` build it.
     * What a framework is made with comes from its definition in the shared frameworks package.
     */
    private function installer(string $framework, string $name, ?string $kit): string
    {
        $definition = (app()->bound(Frameworks::class) ? app(Frameworks::class) : new Frameworks)->find($framework);
        if ($definition?->builder === null) {
            throw new InvalidArgumentException('Pass --framework with a framework whose installer is in a builder image.');
        }
        if (($problem = Framework::invalidAppName($name)) !== null) {
            throw new InvalidArgumentException($problem);
        }

        if ($definition->scaffoldCommand === 'statamic:new') {
            if ($kit !== null && preg_match('#^[a-z0-9]([a-z0-9._-]*[a-z0-9])?/[a-z0-9]([a-z0-9._-]*[a-z0-9])?$#', $kit) !== 1) {
                throw new InvalidArgumentException('A Statamic starter kit is named vendor/package.');
            }

            return InstallerCommand::statamic($name, $kit);
        }

        if ($definition->laravelCliFlag === null) {
            throw new InvalidArgumentException("{$definition->label} has no installer this command can run yet.");
        }
        if ($kit !== null && ! array_key_exists($kit, $definition->kits)) {
            throw new InvalidArgumentException($definition->kits === []
                ? "{$definition->label} has no starter kits."
                : "A {$definition->label} starter kit is one of: ".implode(', ', array_keys($definition->kits)).'.');
        }

        // No developer's computer follows this job, so the installer installs and builds the
        // browser packages itself, which also writes the lock file the image build needs.
        $language = ltrim($definition->laravelCliFlag, '-');

        return InstallerCommand::laravel($name, $language, InstallerCommand::laravelFlags($language, $kit === null ? null : "--{$kit}", installsNode: true));
    }

    /**
     * The features asked for, each one that the framework's definition offers a new app.
     *
     * @return list<LaravelFeature>
     */
    private function features(string $framework): array
    {
        $asked = array_values(array_unique(array_filter(array_map(trim(...), explode(',', (string) $this->option('features'))))));
        $offered = app(Frameworks::class)->find($framework)->features ?? [];
        $features = [];

        foreach ($asked as $name) {
            $feature = LaravelFeature::tryFrom($name);
            if (! array_key_exists($name, $offered) || $feature === null) {
                throw new InvalidArgumentException($offered === []
                    ? "A new {$framework} app has no features to start with."
                    : "{$name} is not a feature a new {$framework} app can start with. Choose from: ".implode(', ', array_keys($offered)).'.');
            }
            $features[] = $feature;
        }

        return $features;
    }

    /**
     * Adds the chosen features to the new app, as `larakube new` does after the installer: their
     * packages, then each one's own install command, then the browser packages they need.
     *
     * @param  list<LaravelFeature>  $features
     */
    private function installFeatures(string $app, string $name, array $features): void
    {
        if ($features === []) {
            return;
        }

        $this->laraKubeInfo('Adding '.implode(', ', array_map(fn (LaravelFeature $feature): string => $feature->getLabel(), $features)).'...');
        $config = new ConfigData(name: $name, path: $app);
        $packages = array_values(array_unique(array_merge(...array_map(fn (LaravelFeature $feature): array => $feature->getComposerDependencies($config), $features))));

        $steps = [];
        if ($packages !== []) {
            $steps[] = 'composer require '.implode(' ', array_map(escapeshellarg(...), $packages)).' --with-all-dependencies --ignore-platform-reqs --no-interaction';
        }
        foreach ($features as $feature) {
            foreach ($feature->getArtisanCommands($config) as $command) {
                $steps[] = "php artisan {$command} --no-interaction";
            }
        }
        array_walk($steps, fn (string $step) => $this->featureStep($app, $step));

        // Asked last: a feature chooses its browser packages from what the app holds by then.
        foreach ($features as $feature) {
            foreach ($feature->getJsDependencies($config) as $step) {
                $this->featureStep($app, $step);
            }
        }
    }

    private function featureStep(string $app, string $step): void
    {
        // The app has no database, cache or live-updates server here; its own commands must not look for one.
        $ran = Process::path($app)->timeout(900)
            ->env(['COMPOSER_ALLOW_SUPERUSER' => '1', 'CI' => '1', 'REDIS_CLIENT' => 'null', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'DB_CONNECTION' => 'sqlite', 'BROADCAST_CONNECTION' => 'log', ...self::OWN_SETTINGS])
            ->run($step, $this->progress(...));

        if (! $ran->successful()) {
            throw new RuntimeException('A feature could not be added. '.$this->lastLines($ran->output().$ran->errorOutput()));
        }
    }

    /**
     * An installer that leaves browser packages uninstalled leaves no lock file either, and the image
     * build installs from the lock file. On a developer's computer the LaraKube CLI installs them
     * when the app first starts; nothing follows this job, so it does that here.
     */
    private function installBrowserPackages(string $app): void
    {
        if (! is_file("{$app}/package.json")) {
            return;
        }

        if (PackageManager::detect($app) !== PackageManager::NPM || is_file("{$app}/package-lock.json")) {
            return;
        }

        $this->laraKubeInfo('Installing the browser packages...');
        $installed = Process::path($app)->timeout(900)->env(['CI' => '1', ...self::OWN_SETTINGS])->run(PackageManager::NPM->installCommand(), $this->progress(...));
        if (! $installed->successful()) {
            throw new RuntimeException('The browser packages could not be installed. '.$this->lastLines($installed->errorOutput()));
        }
    }

    private function requireInstaller(string $installer): void
    {
        foreach ([(string) strtok($installer, ' '), 'git'] as $needed) {
            if (! Process::run(['sh', '-c', 'command -v '.escapeshellarg($needed)])->successful()) {
                throw new RuntimeException("{$needed} is not installed here. This command runs in a LaraKube builder image.");
            }
        }
    }

    /** Commits the app as the installer left it and pushes it. Returns the commit. */
    private function push(string $app, string $repo, string $branch, string $token): string
    {
        // The token reaches git through its environment, so it is in no command line, no remote and no file.
        $git = fn (array $arguments, array $env = []) => Process::path($app)->timeout(300)->env([
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_AUTHOR_NAME' => (string) $this->option('author-name'),
            'GIT_AUTHOR_EMAIL' => (string) $this->option('author-email'),
            'GIT_COMMITTER_NAME' => (string) $this->option('author-name'),
            'GIT_COMMITTER_EMAIL' => (string) $this->option('author-email'),
            ...$env,
        ])->run(['git', '-c', 'safe.directory=*', ...$arguments]);

        // An installer that made a repository of its own starts over here, with one first commit.
        File::deleteDirectory("{$app}/.git");

        foreach ([['init', '-q', '-b', $branch], ['add', '-A'], ['commit', '-q', '-m', 'Start the app']] as $step) {
            $result = $git($step);
            if (! $result->successful()) {
                throw new RuntimeException('The app could not be committed. '.$this->lastLines($result->errorOutput()));
            }
        }

        $pushed = $git(['push', '-q', "https://github.com/{$repo}.git", "HEAD:refs/heads/{$branch}"], [
            'GIT_CONFIG_COUNT' => '1',
            'GIT_CONFIG_KEY_0' => 'http.https://github.com/.extraheader',
            'GIT_CONFIG_VALUE_0' => 'AUTHORIZATION: basic '.base64_encode("x-access-token:{$token}"),
        ]);
        if (! $pushed->successful()) {
            throw new RuntimeException("The app could not be pushed to {$repo}. ".$this->lastLines($pushed->errorOutput()));
        }

        return trim($git(['rev-parse', 'HEAD'])->output());
    }

    /**
     * Shows what the installer prints as it prints it. It goes to the error stream, which is the job's
     * log; the standard stream carries only the result. The token is not in the installer's hands.
     */
    private function progress(string $type, string $buffer): void
    {
        file_put_contents('php://stderr', $buffer);
    }

    private function lastLines(string $output): string
    {
        $plain = (string) preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', mb_scrub($output, 'UTF-8'));
        $lines = array_values(array_filter(array_map(trim(...), preg_split('/\R/u', $plain) ?: [])));

        return implode(' ', array_slice($lines, -4));
    }
}
