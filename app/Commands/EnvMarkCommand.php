<?php

namespace App\Commands;

use App\Exceptions\MissingFlagException;
use App\Support\EnvKeyClassifier;
use App\Traits\EmitsJsonOutput;
use App\Traits\InteractsWithProjectConfig;
use App\Traits\LaraKubeOutput;
use App\Traits\RequiresFlagsWhenNonInteractive;

use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

use LaravelZero\Framework\Commands\Command;

class EnvMarkCommand extends Command
{
    use EmitsJsonOutput, InteractsWithProjectConfig, LaraKubeOutput, RequiresFlagsWhenNonInteractive;

    protected $signature = 'env:mark
        {key? : Environment variable key name (e.g. SIGNER, ALGOLIA_API_KEY)}
        {--secret : Store this key in OpenBao / cluster Secret (never build-time)}
        {--setting : Store this key in the app ConfigMap (not a secret)}
        {--build : Include this key in the image build (.env / <ENV>_BUILD_ENV)}
        {--runtime : Exclude this key from the image build (runtime only)}
        {--reset : Remove any override for this key and restore classifier defaults}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'Override how LaraKube classifies an environment key (secret/setting, build/runtime) in .larakube.json';

    public function handle(): int
    {
        if ($this->option('json')) {
            $this->enableJsonMode();
        } else {
            $this->renderHeader();
        }

        $projectPath = (string) getcwd();
        $config = $this->getProjectConfig($projectPath);

        if ($config === null) {
            return $this->failCommand('Run `env:mark` inside a LaraKube project.');
        }

        $key = trim((string) ($this->argument('key') ?? ''));
        if ($key === '') {
            if ($this->cannotPrompt()) {
                throw new MissingFlagException(
                    'key',
                    'environment variable key to mark',
                    'larakube env:mark MY_KEY --secret',
                );
            }

            $key = trim((string) text(
                label: 'Which environment key do you want to mark?',
                required: true,
            ));
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) !== 1) {
            return $this->failCommand("Invalid environment key '{$key}'. Use letters, digits, and underscores (cannot start with a digit).");
        }

        $optSecret = (bool) $this->option('secret');
        $optSetting = (bool) $this->option('setting');
        $optBuild = (bool) $this->option('build');
        $optRuntime = (bool) $this->option('runtime');
        $optReset = (bool) $this->option('reset');

        if ($optSecret && $optSetting) {
            return $this->failCommand('Cannot combine --secret and --setting.');
        }
        if ($optBuild && $optRuntime) {
            return $this->failCommand('Cannot combine --build and --runtime.');
        }
        if ($optSecret && $optBuild) {
            return $this->failCommand('A secret key cannot be marked build-time — build values are baked into the image/CI.');
        }
        if ($optReset && ($optSecret || $optSetting || $optBuild || $optRuntime)) {
            return $this->failCommand('Cannot combine --reset with other classification flags.');
        }

        if (! $optSecret && ! $optSetting && ! $optBuild && ! $optRuntime && ! $optReset) {
            if ($this->cannotPrompt()) {
                throw new MissingFlagException(
                    'secret',
                    "choose one of --secret, --setting, --build, --runtime, or --reset for '{$key}'",
                    "larakube env:mark {$key} --secret",
                );
            }

            $choice = select(
                label: "How should '{$key}' be classified?",
                options: [
                    'secret' => 'Secret (OpenBao / cluster Secret, runtime only)',
                    'setting' => 'Setting (ConfigMap, runtime only)',
                    'build' => 'Build-time setting (included in image build & CI build env)',
                    'runtime' => 'Runtime only (exclude from image build)',
                    'reset' => 'Reset (restore automatic classification)',
                ],
            );

            match ($choice) {
                'secret' => $optSecret = true,
                'setting' => $optSetting = true,
                'build' => $optBuild = true,
                'runtime' => $optRuntime = true,
                default => $optReset = true,
            };
        }

        $previewEnv = $config->getCloudEnvironments()[0] ?? 'local';

        if ($optReset) {
            $removed = $config->resetEnvKeyOverride($key);
            $this->saveProjectConfig($projectPath, $config);
            $class = (new EnvKeyClassifier($config, $previewEnv))->classify($key);

            if ($this->option('json')) {
                $this->jsonOutput([
                    'success' => true,
                    'key' => $key,
                    'reset' => true,
                    'removed' => $removed,
                    'override' => null,
                    'classification' => [
                        'managed' => $class->managed,
                        'secret' => $class->secret,
                        'build' => $class->build,
                        'reason' => $class->reason,
                    ],
                ]);
            } elseif ($removed) {
                $this->laraKubeInfo("Reset override for '{$key}' (now ".($class->secret ? 'secret' : 'setting').', '.($class->build ? 'build-time' : 'runtime')." via {$class->reason}).");
            } else {
                $this->laraKubeInfo("No override was set for '{$key}' (".($class->secret ? 'secret' : 'setting').', '.($class->build ? 'build-time' : 'runtime')." via {$class->reason}).");
            }

            return 0;
        }

        $secret = $optSecret ? true : ($optSetting ? false : null);
        $build = $optBuild ? true : ($optRuntime ? false : null);

        if ($build === true && $secret === null) {
            $current = (new EnvKeyClassifier($config, $previewEnv))->classify($key);
            if ($current->secret) {
                return $this->failCommand("'{$key}' is currently classified as secret ({$current->reason}); a secret cannot be build-time. Pass --setting --build if it is safe to expose at build time.");
            }
        }

        $config->setEnvKeyOverride($key, $secret, $build);
        $this->saveProjectConfig($projectPath, $config);

        $class = (new EnvKeyClassifier($config, $previewEnv))->classify($key);
        $override = $config->getEnvKeys()[$key] ?? null;

        if ($this->option('json')) {
            $this->jsonOutput([
                'success' => true,
                'key' => $key,
                'override' => $override,
                'classification' => [
                    'managed' => $class->managed,
                    'secret' => $class->secret,
                    'build' => $class->build,
                    'reason' => $class->reason,
                ],
            ]);
        } else {
            $this->laraKubeInfo("Marked '{$key}' as ".($class->secret ? 'secret' : 'setting').' ('.($class->build ? 'build-time' : 'runtime').') in .larakube.json.');
            if ($secret === false) {
                $this->line("  <fg=gray>Run</> <fg=yellow>larakube dotenv:push <env></> <fg=gray>to move '{$key}' out of OpenBao and into the ConfigMap.</>");
            }
        }

        return 0;
    }

    private function failCommand(string $message): int
    {
        if ($this->option('json')) {
            $this->jsonOutput(['success' => false, 'error' => $message]);
        } else {
            $this->laraKubeError($message);
        }

        return 1;
    }
}
