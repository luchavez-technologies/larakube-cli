<?php

use App\Support\AgeKeys;

// The expected recipient is what `age-keygen -y` printed for this same secret.
test('the public key matches what age-keygen derives', function (): void {
    expect(AgeKeys::recipientFromSecret(str_repeat("\x2a", 32)))
        ->toBe('age1q740705lc9njw42y7np6dgtumqml9mrw0rxc54a3u00m8nqrtfmqg3lme7');
});

test('a generated pair is in age format and belongs together', function (): void {
    ['identity' => $identity, 'recipient' => $recipient] = AgeKeys::generate();

    expect($identity)->toStartWith('AGE-SECRET-KEY-1')->toHaveLength(74)
        ->and($recipient)->toStartWith('age1')->toHaveLength(62)
        ->and(AgeKeys::isRecipient($recipient))->toBeTrue()
        ->and(AgeKeys::recipientFor($identity))->toBe($recipient)
        ->and(AgeKeys::recipientFor(strtolower($identity)))->toBe($recipient);
});

test('only a well-formed public key is accepted', function (string $value): void {
    expect(AgeKeys::isRecipient($value))->toBeFalse();
})->with([
    'a typo breaks the checksum' => ['age1q740705lc9njw42y7np6dgtumqml9mrw0rxc54a3u00m8nqrtfmqg3lme8'],
    'mixed case' => ['age1Q740705lc9njw42y7np6dgtumqml9mrw0rxc54a3u00m8nqrtfmqg3lme7'],
    'a secret key is not a public key' => [AgeKeys::identityFromSecret(str_repeat("\x2a", 32))],
    'not age at all' => ['ssh-ed25519 AAAA'],
    'empty' => [''],
]);

test('a secret key that is not one is refused', function (): void {
    AgeKeys::recipientFor('age1q740705lc9njw42y7np6dgtumqml9mrw0rxc54a3u00m8nqrtfmqg3lme7');
})->throws(InvalidArgumentException::class);
