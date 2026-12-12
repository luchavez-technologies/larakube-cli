<?php

use App\Apps\HostClaims;
use App\Services\Kubectl;
use App\Support\Labels;
use LaraKube\AppSchema\AppSpec;
use Tests\Support\FakeKubectl;

function hostClaimsSpec(): AppSpec
{
    return AppSpec::fromYaml(<<<'YAML'
schema: 1
name: Directus
slug: directus
version: 1.0.0
category: data
description: Host claims test app
images:
  app:
    repository: example/directus
    tag: 1.0.0
components:
  - name: directus
manifests:
  - file: manifests/shared.yaml
YAML);
}

/** @param  array<string, string>  $labels */
function hostClaimsIngress(string $namespace, string $name, string $host, array $labels = []): array
{
    return [
        'apiVersion' => 'networking.k8s.io/v1',
        'kind' => 'Ingress',
        'metadata' => ['name' => $name, 'namespace' => $namespace, 'labels' => $labels],
        'spec' => ['rules' => [['host' => $host]]],
    ];
}

test('a host another app already serves stops the install, naming that app', function (): void {
    FakeKubectl::install()->with(hostClaimsIngress('larakube-shared', 'pocketbase-data-example-com', 'data.example.com', [
        Labels::TOOL => 'pocketbase', Labels::INSTANCE => 'data-example-com',
    ]));

    expect(fn () => (new HostClaims)->assertFree(Kubectl::forContext('kiri'), hostClaimsSpec(), 'data-example-com', ['data.example.com']))
        ->toThrow(RuntimeException::class, 'data.example.com is already used by pocketbase (data-example-com)');
});

test('the same app re-installing on its own host is not a clash', function (): void {
    FakeKubectl::install()->with(hostClaimsIngress('larakube-shared', 'directus-data-example-com', 'data.example.com', [
        Labels::TOOL => 'directus', Labels::INSTANCE => 'data-example-com',
    ]));

    (new HostClaims)->assertFree(Kubectl::forContext('kiri'), hostClaimsSpec(), 'data-example-com', ['data.example.com']);

    expect(true)->toBeTrue();
});

test('a project Ingress without LaraKube labels is named by its namespace and name, and alias hosts count too', function (): void {
    FakeKubectl::install()->with(hostClaimsIngress('shop-production', 'shop', 'www.example.com'));

    expect(fn () => (new HostClaims)->assertFree(Kubectl::forContext('kiri'), hostClaimsSpec(), 'data-example-com', ['data.example.com', 'WWW.example.com']))
        ->toThrow(RuntimeException::class, 'www.example.com is already used by Ingress shop-production/shop');
});

test('the same app on another instance, or a host nobody serves, is free', function (): void {
    FakeKubectl::install()
        ->with(hostClaimsIngress('larakube-shared', 'directus-cms-example-com', 'cms.example.com', [
            Labels::TOOL => 'directus', Labels::INSTANCE => 'cms-example-com',
        ]));

    (new HostClaims)->assertFree(Kubectl::forContext('kiri'), hostClaimsSpec(), 'data-example-com', ['data.example.com']);

    expect(fn () => (new HostClaims)->assertFree(Kubectl::forContext('kiri'), hostClaimsSpec(), 'data-example-com', ['cms.example.com']))
        ->toThrow(RuntimeException::class, 'cms.example.com is already used by directus (cms-example-com)');
});
