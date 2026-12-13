<?php

namespace App\Commands\App;

use App\Apps\InputsParser;
use App\Apps\ManifestRenderer;
use App\Apps\RenderContext;
use App\Traits\LaraKubeOutput;
use InvalidArgumentException;
use LaraKube\AppSchema\AppSchema;
use LaraKube\AppSchema\AppSpec;
use LaravelZero\Framework\Commands\Command;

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
        {--cluster-type=vps : Cluster kind ("vps" or "managed")}
        {--cloud-provider= : Managed cloud provider ("doks", "eks", "gke", "aks")}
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
            $filePayload = InputsParser::parseFile((string) ($this->option('inputs-file') ?? ''));
            $cliInputs = InputsParser::parseKeyValuePairs(array_map('strval', (array) $this->option('input')), castScalars: true);
            $inputs = array_merge($spec->defaultInputs(), $filePayload, $cliInputs);
        } catch (InvalidArgumentException $e) {
            $this->laraKubeError($e->getMessage());

            return 1;
        }

        $clusterType = strtolower(trim((string) ($this->option('cluster-type') ?: 'vps')));
        $cloudProvider = strtolower(trim((string) ($this->option('cloud-provider') ?? '')));

        $context = new RenderContext(
            host: $host,
            instance: $instance,
            environment: (string) ($this->option('environment') ?: 'local'),
            inputs: $inputs,
            vpnOnly: (bool) $this->option('vpn-only'),
            proxied: (bool) $this->option('proxied'),
            guestToken: ((string) ($this->option('guest') ?? '')) ?: null,
            includeDigests: ! (bool) $this->option('allow-undigested'),
            clusterType: $clusterType,
            cloudProvider: $cloudProvider !== '' ? $cloudProvider : null,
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
}
