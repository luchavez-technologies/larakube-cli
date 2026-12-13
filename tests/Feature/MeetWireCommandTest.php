<?php

use App\Exceptions\MissingFlagException;
use Illuminate\Support\Facades\Process;

function livekitSpecYaml(): string
{
    return <<<'YAML'
schema: 1
name: LiveKit
slug: livekit
version: 1.13.5
category: communication
description: WebRTC SFU
namespace: larakube-shared
images:
  livekit:
    repository: livekit/livekit-server
    tag: v1.13.5
    digest: "sha256:3497163e15c48fef6e7830c78716f9e9d5edc28abf7aa90b61c86e93bbc306b1"
secrets:
  - name: api-key
    kind: prefixed_token
    prefix: API
    length: 16
  - name: api-secret
    kind: random_string
    length: 36
components:
  - name: livekit
    resources:
      requests: { cpu: 100m, memory: 128Mi }
hosts:
  - prefix: meet
    port: 7880
    paths: ["/"]
    promptable: true
  - prefix: jwt
    subdomain: true
    service: lk-jwt
    port: 8080
    paths: ["/"]
provides:
  sfu: {}
manifests:
  - file: manifests/livekit.yaml
YAML;
}

function meetWireFakes(array $overrides = [], bool $synapseWired = false): array
{
    $homeserver = base64_encode("server_name: \"chat.example.com\"\nreport_stats: false\n");
    $specConfigMap = json_encode(['data' => ['spec.yaml' => livekitSpecYaml()]]);

    return array_merge([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode(json_encode([
            ['tool' => 'livekit', 'host' => 'meet.example.com', 'instance' => 'meet-example-com', 'namespace' => 'larakube-shared', 'spec_configmap' => 'livekit-app-spec-meet-example-com'],
            ['tool' => 'matrix', 'host' => 'chat.example.com', 'instance' => 'chat-example-com'],
        ]))),
        '*get configmap/livekit-app-spec-meet-example-com*' => Process::result(output: $specConfigMap),
        '*get deployment -l luchtech.dev/tool=matrix*' => Process::result(output: 'synapse-chat-example-com 1/1'),
        '*get deployment synapse-chat-example-com*' => Process::result(output: 'synapse-chat-example-com 1/1'),
        '*get secret synapse-meet-chat-example-com*' => Process::result(output: $synapseWired ? 'synapse-meet-chat-example-com' : '', exitCode: $synapseWired ? 0 : 1),
        '*get secret synapse-config-chat-example-com*' => Process::result(output: $homeserver),
        '*create secret*' => Process::result(output: 'secret created'),
        '*apply -f *' => Process::result(output: 'applied'),
        '*rollout *' => Process::result(output: 'restarted'),
        '*delete *' => Process::result(output: 'deleted'),
    ], $overrides);
}

test('meet:wire refuses when Meet is not installed instead of half-wiring chat', function (): void {
    Process::fake(meetWireFakes([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode(json_encode([
            ['tool' => 'matrix', 'host' => 'chat.example.com', 'instance' => 'chat-example-com'],
        ]))),
    ]));

    $this->artisan('meet:wire local --tool=matrix --no-interaction')
        ->assertExitCode(1)
        ->expectsOutputToContain('Meet (LiveKit SFU) is not installed');
});

test('meet:wire refuses when Team Chat is not installed', function (): void {
    Process::fake(meetWireFakes([
        '*get deployment synapse-chat-example-com*' => Process::result(output: ''),
    ]));

    $this->artisan('meet:wire local --tool=matrix --no-interaction')
        ->assertExitCode(1)
        ->expectsOutputToContain('is not installed on this cluster');
});

test('meet:wire rejects a tool that cannot be wired to Meet', function (): void {
    Process::fake(meetWireFakes());

    $this->artisan('meet:wire local --tool=grafana --no-interaction')
        ->assertExitCode(1)
        ->expectsOutputToContain('cannot be wired to Meet');
});

test('meet:wire demands --tool by name when it cannot prompt', function (): void {
    // Every other wire command does this; a silent default would pick chat and
    // become wrong the moment a second tool is wireable.
    Process::fake(meetWireFakes());

    $this->artisan('meet:wire local --no-interaction')->run();
})->throws(MissingFlagException::class, 'Missing required --tool');

test('meet:wire points Synapse at the SFU package bridge without re-deploying lk-jwt', function (): void {
    Process::fake(meetWireFakes());

    $this->artisan('meet:wire local --tool=matrix --no-interaction')
        ->assertExitCode(0)
        ->expectsOutputToContain('Team Chat is wired to Meet.')
        ->expectsOutputToContain('https://jwt.meet.example.com');

    Process::assertRan(fn ($job) => (appliedSecret($job)['name'] ?? null) === 'synapse-meet-chat-example-com');
    Process::assertRan(fn ($job) => str_contains($job->command, 'rollout restart deployment/synapse-chat-example-com'));
    Process::assertNotRan(fn ($job) => str_contains($job->command, 'meet-lkjwt.yaml'));
});

test('meet:unwire is a no-op when chat was never wired', function (): void {
    Process::fake(meetWireFakes(synapseWired: false));

    $this->artisan('meet:unwire local --tool=matrix --no-interaction')
        ->assertExitCode(0)
        ->expectsOutputToContain('not wired to Meet');
});

test('meet:unwire removes the Synapse Meet secret and restarts Synapse', function (): void {
    Process::fake(meetWireFakes(synapseWired: true));

    $this->artisan('meet:unwire local --tool=matrix --no-interaction')
        ->assertExitCode(0)
        ->expectsOutputToContain('disconnected from Meet');

    Process::assertRan(fn ($job) => str_contains($job->command, 'delete secret synapse-meet-chat-example-com'));
    Process::assertRan(fn ($job) => str_contains($job->command, 'rollout restart deployment/synapse-chat-example-com'));
});
