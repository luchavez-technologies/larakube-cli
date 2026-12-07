<?php

namespace App\Commands\App;

use App\Apps\AppSchema;
use App\Apps\AppSpec;
use App\Apps\ManifestRenderer;
use App\Apps\RenderContext;
use App\Traits\LaraKubeOutput;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Yaml\Yaml;

/**
 * Renders an app directory into deterministic Kubernetes YAML without applying
 * it — used for local authoring, CI diffs, and Golden Adoption Diff tests.
 */
class AppRenderCommand extends Command
{
    use LaraKubeOutput;

    protected $signature = 'app:render
        {path : Path to the app directory containing app.yaml}
        {--domain= : Hostname to render for (e.g. status.example.com)}
        {--instance= : Explicit instance slug (defaults to host-derived slug)}
        {--environment=local : Target environment (local or cloud)}
        {--input=* : KEY=VALUE input overrides}
        {--inputs-file= : Path to JSON or YAML inputs file}
        {--vpn-only : Attach VPN-only Traefik middleware}
        {--proxied : Add Cloudflare proxied DNS annotation on non-local environments}
        {--guest= : Render for an isolated ADR 0047 guest token}
        {--allow-undigested : Allow images without @sha256 digest during local authoring}
        {--output= : Optional directory to write rendered YAML manifests into}';

    protected $description = 'Render an app.yaml release directory into Kubernetes YAML without applying';

    public function handle(AppSchema $schema, ManifestRenderer $renderer): int
    {
        $path = (string) $this->argument('path');

        try {
            $spec = AppSpec::fromDirectory($path);
        } catch (InvalidArgumentException $e) {
            $this->laraKubeError($e->getMessage());

            return 1;
        }

        $validation = $schema->validate(
            spec: $spec,
            requireDigests: ! (bool) $this->option('allow-undigested'),
        );

        if (! $validation->isValid()) {
            $this->laraKubeError("Cannot render invalid app '{$spec->slug}':");
            foreach ($validation->errors as $error) {
                $this->line("  <fg=red>•</> {$error}");
            }

            return 1;
        }

        $host = trim((string) ($this->option('domain') ?: ''));
        if ($host === '') {
            $prefix = (string) ($spec->hosts[0]['prefix'] ?? $spec->slug);
            $host = "{$prefix}.dev.test";
        }

        $instanceOption = trim((string) ($this->option('instance') ?? ''));
        $instance = $instanceOption !== '' ? $instanceOption : AppSpec::instanceSlugFromHost($host);

        try {
            $inputs = $this->loadInputs();
        } catch (InvalidArgumentException $e) {
            $this->laraKubeError($e->getMessage());

            return 1;
        }

        $context = new RenderContext(
            host: $host,
            instance: $instance,
            environment: (string) ($this->option('environment') ?: 'local'),
            inputs: $inputs,
            vpnOnly: (bool) $this->option('vpn-only'),
            proxied: (bool) $this->option('proxied'),
            guestToken: ((string) ($this->option('guest') ?? '')) ?: null,
            includeDigests: ! (bool) $this->option('allow-undigested'),
        );

        try {
            $rendered = $renderer->render($spec, $context);
        } catch (InvalidArgumentException $e) {
            $this->laraKubeError($e->getMessage());

            return 1;
        }

        $outputDir = trim((string) ($this->option('output') ?? ''));
        if ($outputDir !== '') {
            if (! is_dir($outputDir) && ! mkdir($outputDir, 0755, true) && ! is_dir($outputDir)) {
                $this->laraKubeError("Unable to create output directory '{$outputDir}'.");

                return 1;
            }
            $targetFile = rtrim($outputDir, '/')."/{$spec->slug}.yaml";
            file_put_contents($targetFile, $rendered->yaml);
            $this->laraKubeInfo("Rendered manifests written to {$targetFile}.");

            return 0;
        }

        $this->output->write($rendered->yaml);

        return 0;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadInputs(): array
    {
        $inputs = [];

        $file = trim((string) ($this->option('inputs-file') ?? ''));
        if ($file !== '') {
            if (! is_file($file)) {
                throw new InvalidArgumentException("Inputs file '{$file}' does not exist.");
            }
            $contents = file_get_contents($file);
            if ($contents === false) {
                throw new InvalidArgumentException("Unable to read inputs file '{$file}'.");
            }
            $decoded = json_decode($contents, true);
            if (! is_array($decoded)) {
                $decoded = Yaml::parse($contents);
            }
            if (! is_array($decoded)) {
                throw new InvalidArgumentException("Inputs file '{$file}' must contain a JSON or YAML map.");
            }
            $inputs = $decoded;
        }

        foreach ((array) $this->option('input') as $pair) {
            $entry = (string) $pair;
            $pos = strpos($entry, '=');
            if ($pos === false || $pos === 0) {
                throw new InvalidArgumentException("Malformed --input '{$entry}'; expected KEY=VALUE.");
            }
            $key = substr($entry, 0, $pos);
            $rawVal = substr($entry, $pos + 1);
            $inputs[$key] = match ($rawVal) {
                'true' => true,
                'false' => false,
                default => $rawVal,
            };
        }

        return $inputs;
    }
}
