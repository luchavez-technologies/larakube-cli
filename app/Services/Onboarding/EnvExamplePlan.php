<?php

namespace App\Services\Onboarding;

use App\Data\ConfigData;
use App\Support\EnvKeyClassifier;
use Illuminate\Support\Str;

/**
 * Where each key of a community app's .env.example goes in its store package. The classifier (ADR 0042)
 * says whether a key is LaraKube's own and whether it is secret; the publisher's choice says the rest.
 * An example value is never used for a secret: .env.example holds placeholders.
 */
final readonly class EnvExamplePlan
{
    /** How a publisher can place one key. */
    public const array CHOICES = ['setting', 'fixed', 'generate', 'ask', 'skip'];

    /** @var array<string, string|null> settings people may change after install: key => default */
    public array $settings;

    /** @var array<string, string> fixed defaults */
    public array $fixed;

    /** @var array<string, int> generated secrets: key => length */
    public array $generated;

    /** @var array<string, bool> keys asked at install: key => whether it is secret */
    public array $asked;

    /** @var array<string, string> the framework's suggested values for keys .env.example doesn't have */
    public array $unlistedSuggestions;

    /** @var list<array{key: string, went_to: string, reason: string, value?: string}> `value` is the framework's suggestion a key got */
    public array $report;

    /** @var list<string> keys the publisher marked required that installs wouldn't get, in words for the publisher */
    public array $problems;

    /**
     * @param  array<string, string>  $example  the .env.example keys and values
     * @param  array<string, array{as: string, label?: string, help?: string, length?: int, required?: bool}>  $choices
     * @param  list<string>  $packageKeys  keys the package already sets itself
     * @param  array<string, string>  $suggested  the framework's value for a key the publisher leaves alone
     */
    public function __construct(ConfigData $config, array $example, private array $choices, array $packageKeys, array $suggested = [])
    {
        $classifier = new EnvKeyClassifier($config, ConfigData::PUBLISH_ENVIRONMENT);
        $settings = $fixed = $generated = $asked = $report = $problems = [];

        foreach ($example as $key => $value) {
            $class = $classifier->classify($key, $value);
            if ($class->managed || in_array($key, $packageKeys, true)) {
                $report[] = ['key' => $key, 'went_to' => 'managed', 'reason' => $class->managed ? $class->reason : 'set-by-package'];

                continue;
            }

            $choice = $choices[$key]['as'] ?? null;
            if ($choice === null && array_key_exists($key, $suggested)) {
                $fixed[$key] = $suggested[$key];
                $report[] = ['key' => $key, 'went_to' => 'fixed', 'reason' => 'framework-suggestion', 'value' => $suggested[$key]];

                continue;
            }
            $as = $choice ?? match (true) {
                $class->secret => 'skip',
                $value === '' => 'skip',
                default => 'fixed',
            };
            $reason = $choice !== null ? 'publisher' : ($class->secret ? 'secret-needs-a-choice' : ($value === '' ? 'no-value' : $class->reason));

            match ($as) {
                'setting' => $settings[$key] = $value,
                'fixed' => $fixed[$key] = $value,
                'generate' => $generated[$key] = (int) ($choices[$key]['length'] ?? 32),
                'ask' => $asked[$key] = $class->secret,
                default => null,
            };
            $report[] = ['key' => $key, 'went_to' => $as, 'reason' => $reason];

            // The publisher knows what the app can't run without; every install must then get a value.
            if ((bool) ($choices[$key]['required'] ?? false)) {
                if ($as === 'skip') {
                    $problems[] = "{$key} is required, so choose what each install gets for it.";
                } elseif (in_array($as, ['setting', 'fixed'], true) && trim($value) === '') {
                    $problems[] = "{$key} is required, but .env.example gives it no value. Give it one there, or ask for it at install.";
                }
            }
        }

        $this->settings = $settings;
        $this->fixed = $fixed;
        $this->generated = $generated;
        $this->asked = $asked;
        $this->report = $report;
        $this->unlistedSuggestions = array_diff_key($suggested, $example);
        $this->problems = $problems;
    }

    /** @return list<array<string, mixed>> app.yaml `settings` entries */
    public function settingEntries(): array
    {
        $entries = [];
        foreach ($this->settings as $key => $default) {
            $entries[] = array_filter([
                'key' => $key,
                'label' => $this->label($key),
                'help' => $this->choices[$key]['help'] ?? null,
                'type' => match (true) {
                    in_array(strtolower((string) $default), ['true', 'false'], true) => 'boolean',
                    is_numeric($default) => 'number',
                    default => 'string',
                },
                'default' => (string) $default,
            ], fn ($value): bool => $value !== null);
        }

        return $entries;
    }

    /** @return list<array<string, mixed>> app.yaml `inputs` entries; the installer stores each answer as the key's custom env */
    public function inputEntries(): array
    {
        $entries = [];
        foreach ($this->asked as $key => $secret) {
            $entries[] = array_filter([
                'key' => strtolower($key),
                'label' => $this->label($key),
                'description' => $this->choices[$key]['help'] ?? null,
                'type' => $secret ? 'secret' : 'text',
                'required' => (bool) ($this->choices[$key]['required'] ?? false),
                'env' => $key,
            ], fn ($value): bool => $value !== null);
        }

        return $entries;
    }

    /** @return list<array{name: string, kind: string, length: int}> app.yaml `secrets` entries */
    public function secretEntries(): array
    {
        $entries = [];
        foreach ($this->generated as $key => $length) {
            $entries[] = ['name' => self::secretName($key), 'kind' => 'random_string', 'length' => $length];
        }

        return $entries;
    }

    /** The name a generated key has in the app's credentials Secret. */
    public static function secretName(string $key): string
    {
        return str_replace('_', '-', strtolower($key));
    }

    private function label(string $key): string
    {
        $label = trim((string) ($this->choices[$key]['label'] ?? ''));

        return $label !== '' ? $label : Str::headline(strtolower($key));
    }
}
