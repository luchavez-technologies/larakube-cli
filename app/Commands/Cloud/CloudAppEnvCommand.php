<?php

namespace App\Commands\Cloud;

use App\Data\ConfigData;
use App\Services\Onboarding\AppPackage;
use App\Services\Onboarding\RepoSnapshot;
use App\Traits\EmitsJsonOutput;
use App\Traits\LaraKubeOutput;
use Dotenv\Dotenv;
use InvalidArgumentException;

use function Laravel\Prompts\table;

use LaravelZero\Framework\Commands\Command;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Throwable;

/**
 * Which keys of a version's .env.example the publisher decides, for the form LaraKube Cloud shows before
 * it adds the version to the store. The answer comes from the same code as `cloud:app:package`, so a key
 * the package sets itself is never offered as a choice that would be ignored.
 */
class CloudAppEnvCommand extends Command
{
    use EmitsJsonOutput, LaraKubeOutput;

    protected $signature = 'cloud:app:env
        {--repo-file= : JSON file with the repo\'s name, framework and files at that version}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'List the .env.example keys a store app\'s publisher decides, and what each gets by default';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        }

        $result = ['success' => false, 'keys' => [], 'error' => null];
        $folder = TemporaryDirectory::make()->deleteWhenDestroyed();

        try {
            $snapshot = RepoSnapshot::fromFile((string) $this->option('repo-file'));
            if (! $snapshot->has(ConfigData::CONFIG_FILE)) {
                throw new InvalidArgumentException("{$snapshot->repository} has no ".ConfigData::CONFIG_FILE.' at this version.');
            }

            $snapshot->writeTo($folder->path());
            $config = ConfigData::loadFromFile($folder->path());
            $config->framework ??= $snapshot->framework;

            $example = array_map(fn (?string $value): string => (string) $value, Dotenv::parse($snapshot->files['.env.example'] ?? ''));
            foreach (AppPackage::envDefaults($config, $example) as $row) {
                $result['keys'][] = [
                    'key' => $row['key'],
                    'set_by_larakube' => $row['went_to'] === 'managed',
                    'by_default' => $row['went_to'] === 'managed' ? null : $row['went_to'],
                    'secret' => $row['reason'] === 'secret-needs-a-choice',
                    // The framework's value for a key left alone, in place of the .env.example one.
                    'suggested' => $row['value'] ?? null,
                ];
            }
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        if ($json) {
            $this->jsonOutput($result);
        } elseif ($result['success']) {
            table(
                headers: ['Key', 'Who decides', 'By default'],
                rows: array_map(fn (array $key): array => [
                    $key['key'],
                    $key['set_by_larakube'] ? 'LaraKube Cloud' : 'Publisher',
                    match (true) {
                        $key['set_by_larakube'] => '-',
                        $key['suggested'] !== null => "{$key['suggested']}, fixed",
                        $key['by_default'] === 'fixed' => 'Its .env.example value, fixed',
                        $key['secret'] => 'Left out: a secret',
                        default => 'Left out: no value',
                    },
                ], $result['keys']),
            );
        } else {
            $this->error((string) $result['error']);
        }

        return $result['success'] ? self::SUCCESS : self::FAILURE;
    }
}
