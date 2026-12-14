<?php

use App\Services\Kubectl;
use App\Support\ClusterAppDiscovery;
use App\Support\Labels;
use Illuminate\Support\Facades\Process;

test('ClusterAppDiscovery discovers all LaraKube data apps and Plex Commons while ignoring external-dns and foreign namespaces', function (): void {
    Process::preventStrayProcesses();
    Process::fake([
        '*get deployments,statefulsets -A*' => Process::result(output: json_encode([
            'items' => [
                [
                    'metadata' => [
                        'name' => 'n8n-flow',
                        'namespace' => 'larakube-n8n',
                        'labels' => [Labels::TOOL => 'n8n'],
                    ],
                ],
                [
                    'metadata' => [
                        'name' => 'outline-notes',
                        'namespace' => 'larakube-outline',
                        'labels' => [Labels::TOOL => 'outline'],
                    ],
                ],
                [
                    'metadata' => [
                        'name' => 'zitadel-auth',
                        'namespace' => 'larakube-sso',
                        'labels' => [Labels::TOOL => 'zitadel'],
                    ],
                ],
                [
                    'metadata' => [
                        'name' => 'external-dns-main',
                        'namespace' => 'larakube-shared',
                        'labels' => [Labels::TOOL => 'external-dns'],
                    ],
                ],
                [
                    'metadata' => [
                        'name' => 'postgres',
                        'namespace' => 'larakube-plex',
                        'labels' => [Labels::TOOL => 'plex'],
                    ],
                ],
                [
                    'metadata' => [
                        'name' => 'traefik',
                        'namespace' => 'kube-system',
                        'labels' => [],
                    ],
                ],
            ],
        ])),
        '*get ingresses -A*' => Process::result(output: json_encode([
            'items' => [
                [
                    'metadata' => [
                        'name' => 'n8n-flow',
                        'namespace' => 'larakube-n8n',
                        'labels' => [Labels::TOOL => 'n8n'],
                    ],
                    'spec' => [
                        'rules' => [['host' => 'flow.example.com']],
                    ],
                ],
                [
                    'metadata' => [
                        'name' => 'outline-notes',
                        'namespace' => 'larakube-outline',
                        'labels' => [],
                    ],
                    'spec' => [
                        'rules' => [[
                            'host' => 'notes.example.com',
                            'http' => [
                                'paths' => [[
                                    'backend' => ['service' => ['name' => 'outline-notes']],
                                ]],
                            ],
                        ]],
                    ],
                ],
                [
                    'metadata' => [
                        'name' => 'zitadel-auth',
                        'namespace' => 'larakube-sso',
                        'labels' => [Labels::TOOL => 'zitadel'],
                    ],
                    'spec' => [
                        'rules' => [['host' => 'auth.example.com']],
                    ],
                ],
            ],
        ])),
    ]);

    $discovered = ClusterAppDiscovery::discover(Kubectl::forContext('test-ctx'));

    expect($discovered)->toBe([
        ['app' => 'n8n', 'host' => 'flow.example.com'],
        ['app' => 'outline', 'host' => 'notes.example.com'],
        ['app' => 'zitadel', 'host' => 'auth.example.com'],
        ['app' => 'plex', 'host' => null],
    ]);
});
