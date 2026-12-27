<?php

namespace App\Commands\Cloud;

use App\Commands\App\AppPackageCommand;
use App\Data\ConfigData;
use App\Enums\AppFramework;
use App\Enums\LaravelFeature;
use App\Services\Onboarding\FormatterIgnores;
use App\Services\Onboarding\PublishEnvironment;
use App\Services\Onboarding\RepoAnswers;
use App\Services\Onboarding\RepoQuestions;
use App\Services\Onboarding\RepoSnapshot;
use App\Traits\EmitsJsonOutput;
use App\Traits\GeneratesProjectInfrastructure;
use App\Traits\LaraKubeOutput;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Throwable;

/**
 * The files that make a repo a LaraKube app, for the pull request LaraKube Cloud opens: the blueprint,
 * the production image and the workflow that publishes it. They come from the same code as `larakube init`.
 *
 * A repo that already has a blueprint only gets what publishing still needs, and keeps every file it has.
 */
class CloudRepoFilesCommand extends Command
{
    use EmitsJsonOutput, GeneratesProjectInfrastructure, LaraKubeOutput;

    private const string WORKFLOW = '.github/workflows/larakube-publish.yml';

    /** Its own file, so a repo's publish workflow is never rewritten to add or remove deploying. */
    private const string DEPLOY_WORKFLOW = '.github/workflows/larakube-deploy.yml';

    /** The commit of actions/checkout the deploy workflow runs, named so nobody can move it. */
    private const string CHECKOUT = '3d3c42e5aac5ba805825da76410c181273ba90b1 # v7.0.1';

