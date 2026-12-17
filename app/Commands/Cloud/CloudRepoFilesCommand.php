<?php

namespace App\Commands\Cloud;

use App\Data\ConfigData;
use App\Enums\AppFramework;
use App\Enums\LaravelFeature;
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
 */
class CloudRepoFilesCommand extends Command
{
    use EmitsJsonOutput, GeneratesProjectInfrastructure, LaraKubeOutput;

    private const string WORKFLOW = '.github/workflows/larakube-publish.yml';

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

        $result = ['success' => false, 'files' => [], 'error' => null];
        $folder = TemporaryDirectory::make()->deleteWhenDestroyed();

        try {
            $snapshot = RepoSnapshot::fromFile((string) $this->option('repo-file'));
            if (isset($snapshot->files[ConfigData::CONFIG_FILE]) || in_array(ConfigData::CONFIG_FILE, $snapshot->paths, true)) {
                throw new InvalidArgumentException("{$snapshot->repository} already has a ".ConfigData::CONFIG_FILE.'.');
            }

            $snapshot->writeTo($folder->path());
            $questions = new RepoQuestions($folder->path(), $snapshot->framework);
            if ($questions->problems() !== []) {
                throw new InvalidArgumentException(implode(' ', $questions->problems()));
            }

            $config = RepoAnswers::blueprint($snapshot, $folder->path(), $questions, $this->answers());
            $this->writeFiles($config, $snapshot);

            $about = $this->about($config);
            foreach ($snapshot->changedIn($folder->path(), array_keys($about)) as $path => $contents) {
                $result['files'][] = ['path' => $path, 'contents' => $contents, 'about' => $about[$path]];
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
        }

        $workflow = $path.'/'.self::WORKFLOW;
        if (! is_dir(dirname($workflow))) {
            mkdir(dirname($workflow), 0700, true);
        }
        file_put_contents($workflow, view('k8s.ci.publish-image', [
            'config' => $config,
            'dockerfile' => $config->framework?->dockerfile(),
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
    private function about(ConfigData $config): array
    {
        return [
            ConfigData::CONFIG_FILE => 'How the app runs: its framework, database, cache and background services.',
            (string) $config->framework?->dockerfile() => 'Builds the production image.',
            '.dockerignore' => 'Keeps secrets and local files out of the image.',
            self::WORKFLOW => 'Builds the image when you push a version tag, and publishes it to your GitHub packages.',
            '.gitignore' => 'Keeps local settings and certificates out of the repo.',
            'bootstrap/app.php' => 'Trusts the proxy in front of the app, so it knows visitors use HTTPS.',
            'app/Providers/AppServiceProvider.php' => 'Makes links use https:// when the app runs on HTTPS.',
            'Cargo.toml' => 'Turns on the laravel-rust features your answers need.',
        ];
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
