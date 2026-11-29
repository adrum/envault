<?php

namespace App\Support\Rotation;

/**
 * Heuristically decides whether an environment variable key names a secret,
 * so flagging a whole environment only targets values worth rotating.
 */
class SecretKeyDetector
{
    /**
     * Key fragments that indicate a credential.
     *
     * @var list<string>
     */
    private const SECRET_FRAGMENTS = [
        'KEY', 'SECRET', 'TOKEN', 'PASSWORD', 'PASSWD', 'PASS', 'PWD', 'DSN',
        'PRIVATE', 'CREDENTIAL', 'CREDENTIALS', 'AUTH', 'SALT', 'SIGNATURE',
        'CERT', 'WEBHOOK', 'CONNECTIONSTRING',
    ];

    /**
     * Keys that match a fragment above but are not secrets.
     *
     * @var list<string>
     */
    private const NOT_SECRETS = [
        'AUTH_GUARD', 'AUTH_PASSWORD_BROKER', 'AUTH_MODEL', 'PUSHER_APP_KEY',
        'VITE_PUSHER_APP_KEY', 'REVERB_APP_KEY', 'VITE_REVERB_APP_KEY',
        'BCRYPT_ROUNDS', 'SESSION_ENCRYPT', 'APP_PREVIOUS_KEYS', 'STRIPE_KEY',
    ];

    public function isSecret(string $key): bool
    {
        $normalized = strtoupper(trim($key));

        if ($normalized === '' || in_array($normalized, self::NOT_SECRETS, true)) {
            return false;
        }

        if (str_starts_with($normalized, 'VITE_') || str_starts_with($normalized, 'NEXT_PUBLIC_')) {
            return false;
        }

        // Split camelCase and PascalCase too (.NET style keys such as
        // MailSettings__SmtpPassword or Storage__ConnectionString).
        $words = preg_replace(['/([a-z0-9])([A-Z])/', '/([A-Z]+)([A-Z][a-z])/'], '$1_$2', trim($key)) ?? trim($key);
        $segments = preg_split('/[^A-Z0-9]+/', strtoupper($words)) ?: [];

        if (str_contains(implode('', $segments), 'CONNECTIONSTRING')) {
            return true;
        }

        // Publishable and public keys are meant to be exposed (e.g. STRIPE_PUBLISHABLE_KEY).
        if (array_intersect($segments, ['PUBLISHABLE', 'PUBLIC', 'PUB']) !== []) {
            return false;
        }

        foreach ($segments as $segment) {
            if (in_array($segment, self::SECRET_FRAGMENTS, true)) {
                return true;
            }
        }

        return str_ends_with($normalized, 'KEY') || str_ends_with($normalized, 'SECRET') || str_ends_with($normalized, 'TOKEN');
    }
}
