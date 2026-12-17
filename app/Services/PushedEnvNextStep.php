<?php

namespace App\Services;

/**
 * What has to happen after `dotenv:push` before the app uses the pushed values.
 *
 * Pods read their Secret and ConfigMap once, when they start. Reloader restarts the Deployments that
 * opted in with its annotation; without it somebody has to restart them. Create this before writing,
 * so `decide()` can tell whether the push changed anything.
 *
 * The message never names a command or a button: the CLI, Desktop and Cloud each offer their own.
 */
final class PushedEnvNextStep
{
    /** The app already has these values. */
    public const string NONE = 'none';

    /** The app restarts by itself. */
    public const string WAIT = 'wait';

    /** Somebody has to restart the app. */
    public const string RESTART = 'restart';

    /** Nothing runs with these values yet. */
    public const string DEPLOY = 'deploy';

    /** The values are built into the site, so it has to be built again. */
    public const string REBUILD = 'rebuild';

    private const string RELOADER = 'reloader-reloader';

    private const string RELOADER_ANNOTATION = 'reloader.stakater.com/auto';

    /** @var array{secret: ?string, configmap: ?string} */
    private array $before;

    public function __construct(
        private readonly Kubectl $kubectl,
        private readonly string $namespace,
        private readonly string $secret,
        private readonly string $configMap,
    ) {
        $this->before = $this->fingerprints();
    }

    /** @return array{action: string, message: string, workloads: list<string>} */
    public static function rebuild(string $environment): array
    {
        return self::step(self::REBUILD, "These values are built into the site. Build and deploy {$environment} again to use them.");
    }

    /** @return array{action: string, message: string, workloads: list<string>} */
    public function decide(): array
    {
        $listed = $this->kubectl->raw(['get', 'deployments', '-n', $this->namespace, '-o', 'json']);
        $items = $listed->ok ? ($listed->json()['items'] ?? null) : null;

        if (! is_array($items)) {
            return self::step(self::RESTART, "Could not check whether the app restarts by itself. Restart it if it doesn't pick up the new values.");
        }

        $using = array_values(array_filter($items, fn (array $item): bool => $this->usesPushedValues($item)));
        if ($using === []) {
            return self::step(self::DEPLOY, 'No app is running with these values yet. It will use them once it is deployed.');
        }

        $running = array_values(array_filter($using, fn (array $item): bool => ($item['spec']['replicas'] ?? 1) > 0));
        if ($running === []) {
            return self::step(self::NONE, 'The app is paused. It will use these values when it starts again.', $using);
        }

        $reloader = $this->reloaderRuns();
        $manual = array_values(array_filter($running, fn (array $item): bool => ! $reloader || ! $this->optedIn($item)));

        if (! $this->changed()) {
            return $manual === []
                ? self::step(self::NONE, 'Nothing changed, so the app keeps running as it is.', $running)
                : self::step(self::NONE, "Nothing changed. If the app hasn't restarted since your last change, restart it to use the current values.", $manual);
        }

        if ($manual === []) {
            return self::step(self::WAIT, 'The app is restarting by itself to use the new values. Give it about a minute.', $running);
        }

        return self::step(
            self::RESTART,
            'The app still runs with the old values. Restart it to use the new ones ('.implode(', ', self::names($manual)).').',
            $manual,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $deployments
     * @return array{action: string, message: string, workloads: list<string>}
     */
    private static function step(string $action, string $message, array $deployments = []): array
    {
        return ['action' => $action, 'message' => $message, 'workloads' => self::names($deployments)];
    }

    /**
     * @param  list<array<string, mixed>>  $deployments
     * @return list<string>
     */
    private static function names(array $deployments): array
    {
        return array_map(fn (array $item): string => (string) ($item['metadata']['name'] ?? ''), $deployments);
    }

    private function changed(): bool
    {
        $after = $this->fingerprints();

        // Unreadable, or missing right after a push: assume it changed rather than promise it didn't.
        if (in_array(null, [...$this->before, ...$after], true) || $after === ['secret' => '', 'configmap' => '']) {
            return true;
        }

        return $after !== $this->before;
    }

    /**
     * A hash of each object's values: '' when it doesn't exist, null when it can't be read.
     *
     * @return array{secret: ?string, configmap: ?string}
     */
    private function fingerprints(): array
    {
        return [
            'secret' => $this->fingerprint('secret', $this->secret),
            'configmap' => $this->fingerprint('configmap', $this->configMap),
        ];
    }

    private function fingerprint(string $kind, string $name): ?string
    {
        $result = $this->kubectl->raw(['get', $kind, $name, '-n', $this->namespace, '-o', 'json', '--ignore-not-found']);

        if (! $result->ok) {
            return null;
        }
        if (trim($result->output) === '') {
            return '';
        }

        $data = $result->json()['data'] ?? [];
        if (! is_array($data)) {
            return null;
        }
        ksort($data);

        return hash('sha256', (string) json_encode($data));
    }

    private function reloaderRuns(): bool
    {
        $items = $this->kubectl->raw(['get', 'deployments', '-A', '--field-selector', 'metadata.name='.self::RELOADER, '-o', 'json'])->json()['items'] ?? [];

        return array_any(is_array($items) ? $items : [], fn (array $item): bool => ($item['status']['readyReplicas'] ?? 0) > 0);
    }

    /** @param  array<string, mixed>  $deployment */
    private function optedIn(array $deployment): bool
    {
        return ($deployment['metadata']['annotations'][self::RELOADER_ANNOTATION] ?? null) === 'true'
            || ($deployment['spec']['template']['metadata']['annotations'][self::RELOADER_ANNOTATION] ?? null) === 'true';
    }

    /** @param  array<string, mixed>  $deployment */
    private function usesPushedValues(array $deployment): bool
    {
        if (($deployment['metadata']['labels']['luchtech.dev/preview'] ?? null) === 'true') {
            return false;
        }

        $pod = $deployment['spec']['template']['spec'] ?? [];
        $names = [];

        foreach ([...($pod['initContainers'] ?? []), ...($pod['containers'] ?? [])] as $container) {
            foreach ($container['envFrom'] ?? [] as $source) {
                $names[] = ['secret', $source['secretRef']['name'] ?? null];
                $names[] = ['configmap', $source['configMapRef']['name'] ?? null];
            }
            foreach ($container['env'] ?? [] as $variable) {
                $names[] = ['secret', $variable['valueFrom']['secretKeyRef']['name'] ?? null];
                $names[] = ['configmap', $variable['valueFrom']['configMapKeyRef']['name'] ?? null];
            }
        }
        foreach ($pod['volumes'] ?? [] as $volume) {
            $names[] = ['secret', $volume['secret']['secretName'] ?? null];
            $names[] = ['configmap', $volume['configMap']['name'] ?? null];
        }

        return in_array(['secret', $this->secret], $names, true) || in_array(['configmap', $this->configMap], $names, true);
    }
}