    protected $signature = 'cloud:repo:files
        {--repo-file= : JSON file with the repo\'s name, framework and files}
        {--answers-file= : JSON file with the answers to cloud:repo:questions}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Generate the files that set up a GitHub repo for LaraKube Cloud';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $result = ['success' => false, 'files' => [], 'removed' => [], 'error' => null];
        $folder = TemporaryDirectory::make()->deleteWhenDestroyed();

        try {
            $snapshot = RepoSnapshot::fromFile((string) $this->option('repo-file'));
            $snapshot->writeTo($folder->path());
            $questions = new RepoQuestions($folder->path(), $snapshot->framework);
            $existing = $snapshot->has(ConfigData::CONFIG_FILE);

            if ($existing) {
                $config = $this->addWhatIsMissing($snapshot, $folder->path(), $questions);
            } else {
                $this->refuseProblems($questions);
                $config = RepoAnswers::blueprint($snapshot, $folder->path(), $questions, $this->answers());
                $this->writeFiles($config, $snapshot);
            }
            $this->writeListing($snapshot, $folder->path());
            $deploys = $this->writeDeployWorkflow($config, $snapshot, $folder->path());
            FormatterIgnores::add($snapshot, $folder->path());

            $about = $this->about($config, $existing);
            foreach ($snapshot->changedIn($folder->path(), array_keys($about)) as $path => $contents) {
                $result['files'][] = ['path' => $path, 'contents' => $contents, 'about' => $about[$path]];
            }
            if (! $deploys && $snapshot->has(self::DEPLOY_WORKFLOW)) {
                $result['removed'][] = ['path' => self::DEPLOY_WORKFLOW, 'about' => 'The repo no longer deploys the app itself.'];
            }
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        if ($json) {
            $this->jsonOutput($result);
        } elseif ($result['success']) {
            foreach ($result['files'] as $file) {
                $this->line("  <fg=green>{$file['path']}</> <fg=gray>{$file['about']}</>");
            }
            foreach ($result['removed'] as $file) {
                $this->line("  <fg=red>{$file['path']}</> <fg=gray>{$file['about']}</>");
            }
        } else {
            $this->laraKubeError((string) $result['error']);
        }

        return $result['success'] ? 0 : 1;
    }

    private function writeFiles(ConfigData $config, RepoSnapshot $snapshot): void
    {
        $path = $config->getPath();
        $config->saveToFile($path);
        $this->generateDockerfiles($config);

        if ($config->framework?->isPhp()) {
            $this->ensureHttpsCompatibility($config);
            $this->ensureTrustedProxies($config);
        }
        if ($config->framework === AppFramework::LARAVEL_RUST) {
            $this->ensureRustCrateFeatures($config);
            $this->ensureRustTrustedProxies($config);
        }

        $this->writeWorkflow($config, $snapshot);
    }

    /** Adds the publish environment, and the workflow and image files the repo doesn't have. */
    private function addWhatIsMissing(RepoSnapshot $snapshot, string $path, RepoQuestions $questions): ConfigData
    {
        if (! isset($snapshot->files[ConfigData::CONFIG_FILE])) {
            throw new InvalidArgumentException("The contents of {$snapshot->repository}'s ".ConfigData::CONFIG_FILE.' are missing.');
        }

        file_put_contents($path.'/'.ConfigData::CONFIG_FILE, PublishEnvironment::addTo($snapshot->files[ConfigData::CONFIG_FILE], $snapshot->publish));
        $config = ConfigData::loadFromFile($path);
        $config->path = $path;
        $config->framework ??= $snapshot->framework;

        if (! $snapshot->has($config->framework->dockerfile())) {
            $this->refuseProblems($questions);
            $this->generateDockerfiles($config);
        } elseif (! $snapshot->has('.dockerignore')) {
            $this->generateDockerIgnore($config);
        }
        if (isset($snapshot->files['.dockerignore'])) {
            file_put_contents("{$path}/.dockerignore", $snapshot->files['.dockerignore']);
        }

        // Picked settings change the workflow too. Turning deploying on or off changes nothing in it,
        // so a workflow the team has edited is left alone then.
        if (! $snapshot->has(self::WORKFLOW) || ($snapshot->publish !== null && ! $snapshot->publish->keepWorkflow)) {
            $this->writeWorkflow($config, $snapshot);
        }

        return $config;
    }

    /** A repo that deploys itself packages its own app, and needs the app's listing to do it. */
    private function writeListing(RepoSnapshot $snapshot, string $path): void
    {
        $listing = $snapshot->publish?->listing;
        if ($listing === null) {
            return;
        }

        $file = $path.'/'.AppPackageCommand::LISTING_FILE;
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }
        $listing['env'] = (object) ($listing['env'] ?? []);
        file_put_contents($file, json_encode($listing, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
        $this->keepOutOfImage($snapshot, $path, dirname(AppPackageCommand::LISTING_FILE).'/');
    }

    /** Adds a line to the repo's .dockerignore, so a file this pull request brings never reaches the image. */
    private function keepOutOfImage(RepoSnapshot $snapshot, string $path, string $pattern): void
    {
        $file = "{$path}/.dockerignore";
        // Known to exist, but its contents weren't handed over: writing it would replace them.
        if (! is_file($file) || ($snapshot->has('.dockerignore') && ! isset($snapshot->files['.dockerignore']))) {
            return;
        }

        $current = (string) file_get_contents($file);
        $lines = array_map(fn (string $line): string => rtrim(trim($line), '/'), explode("\n", $current));
        if (in_array(rtrim($pattern, '/'), $lines, true)) {
            return;
        }

        file_put_contents($file, $current.($current === '' || str_ends_with($current, "\n") ? '' : "\n").$pattern."\n");
    }

    /** Writes the workflow that deploys each published version, when the repo deploys the app itself. */
    private function writeDeployWorkflow(ConfigData $config, RepoSnapshot $snapshot, string $path): bool
    {
        $publish = $config->getEnvironment(ConfigData::PUBLISH_ENVIRONMENT);
        $deploy = $publish?->release?->deploy;
        if ($deploy === null) {
            return false;
        }

        $image = $publish->registry?->image ?? $snapshot->image();
        file_put_contents($path.'/'.self::DEPLOY_WORKFLOW, view('k8s.ci.deploy-app', [
            'config' => $config,
            'deploy' => $deploy,
            'branch' => $publish->release->branch,
            'image' => 'ghcr.io/'.strtolower($image),
            'imagePath' => strtolower($image),
            'checkout' => self::CHECKOUT,
            'publishName' => $this->publishWorkflowName($path),
        ])->render());

        return true;
    }

    /** The name GitHub knows the publish workflow by: the deploy workflow waits for it by that name. */
    private function publishWorkflowName(string $path): string
    {
        $workflow = is_file($path.'/'.self::WORKFLOW) ? (string) file_get_contents($path.'/'.self::WORKFLOW) : '';
        if (preg_match('/^name:[ \t]*(.+?)[ \t]*$/m', $workflow, $match) === 1) {
            $name = trim($match[1]);
            if (preg_match('/^(["\'])(.*)\1$/', $name, $quoted) === 1) {
                $name = $quoted[2];
            }
            if ($name !== '' && strlen($name) <= 120 && ! str_contains($name, '"') && ! str_contains($name, '\\') && ctype_print($name)) {
                return $name;
            }
        }

        throw new InvalidArgumentException('The publish workflow has no name the deploy workflow can wait for. Give '.self::WORKFLOW.' a plain `name:`.');
    }

    private function refuseProblems(RepoQuestions $questions): void
    {
        if ($questions->problems() !== []) {
            throw new InvalidArgumentException(implode(' ', $questions->problems()));
        }
    }

    private function writeWorkflow(ConfigData $config, RepoSnapshot $snapshot): void
    {
        $workflow = $config->getPath().'/'.self::WORKFLOW;
        if (! is_dir(dirname($workflow))) {
            mkdir(dirname($workflow), 0700, true);
        }
        $publish = $config->getEnvironment(ConfigData::PUBLISH_ENVIRONMENT);
        $image = $publish?->registry?->image ?? $snapshot->image();

        file_put_contents($workflow, view('k8s.ci.publish-image', [
            'config' => $config,
            'image' => 'ghcr.io/'.strtolower($image),
            'imagePath' => strtolower($image),
            'branch' => $publish?->release?->branch,
            'deploy' => $publish?->release?->deploy,
            'dockerfile' => $config->framework?->dockerfile(),
            // A static site's image has one final stage, so it names none.
            'target' => $config->framework?->buildTarget() ?? false,
            'devPackages' => $this->needsDevPackages($config, $snapshot),
        ])->render());
    }

    /** Whether the image needs composer's dev packages: Wayfinder listed there, or factories for seeding. */
    private function needsDevPackages(ConfigData $config, RepoSnapshot $snapshot): bool
    {
        $composer = json_decode($snapshot->files['composer.json'] ?? '', true);

        return $config->hasFeature(LaravelFeature::SEED_ON_DEPLOY)
            || (is_array($composer) && isset($composer['require-dev']['laravel/wayfinder']));
    }

    /**
     * Every file the pull request may hold, and what it's for.
     *
     * @return array<string, string>
     */
    private function about(ConfigData $config, bool $existing): array
    {
        $files = [
            ConfigData::CONFIG_FILE => $existing
                ? 'Adds the `publish` environment: the settings of the version people install. Your own environments stay as they are.'
                : 'How the app runs: its framework, database, cache and background services.',
            (string) $config->framework?->dockerfile() => 'Builds the production image.',
            '.dockerignore' => 'Keeps secrets and local files out of the image.',
            ...($config->framework?->isStaticSpa() ? ['Caddyfile' => 'Tells the web server in the image how to hand out the site\'s pages.'] : []),
            self::WORKFLOW => $this->workflowAbout($config),
            FormatterIgnores::FILE => 'Keeps your code formatter from checking the files above, which are generated.',
            AppPackageCommand::LISTING_FILE => 'Describes the app to the deploy job: its name, and what its settings are for.',
            self::DEPLOY_WORKFLOW => 'Updates the app on your server after each version is published, with a key that can only update this app.',
        ];

        return $existing ? $files : [
            ...$files,
            '.gitignore' => 'Keeps local settings and certificates out of the repo.',
            'bootstrap/app.php' => 'Trusts the proxy in front of the app, so it knows visitors use HTTPS.',
            'app/Providers/AppServiceProvider.php' => 'Makes links use https:// when the app runs on HTTPS.',
            'Cargo.toml' => 'Turns on the laravel-rust features your answers need.',
        ];
    }

    private function workflowAbout(ConfigData $config): string
    {
        $branch = $config->getEnvironment(ConfigData::PUBLISH_ENVIRONMENT)?->release?->branch;

        return $branch === null
            ? 'Builds the image when you push a version tag, and publishes it to your GitHub packages.'
            : "Builds a new version of the image on every push to {$branch}, and publishes it to your GitHub packages.";
    }

    /** @return array<string, mixed> */
    private function answers(): array
    {
        $file = (string) $this->option('answers-file');
        $answers = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (! is_array($answers)) {
            throw new InvalidArgumentException('The answers file is missing or is not JSON.');
        }

        return $answers;
    }
}
