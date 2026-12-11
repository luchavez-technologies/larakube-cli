<?php

namespace App\Support\Templates;

use ParagonIE_Sodium_Compat;

/**
 * Uses sodium_compat, not the sodium functions: the PHP packaged into the LaraKube CLI binary has no
 * sodium extension. sodium_compat runs the extension when PHP has it, and pure PHP when it doesn't.
 */
class ReleaseVerifier
{
    /**
     * Verify an Ed25519 detached signature over the canonical JSON encoding of a release manifest.
     *
     * @param  array<string, mixed>  $manifest
     */
    public static function verify(array $manifest, string $signatureB64, string $publicKeyB64): bool
    {
        $signature = base64_decode($signatureB64, true);
        if ($signature === false || strlen($signature) !== ParagonIE_Sodium_Compat::CRYPTO_SIGN_BYTES) {
            return false;
        }

        $publicKey = base64_decode($publicKeyB64, true);
        if ($publicKey === false || strlen($publicKey) !== ParagonIE_Sodium_Compat::CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }

        $message = CanonicalJson::encode($manifest);

        return ParagonIE_Sodium_Compat::crypto_sign_verify_detached($signature, $message, $publicKey);
    }
}
