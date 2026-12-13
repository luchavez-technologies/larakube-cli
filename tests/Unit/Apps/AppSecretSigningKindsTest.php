<?php

use App\Apps\AppSecretGenerator;
use App\Data\ResourceRef;
use App\Services\Kubectl;
use App\Support\Jose;
use LaraKube\AppSchema\AppSchema;
use LaraKube\AppSchema\AppSpec;
use Tests\Support\FakeKubectl;

/** An app declaring Supabase's full key set, the way upstream's two key scripts make it. */
function signingKindsSpec(string $secrets): AppSpec
{
    return AppSpec::fromYaml(<<<YAML
schema: 1
name: Keyed
slug: keyed
version: 1.0.0
category: devops
description: Signing kinds test app
images:
  app:
    repository: example/keyed
    tag: 1.0.0
secrets:
{$secrets}
components:
  - name: keyed
manifests:
  - file: manifests/shared.yaml
YAML);
}

function signingKindsSupabaseSecrets(): string
{
    return <<<'YAML'
  - name: jwt-secret
    kind: base64
    length: 30
  - name: anon-key
    kind: jwt
    signed_with: jwt-secret
    claims: { role: anon, iss: supabase }
  - name: signing-key
    kind: ec_keypair
  - name: jwt-keys
    kind: jwks
    keys: [signing-key]
    symmetric: [jwt-secret]
    private: true
    shape: list
  - name: jwt-jwks
    kind: jwks
    keys: [signing-key]
    symmetric: [jwt-secret]
  - name: anon-key-asymmetric
    kind: jwt
    alg: ES256
    signed_with: signing-key
    claims: { role: anon, iss: supabase }
  - name: publishable-key
    kind: prefixed_token
    prefix: sb_publishable_
    checksum_salt: supabase-self-hosted
YAML;
}

/** @return array<string, mixed> */
function signingKindsPart(string $token, int $part): array
{
    return json_decode(Jose::base64UrlDecode(explode('.', $token)[$part]), true);
}

test('the signing kinds generate the key set upstream Supabase expects', function (): void {
    FakeKubectl::install();
    $keys = (new AppSecretGenerator)->sync(Kubectl::forContext('kiri'), 'larakube-keyed', signingKindsSpec(signingKindsSupabaseSecrets()), 'keyed-example-com');

    // HS256, signed with the secret's own bytes; role, iss, then iat and exp five years apart.
    [$h, $p, $sig] = explode('.', $keys['anon-key']);
    expect(signingKindsPart($keys['anon-key'], 0))->toBe(['alg' => 'HS256', 'typ' => 'JWT'])
        ->and(array_keys(signingKindsPart($keys['anon-key'], 1)))->toBe(['role', 'iss', 'iat', 'exp'])
        ->and(signingKindsPart($keys['anon-key'], 1)['exp'] - signingKindsPart($keys['anon-key'], 1)['iat'])->toBe(1825 * 86400)
        ->and(Jose::base64UrlEncode(hash_hmac('sha256', "{$h}.{$p}", $keys['jwt-secret'], true)))->toBe($sig);

    // The EC key, and the two key sets: a bare list with the private key, a {keys} set without it.
    $jwk = json_decode($keys['signing-key'], true);
    $private = json_decode($keys['jwt-keys'], true);
    $public = json_decode($keys['jwt-jwks'], true);
    expect($jwk)->toHaveKeys(['kty', 'crv', 'x', 'y', 'd', 'kid'])
        ->and($private)->toBeList()
        ->and($private[0])->toMatchArray(['kty' => 'EC', 'kid' => $jwk['kid'], 'use' => 'sig', 'key_ops' => ['sign', 'verify'], 'alg' => 'ES256', 'd' => $jwk['d']])
        ->and($private[1])->toBe(['kty' => 'oct', 'k' => Jose::base64UrlEncode($keys['jwt-secret']), 'alg' => 'HS256'])
        ->and($public['keys'][0])->not->toHaveKey('d')
        ->and($public['keys'][0]['key_ops'])->toBe(['verify']);

    // ES256: header carries the kid, signature is raw r||s and verifies against the public key.
    expect(signingKindsPart($keys['anon-key-asymmetric'], 0))->toBe(['alg' => 'ES256', 'typ' => 'JWT', 'kid' => $jwk['kid']])
        ->and(Jose::verifyEs256($keys['anon-key-asymmetric'], $jwk))->toBeTrue();

    // sb_publishable_<22 chars>_<8-char checksum over "supabase-self-hosted|<intermediate>">.
    expect($keys['publishable-key'])->toMatch('/^sb_publishable_[A-Za-z0-9_-]{22}_[A-Za-z0-9_-]{8}$/');
    $intermediate = substr($keys['publishable-key'], 0, -9);
    expect(substr($keys['publishable-key'], -8))
        ->toBe(substr(Jose::base64UrlEncode(hash('sha256', "supabase-self-hosted|{$intermediate}", true)), 0, 8));
});

