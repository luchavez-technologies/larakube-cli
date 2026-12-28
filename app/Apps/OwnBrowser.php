<?php

namespace App\Apps;

use App\Data\ResourceRef;
use App\Enums\RenderDriver;
use App\Services\Kubectl;
use LaraKube\AppSchema\AppSpec;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * A headless Chrome of an install's own, for an app in a rented space that asks for
 * `requires.headless_chrome`. Chrome's control port has no login, so renters never share the
 * Commons one: each install runs its own, in the renter's namespace and counted against the
 * renter's space.
 */
final class OwnBrowser
{
    /** The `requires` key that asks for a browser. */
    public const KEY = 'headless_chrome';

    /** The binding's `source` for a browser the install runs itself. */
    public const SOURCE = 'own';

    public const MEMORY_REQUEST = '256Mi';

    public const MEMORY_LIMIT = '512Mi';

    public static function name(AppSpec $spec, string $instance): string
    {
        return $spec->tokenName('browser', $instance);
    }

    /**
     * Whether this binding says the install runs its own browser.
     *
     * @param  array<string, array<string, mixed>>  $bindings
     */
    public static function isBound(array $bindings): bool
    {
        return ($bindings[self::KEY]['source'] ?? null) === self::SOURCE;
    }

    /**
     * Applies the browser's Service and returns the binding that names its cluster IP. Chrome
     * answers only requests addressed to an IP address or localhost, and a Service keeps its IP
     * for as long as it exists. Safe to run any number of times.
     *
     * @param  array<string, string>  $labels
     * @return array{source: string, host: string, port: string, url: string}
     */
    public function bind(Kubectl $kubectl, AppSpec $spec, string $instance, string $namespace, array $labels): array
    {
        $name = self::name($spec, $instance);
        $applied = $kubectl->apply(Yaml::dump(self::service($name, $namespace, $labels), 10, 2), $namespace);
        if (! $applied->ok) {
            throw new RuntimeException("{$spec->name} needs a browser of its own, which could not be set up: {$applied->error}");
        }

        $ip = (string) ($kubectl->get(new ResourceRef('Service', $name, $namespace))['spec']['clusterIP'] ?? '');
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new RuntimeException("{$spec->name} needs a browser of its own, and its address could not be read. Try again.");
        }

        $port = RenderDriver::HEADLESS_CHROME->port();

        return [
            'source' => self::SOURCE,
            'host' => $ip,
            'port' => (string) $port,
            'url' => "http://{$ip}:{$port}",
        ];
    }

    /**
     * The browser's Deployment and Service.
     *
     * @param  array<string, string>  $labels
     * @return list<array<string, mixed>>
     */
    public static function documents(string $name, string $namespace, array $labels): array
    {
        $port = RenderDriver::HEADLESS_CHROME->port();
        $probe = ['httpGet' => ['path' => '/json/version', 'port' => $port]];

        return [
            [
                'apiVersion' => 'apps/v1',
                'kind' => 'Deployment',
                'metadata' => ['name' => $name, 'namespace' => $namespace, 'labels' => $labels],
                'spec' => [
                    'replicas' => 1,
                    'selector' => ['matchLabels' => ['app' => $name]],
                    'template' => [
                        'metadata' => ['labels' => $labels + ['app' => $name]],
                        'spec' => [
                            'automountServiceAccountToken' => false,
                            'containers' => [[
                                'name' => 'browser',
                                // No args: the image runs Chromium on 127.0.0.1 and proxies it to 0.0.0.0 itself.
                                'image' => RenderDriver::HEADLESS_CHROME->getDockerImage(),
                                'ports' => [['name' => 'cdp', 'containerPort' => $port]],
                                'volumeMounts' => [['name' => 'dshm', 'mountPath' => '/dev/shm']],
                                'resources' => [
                                    'requests' => ['memory' => self::MEMORY_REQUEST, 'cpu' => '50m'],
                                    'limits' => ['memory' => self::MEMORY_LIMIT, 'cpu' => '500m'],
                                ],
                                'readinessProbe' => $probe + ['initialDelaySeconds' => 3, 'periodSeconds' => 10],
                                'livenessProbe' => $probe + ['initialDelaySeconds' => 5, 'periodSeconds' => 20],
                            ]],
                            // Chromium crashes on the default 64Mi of shared memory.
                            'volumes' => [['name' => 'dshm', 'emptyDir' => ['medium' => 'Memory', 'sizeLimit' => '256Mi']]],
                        ],
                    ],
                ],
            ],
            self::service($name, $namespace, $labels),
        ];
    }

    /**
     * @param  array<string, string>  $labels
     * @return array<string, mixed>
     */
    private static function service(string $name, string $namespace, array $labels): array
    {
        $port = RenderDriver::HEADLESS_CHROME->port();

        return [
            'apiVersion' => 'v1',
            'kind' => 'Service',
            'metadata' => ['name' => $name, 'namespace' => $namespace, 'labels' => $labels],
            'spec' => [
                'type' => 'ClusterIP',
                'selector' => ['app' => $name],
                'ports' => [['name' => 'cdp', 'protocol' => 'TCP', 'port' => $port, 'targetPort' => $port]],
            ],
        ];
    }
}
