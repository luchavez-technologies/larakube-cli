<?php

namespace App\Commands\Cloud;

use App\Data\ConfigData;
use App\Services\Onboarding\AppPackage;
use App\Services\Onboarding\ReleaseListing;
use App\Services\Onboarding\RepoSnapshot;
use App\Traits\EmitsJsonOutput;
use App\Traits\LaraKubeOutput;
use Dotenv\Dotenv;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Throwable;

/**
 * The store package (app.yaml and manifests) of one version of a LaraKube app, made from the repo's
 * .larakube.json at that version, for the release LaraKube Cloud reviews and signs.
 */
class CloudAppPackageCommand extends Command
{
    use EmitsJsonOutput, LaraKubeOutput;

    protected $signature = 'cloud:app:package
        {--repo-file= : JSON file with the repo\'s name, framework and files at that version}
        {--release-file= : JSON file with the listing and the image the version was built as}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Make the app store package of one version of a LaraKube app';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $result = ['success' => false, 'files' => [], 'env_report' => [], 'error' => null];
        $folder = TemporaryDirectory::make()->deleteWhenDestroyed();

        try {
            $snapshot = RepoSnapshot::fromFile((string) $this->option('repo-file'));
            if (! $snapshot->has(ConfigData::CONFIG_FILE)) {
                throw new InvalidArgumentException("{$snapshot->repository} has no ".ConfigData::CONFIG_FILE.' at this version.');
            }

            $snapshot->writeTo($folder->path());
            $config = ConfigData::loadFromFile($folder->path());
            $config->framework ??= $snapshot->framework;

            $example = Dotenv::parse($snapshot->files['.env.example'] ?? '');
            $package = new AppPackage($config, ReleaseListing::fromFile((string) $this->option('release-file')), array_map(fn (?string $value): string => (string) $value, $example), $snapshot->has('prisma/schema.prisma'));
            foreach ($package->files() as $path => $contents) {
                $result['files'][] = ['path' => $path, 'contents' => $contents];
            }
            $result['env_report'] = $package->envReport();
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        if ($json) {
            $this->jsonOutput($result);
        } elseif ($result['success']) {
            foreach ($result['files'] as $file) {
                $this->line("<fg=green>{$file['path']}</>");
                $this->line($file['contents']);
            }
        } else {
            $this->error((string) $result['error']);
        }

        return $result['success'] ? self::SUCCESS : self::FAILURE;
    }
}