test('a re-run keeps every key, and a regenerated signing secret re-signs what depends on it', function (): void {
    $fake = FakeKubectl::install();
    $kubectl = Kubectl::forContext('kiri');
    $spec = signingKindsSpec(signingKindsSupabaseSecrets());
    $generator = new AppSecretGenerator;

    $first = $generator->sync($kubectl, 'larakube-keyed', $spec, 'keyed-example-com');
    expect($generator->sync($kubectl, 'larakube-keyed', $spec, 'keyed-example-com'))->toBe($first);

    // Lose the EC key (and only it): every value derived from it follows; the rest stays.
    $ref = new ResourceRef('Secret', 'keyed-credentials-keyed-example-com', 'larakube-keyed');
    $kept = array_diff_key($first, ['signing-key' => true]);
    $kubectl->putSecret('larakube-keyed', $ref->name, $kept);
    $third = $generator->sync($kubectl, 'larakube-keyed', $spec, 'keyed-example-com');

    expect($third['signing-key'])->not->toBe($first['signing-key'])
        ->and($third['jwt-keys'])->not->toBe($first['jwt-keys'])
        ->and($third['anon-key-asymmetric'])->not->toBe($first['anon-key-asymmetric'])
        ->and(Jose::verifyEs256($third['anon-key-asymmetric'], json_decode($third['signing-key'], true)))->toBeTrue()
        ->and($third['jwt-secret'])->toBe($first['jwt-secret'])
        ->and($third['anon-key'])->toBe($first['anon-key'])
        ->and($third['publishable-key'])->toBe($first['publishable-key'])
        ->and($fake->has($ref))->toBeTrue();
});

test('app:validate refuses bad secret declarations', function (string $secrets, string $error): void {
    $errors = (new AppSchema)->validate(signingKindsSpec($secrets), requireDigests: false)->errors;

    expect(implode("\n", $errors))->toContain($error);
})->with([
    'unknown kind' => ["  - name: a\n    kind: magic", "unsupported kind 'magic'"],
    'source declared later' => ["  - name: t\n    kind: jwt\n    signed_with: s\n  - name: s\n    kind: hex", 'must be declared before it'],
    'ES256 with a plain secret' => ["  - name: s\n    kind: hex\n  - name: t\n    kind: jwt\n    alg: ES256\n    signed_with: s", 'ES256 is signed with an ec_keypair'],
    'jwks with a non-EC key' => ["  - name: s\n    kind: hex\n  - name: j\n    kind: jwks\n    keys: [s]", 'not an ec_keypair'],
    'prefixed_token without prefix' => ["  - name: p\n    kind: prefixed_token", 'needs a prefix'],
    'declared twice' => ["  - name: a\n    kind: hex\n  - name: a\n    kind: hex", 'declared twice'],
]);

test('the Supabase key set passes app:validate', function (): void {
    expect((new AppSchema)->validate(signingKindsSpec(signingKindsSupabaseSecrets()), requireDigests: false)->errors)
        ->not->toContain(fn ($e) => str_contains($e, 'Secret'));
});
