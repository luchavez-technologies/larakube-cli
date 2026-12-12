<?php

use LaraKube\AppSchema\AppSpec;
use App\Apps\CommonsAllocator;
use App\Apps\ManifestRenderer;
use App\Apps\RenderContext;
use App\Services\Kubectl;
use Illuminate\Support\Facades\Process;

function browserHandlerSpec(): AppSpec
{
    $digest = 'sha256:'.str_repeat('e', 64);

    return AppSpec::fromYaml(<<<YAML
schema: 1
name: Signer
slug: signer
version: 1.0.0
category: productivity
description: Renders PDFs
namespace: larakube-shared
images:
  app:
    repository: example/signer
    tag: 1.0.0
    digest: {$digest}
requires:
  headless_chrome:
    source: commons
manifests:
  - file: manifests/app.yaml
YAML);
}

/** A Commons that offers headless Chrome, whose Service has the given cluster IP. */
function browserHandlerFakeCommons(string $clusterIp): void
{
    Process::fake([
        '*get configmap plex-commons*' => Process::result(output: (string) json_encode(['services' => ['headless-shell' => ['enabled' => true]]])),
        '*get service headless-shell -n larakube-plex*' => Process::result(output: $clusterIp),
        '*' => Process::result(),
    ]);
}

test('headless_chrome binds to the Commons Chrome by its cluster IP, since DevTools refuses host names', function (): void {
    browserHandlerFakeCommons('10.43.12.7');

    $bindings = (new CommonsAllocator)->allocate(Kubectl::forContext('larakube-test'), browserHandlerSpec(), 'larakube-shared', 'sign-example-com', [], false);

    expect($bindings['headless_chrome'])->toBe([
        'source' => 'commons',
        'host' => '10.43.12.7',
        'port' => '9222',
        'url' => 'http://10.43.12.7:9222',
    ]);
});

test('the binding fills the headless_chrome placeholders', function (): void {
    $spec = browserHandlerSpec();
    $map = (fn (): array => $this->buildPlaceholderMap($spec, new RenderContext(
        host: 'sign.example.com',
        instance: 'sign-example-com',
        bindings: ['headless_chrome' => ['source' => 'commons', 'host' => '10.43.12.7', 'port' => '9222', 'url' => 'http://10.43.12.7:9222']],
    ), 'larakube-shared', 'signer-sign-example-com', []))->call(app(ManifestRenderer::class));

    expect($map['requires.headless_chrome.url'])->toBe('http://10.43.12.7:9222')
        ->and($map['requires.headless_chrome.host'])->toBe('10.43.12.7')
        ->and($map['requires.headless_chrome.port'])->toBe('9222');
});

test('a Commons without a Chrome Service stops the install and says to re-run plex:init', function (): void {
    browserHandlerFakeCommons('');

    (new CommonsAllocator)->allocate(Kubectl::forContext('larakube-test'), browserHandlerSpec(), 'larakube-shared', 'sign-example-com', [], false);
})->throws(RuntimeException::class, 'The Plex Commons has no headless-shell Service to give Signer. Re-run plex:init.');

test('a Commons that does not offer Chrome stops the install before anything is made', function (): void {
    Process::fake([
        '*get configmap plex-commons*' => Process::result(output: (string) json_encode(['services' => ['postgres' => ['enabled' => true]]])),
        '*' => Process::result(),
    ]);

    (new CommonsAllocator)->allocate(Kubectl::forContext('larakube-test'), browserHandlerSpec(), 'larakube-shared', 'sign-example-com', [], false);
})->throws(RuntimeException::class, "Signer needs headless_chrome on the Plex Commons, which doesn't offer it yet.");
