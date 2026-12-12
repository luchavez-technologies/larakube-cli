<?php

use LaraKube\AppSchema\AppSpec;
use App\Apps\OidcDiscovery;
use Illuminate\Support\Facades\Http;

test('OidcDiscovery computes redirect URI and discovers provider endpoints', function (): void {
    Http::fake([
        'https://acme.okta.com/.well-known/openid-configuration' => Http::response([
            'issuer' => 'https://acme.okta.com',
            'authorization_endpoint' => 'https://acme.okta.com/oauth2/v1/authorize',
            'token_endpoint' => 'https://acme.okta.com/oauth2/v1/token',
            'userinfo_endpoint' => 'https://acme.okta.com/oauth2/v1/userinfo',
            'end_session_endpoint' => 'https://acme.okta.com/oauth2/v1/logout',
        ], 200),
    ]);

    $spec = AppSpec::fromYaml(<<<'YAML'
schema: 1
name: Outline
slug: outline
version: 1.9.2
category: notes
description: Wiki
images:
  outline:
    repository: outlinewiki/outline
    tag: 1.9.2
components:
  - name: outline
wiring:
  oidc:
    required: true
    redirect_path: /auth/oidc.callback
manifests:
  - file: manifests/shared.yaml
YAML);

    $discovery = new OidcDiscovery;
    $endpoints = $discovery->discover('https://acme.okta.com/');

    expect($discovery->redirectUri('notes.example.com', $spec))->toBe('https://notes.example.com/auth/oidc.callback')
        ->and($endpoints)->toBe([
            'issuer' => 'https://acme.okta.com',
            'auth_url' => 'https://acme.okta.com/oauth2/v1/authorize',
            'token_url' => 'https://acme.okta.com/oauth2/v1/token',
            'userinfo_url' => 'https://acme.okta.com/oauth2/v1/userinfo',
            'end_session_url' => 'https://acme.okta.com/oauth2/v1/logout',
        ]);
});

test('OidcDiscovery skips HTTP discovery when manual endpoints are complete', function (): void {
    Http::fake();

    $discovery = new OidcDiscovery;
    $endpoints = $discovery->discover('https://idp.example.com', [
        'auth_url' => 'https://idp.example.com/auth',
        'token_url' => 'https://idp.example.com/token',
        'userinfo_url' => 'https://idp.example.com/userinfo',
    ]);

    Http::assertNothingSent();
    expect($endpoints['auth_url'])->toBe('https://idp.example.com/auth');
});
