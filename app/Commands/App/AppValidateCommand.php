<?php

namespace App\Commands\App;

use LaraKube\AppSchema\AppSchema;
use LaraKube\AppSchema\AppSpec;
use App\Traits\EmitsJsonOutput;
use App\Traits\LaraKubeOutput;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;

/**
 * Validates a declarative app folder (`app.yaml` + `manifests/*.yaml`)
 * against AppSchema safety and structural rules.
 */
class AppValidateCommand extends Command
{
    use EmitsJsonOutput, LaraKubeOutput;

    protected $signature = 'app:validate
        {path : Path to the app directory containing app.yaml}
        {--community : Enforce stricter community rules (forbids exceptions)}
        {--allow-undigested : Allow container images without @sha256 digest during local authoring}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'Validate an app.yaml release directory against the LaraKube app schema';

    public function handle(AppSchema $schema): int
    {
        $json = (bool) $this->option('json');
        if ($json) {
            $this->enableJsonMode();
        } else {
            $this->renderHeader();
        }

        $path = (string) $this->argument('path');

        try {
            $spec = AppSpec::fromDirectory($path);
        } catch (InvalidArgumentException $e) {
            return $this->failOut($json, [$e->getMessage()]);
        }

        $result = $schema->validate(
            spec: $spec,
            community: (bool) $this->option('community'),
            requireDigests: ! (bool) $this->option('allow-undigested'),
        );

        if ($json) {
            $this->jsonOutput([
                'valid' => $result->isValid(),
                'slug' => $spec->slug,
                'version' => $spec->version,
                'errors' => $result->errors,
                'warnings' => $result->warnings,
            ]);

            return $result->isValid() ? 0 : 1;
        }

        if (! $result->isValid()) {
            $this->laraKubeError("Validation failed for '{$spec->slug}' ({$path}):");
            foreach ($result->errors as $error) {
                $this->line("  <fg=red>•</> {$error}");
            }

            return 1;
        }

        foreach ($result->warnings as $warning) {
            $this->laraKubeWarn($warning);
        }

        $this->laraKubeInfo("App '{$spec->slug}' v{$spec->version} is valid.");

        return 0;
    }

    /**
     * @param  list<string>  $errors
     */
    private function failOut(bool $json, array $errors): int
    {
        if ($json) {
            $this->jsonOutput([
                'valid' => false,
                'errors' => $errors,
                'warnings' => [],
            ]);
        } else {
            foreach ($errors as $error) {
                $this->laraKubeError($error);
            }
        }

        return 1;
    }
}
