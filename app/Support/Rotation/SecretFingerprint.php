<?php

namespace App\Support\Rotation;

use Illuminate\Support\Str;

/**
 * Computes keyed fingerprints of secret values so a leaked value can be
 * matched to a stored variable without either side handling plaintext.
 *
 * Callers outside Envault only ever compute a plain SHA-256 of the raw
 * value. Envault stores an HMAC of that digest keyed from APP_KEY, so a
 * copy of the database alone is not enough to brute-force short secrets.
 * Rotating APP_KEY invalidates every fingerprint; re-run
 * `envault:fingerprint-versions` afterward.
 */
class SecretFingerprint
{
    /**
     * Fingerprint a raw secret value.
     */
    public function forValue(string $value): string
    {
        return $this->forDigest(hash('sha256', $value));
    }

    /**
     * Fingerprint a lowercase hex SHA-256 digest of a raw value.
     */
    public function forDigest(string $sha256): string
    {
        return hash_hmac('sha256', strtolower($sha256), $this->key());
    }

    /**
     * Whether the given string looks like a hex SHA-256 digest.
     */
    public static function isDigest(string $candidate): bool
    {
        return preg_match('/^[a-f0-9]{64}$/i', $candidate) === 1;
    }

    private function key(): string
    {
        $appKey = (string) config('app.key');

        if (Str::startsWith($appKey, 'base64:')) {
            $appKey = base64_decode(Str::after($appKey, 'base64:'));
        }

        return hash_hmac('sha256', 'envault-secret-fingerprint', $appKey);
    }
}
