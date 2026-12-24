<?php

namespace App\Commands\App;

use App\Data\ConfigData;
use App\Services\Onboarding\AppPackage;
use App\Services\Onboarding\ReleaseListing;
use App\Traits\EmitsJsonOutput;
use App\Traits\LaraKubeOutput;
use Dotenv\Dotenv;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use Throwable;

/**
 * The app package (app.yaml and manifests) of one version of a LaraKube app, made from the repo
 * checkout it runs in. An app's own CI runs it after building the image, then hands the folder to
 * `app:update --path`.
 */
class AppPackageCommand extends Command
{
    use EmitsJsonOutput, LaraKubeOutput;

    /** Where a repo keeps how its app is listed: everything in the release file but the image. */
    public const string LISTING_FILE = '.larakube/release.json';

    protected $signature = 'app:package
        {--repository= : The image the version was built as, such as ghcr.io/owner/app}
        {--tag= : The version\'s tag, such as v1.2.0}
        {--digest= : The image\'s sha256 digest; an update of a live app needs it}
        {--output= : Folder to write the package into}
        {--listing= : The listing file, when it is not .larakube/release.json}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Make the app package of one version from this repo checkout';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $result = ['success' => false, 'output' => null, 'files' => [], 'error' => null];

        try {
            $root = (string) getcwd();
            $output = trim((string) $this->option('output'));
            if ($output === '') {
                throw new InvalidArgumentException('Say where to write the package with --output=<folder>.');
            }
            if (! is_file($root.'/'.ConfigData::CONFIG_FILE)) {
                throw new InvalidArgumentException('Run this in the app\'s repo: there is no '.ConfigData::CONFIG_FILE.' here.');
            }

            $config = ConfigData::loadFromFile($root);
            if ($config->framework === null) {
                throw new InvalidArgumentException(ConfigData::CONFIG_FILE.' doesn\'t say which framework the app uses.');
            }

            $listingFile = trim((string) $this->option('listing')) ?: $root.'/'.self::LISTING_FILE;
            if (! is_file($listingFile)) {
                throw new InvalidArgumentException("There is no listing at {$listingFile}.");
            }
            $listing = json_decode((string) file_get_contents($listingFile), true);
            $listing = ReleaseListing::fromArray([
                ...(is_array($listing) ? $listing : []),
                'repository' => (string) $this->option('repository'),
                'tag' => (string) $this->option('tag'),
                'digest' => $this->option('digest'),
            ]);

            $example = is_file($root.'/.env.example') ? Dotenv::parse((string) file_get_contents($root.'/.env.example')) : [];
            $package = new AppPackage($config, $listing, array_map(fn (?string $value): string => (string) $value, $example));

            foreach ($package->files() as $path => $contents) {
                $target = rtrim($output, '/').'/'.$path;
                if (! is_dir(dirname($target)) && ! mkdir(dirname($target), 0o755, true) && ! is_dir(dirname($target))) {
                    throw new InvalidArgumentException("Could not make the folder for {$target}.");
                }
                file_put_contents($target, $contents);
                $result['files'][] = $path;
            }
            $result['output'] = $output;
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        if ($json) {
            $this->jsonOutput($result);
        } elseif ($result['success']) {
            $this->laraKubeInfo('✅ Package written to '.$result['output'].': '.implode(', ', $result['files']));
        } else {
            $this->error((string) $result['error']);
        }

        return $result['success'] ? self::SUCCESS : self::FAILURE;
    }
}
