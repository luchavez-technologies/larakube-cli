<?php

namespace App\Services\Onboarding;

use App\Data\ConfigData;
use App\Enums\CacheDriver;
use App\Enums\DatabaseDriver;
use App\Enums\FrontendStack;
use App\Enums\LaravelFeature;
use App\Enums\OperatingSystem;
use App\Enums\PhpVersion;
use App\Enums\SearchDriver;
use App\Enums\ServerVariation;
use App\Enums\StorageDriver;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Checks the answers to RepoQuestions and turns them into the app's blueprint. A question left out keeps
 * the answer the repo gave.
 *
 * @phpstan-import-type Question from RepoQuestions
 */
final class RepoAnswers
{
    /**
     * @param  array<string, mixed>  $answers
     */
    public static function blueprint(RepoSnapshot $snapshot, string $path, RepoQuestions $questions, array $answers): ConfigData
    {
        $name = Str::slug(explode('/', $snapshot->repository)[1]);
        if ($name === '' || $name === 'console') {
            throw new InvalidArgumentException("An app can't be named after the repo '{$snapshot->repository}'. Rename the repo first.");
        }

        $values = self::check($questions->all(), $answers);

        $config = new ConfigData(id: $name, name: $name, path: $path, framework: $snapshot->framework);
        $config->setEnvironments(['local', ConfigData::PUBLISH_ENVIRONMENT => PublishEnvironment::make($snapshot->publish?->image, $snapshot->publish?->branch, $snapshot->publish?->deploy)]);
        $config->setIsScaffolding(false);
        $config->setPackageManager($questions->packageManager());
        // A framework is asked only what it can use, so a question may be missing or left empty.
        $config->setFeatures((array) ($values['features'] ?? []));
        if (($database = DatabaseDriver::tryFrom((string) ($values['database'] ?? ''))) !== null) {
            $config->setDatabase($database);
        }
        if (($cache = CacheDriver::tryFrom((string) ($values['cache'] ?? ''))) !== null) {
            $config->setCacheDriver($cache);
        }
        if (($sessions = CacheDriver::tryFrom((string) ($values['sessions'] ?? ''))) !== null) {
            $config->setSessionDriver($sessions);
        }
        $config->setQueueDriver(CacheDriver::tryFrom((string) ($values['queueBackend'] ?? '')));
        $config->setSchedulerDriver(CacheDriver::tryFrom((string) ($values['schedulerBackend'] ?? '')));
        $config->setObjectStorage(StorageDriver::tryFrom((string) ($values['storage'] ?? '')));

        if ($snapshot->framework->isPhp()) {
            $config->setBlueprints($questions->blueprints());
            $config->setAdditionalExtensions((array) $values['extensions']);
            $config->setPhpVersion(PhpVersion::from((string) $values['php']));
            $config->setOs(OperatingSystem::from((string) $values['os']));
            $config->setServerVariation(ServerVariation::from((string) $values['server']));
            $config->setScoutDriver(SearchDriver::tryFrom((string) ($values['search'] ?? '')));

            if (($frontend = FrontendStack::tryFrom((string) ($values['frontend'] ?? ''))) !== null) {
                $config->setFrontend($frontend);
            }
            if ($config->getServerVariation() === ServerVariation::FRANKENPHP) {
                $config->addFeature(LaravelFeature::OCTANE);
            }
        }

        $config->resolveDependencies();

        return $config;
    }

    /**
     * @param  list<Question>  $questions
     * @param  array<string, mixed>  $answers
     * @return array<string, string|list<string>|null>
     */
    private static function check(array $questions, array $answers): array
    {
        $unknown = array_diff(array_keys($answers), array_column($questions, 'key'));
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown question: '.implode(', ', $unknown).'.');
        }

        $values = [];
        foreach ($questions as $question) {
            $values[$question['key']] = self::value($question, $answers);
        }

        $features = (array) ($values['features'] ?? []);

        foreach ($questions as $question) {
            foreach ($question['forcedWhen'] ?? [] as $rule) {
                foreach ($rule['when'] as $key => $value) {
                    if (in_array($value, (array) ($values[$key] ?? []), true) && self::asked($question, $features)) {
                        $values[$question['key']] = $rule['value'];
                    }
                }
            }
        }

        foreach ($questions as $question) {
            if (! self::asked($question, $features)) {
                $values[$question['key']] = null;

                continue;
            }

            foreach ($question['conflicts'] ?? [] as $pair) {
                if (array_diff($pair, $features) === []) {
                    throw new InvalidArgumentException(implode(' and ', $pair)." can't be picked together.");
                }
            }

            $picked = (array) $values[$question['key']];
            foreach ($question['options'] as $option) {
                if (! in_array($option['value'], $picked, true)) {
                    continue;
                }
                if ($option['unavailable'] !== null) {
                    throw new InvalidArgumentException("{$question['label']}: {$option['label']} can't be picked. {$option['unavailable']}");
                }
                if (in_array($values['server'] ?? null, $option['unavailableWith'], true)) {
                    throw new InvalidArgumentException("{$question['label']}: {$option['label']} doesn't work with the {$values['server']} server.");
                }
            }
        }

        return $values;
    }

    /**
     * @param  Question  $question
     * @param  list<string>  $features
     */
    private static function asked(array $question, array $features): bool
    {
        return ! isset($question['requiresFeature']) || in_array($question['requiresFeature'], $features, true);
    }

    /**
     * @param  Question  $question
     * @param  array<string, mixed>  $answers
     * @return string|list<string>|null
     */
    private static function value(array $question, array $answers): string|array|null
    {
        if (! array_key_exists($question['key'], $answers)) {
            return $question['value'];
        }

        $answer = $answers[$question['key']];
        $allowed = array_column($question['options'], 'value');

        if ($question['multiple']) {
            $picked = is_array($answer) ? array_values(array_unique($answer, SORT_REGULAR)) : [null];
            foreach ($picked as $value) {
                if (! in_array($value, $allowed, true)) {
                    throw new InvalidArgumentException("{$question['label']}: that isn't one of the choices.");
                }
            }

            return $picked;
        }

        if ($answer === null && ($question['nullable'] || isset($question['requiresFeature']))) {
            return null;
        }
        if (! is_string($answer) || ! in_array($answer, $allowed, true)) {
            throw new InvalidArgumentException("{$question['label']}: that isn't one of the choices.");
        }

        return $answer;
    }
}
