<?php

namespace App\Support\Generators;

use RuntimeException;
use Illuminate\Encryption\Encrypter;

/**
 * Decides which generator suits a variable key and produces values in the
 * format each framework or service expects. The single source of truth for
 * the web app's Generate buttons and the MCP generate-and-save tools.
 */
class SecretGenerators
{
    /** Services that issue their own credentials, keyed by the key prefix they use. */
    private const PROVIDERS = [
        'ALGOLIA' => 'Algolia', 'ANTHROPIC' => 'Anthropic', 'AWS' => 'AWS', 'AZURE' => 'Azure',
        'CLOUDFLARE' => 'Cloudflare', 'DIGITALOCEAN' => 'DigitalOcean', 'GITHUB' => 'GitHub',
        'GITLAB' => 'GitLab', 'GOOGLE' => 'Google', 'MAILGUN' => 'Mailgun', 'MAILCHIMP' => 'Mailchimp',
        'OPENAI' => 'OpenAI', 'PADDLE' => 'Paddle', 'POSTMARK' => 'Postmark', 'PUSHER' => 'Pusher',
        'RESEND' => 'Resend', 'SENDGRID' => 'SendGrid', 'SENTRY' => 'Sentry', 'SLACK' => 'Slack',
        'STRIPE' => 'Stripe', 'TWILIO' => 'Twilio', 'VONAGE' => 'Vonage',
    ];

    /** Providers whose webhook secret you choose yourself and paste into them. */
    private const SELF_CHOSEN_WEBHOOK_PROVIDERS = ['GITHUB', 'GITLAB'];

    private const PASSWORD_WORDS = ['PASSWORD', 'PASSWD', 'PASS', 'PWD'];

    private const RANDOM_WORDS = ['SECRET', 'TOKEN', 'SALT', 'SIGNING', 'HMAC', 'PEPPER', 'NONCE'];

    /** Word pairs that mean a credential issued by another service, whatever the prefix. */
    private const EXTERNAL_PHRASES = [
        ['API', 'KEY'], ['API', 'TOKEN'], ['API', 'SECRET'], ['ACCESS', 'TOKEN'], ['ACCESS', 'KEY'],
        ['AUTH', 'TOKEN'], ['CLIENT', 'SECRET'], ['CONSUMER', 'SECRET'], ['REFRESH', 'TOKEN'], ['SECRET', 'KEY'],
    ];

    private const EXTERNAL_WORDS = ['DSN', 'WEBHOOK', 'CONNECTION'];

    /** Letters and digits only, so values are safe unquoted in a .env file and in URLs. */
    private const ALPHANUMERIC = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';

    /** Symbols that need no quoting or escaping in a .env file. */
    private const SAFE_SYMBOLS = '!%*+-.:=?@^_~';

    private const WORDPRESS_KEYS = [
        'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY',
        'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT',
    ];

    /**
     * The generator for a key, or null when it doesn't look like a secret.
     *
     * @param  array<string, string>  $environment  the environment's other values (APP_CIPHER, for one)
     */
    public function for(string $key, array $environment = []): ?SecretGenerator
    {
        $words = self::words($key);
        $joined = implode('_', $words);

        if ($words === []) {
            return null;
        }

        return $this->specific($joined, $environment) ?? $this->generic($key, $words);
    }

    /**
     * Splits snake_case, kebab-case, dotted and camel/PascalCase keys into upper-case words.
     *
     * @return list<string>
     */
    public static function words(string $key): array
    {
        $spaced = preg_replace(['/([a-z0-9])([A-Z])/', '/([A-Z]+)([A-Z][a-z])/'], '$1_$2', trim($key)) ?? trim($key);

        return array_values(array_filter(preg_split('/[^A-Z0-9]+/', strtoupper($spaced)) ?: [], fn (string $word): bool => $word !== ''));
    }

    /**
     * Keys whose exact name implies a format.
     *
     * @param  array<string, string>  $environment
     */
    private function specific(string $key, array $environment): ?SecretGenerator
    {
        return match (true) {
            $key === 'APP_KEY' => new SecretGenerator(
                'laravel-app-key', 'Generate APP_KEY', 'value', ['APP_KEY'],
                fn () => ['APP_KEY' => self::laravelAppKey($environment['APP_CIPHER'] ?? 'AES-256-CBC')],
                note: 'The current key moves to APP_PREVIOUS_KEYS so existing encrypted data and sessions keep working.',
            ),
            in_array($key, ['PASSPORT_PRIVATE_KEY', 'PASSPORT_PUBLIC_KEY'], true) => new SecretGenerator(
                'passport-keys', 'Generate Passport key pair', 'pair', ['PASSPORT_PRIVATE_KEY', 'PASSPORT_PUBLIC_KEY'],
                function (): array {
                    [$private, $public] = self::rsaKeyPair(4096);

                    return ['PASSPORT_PRIVATE_KEY' => $private, 'PASSPORT_PUBLIC_KEY' => $public];
                },
                publicKeys: ['PASSPORT_PUBLIC_KEY'],
                note: 'Replaces both keys. Every OAuth access token signed with the old key stops working, so connected clients sign in again.',
            ),
            in_array($key, ['VAPID_PUBLIC_KEY', 'VAPID_PRIVATE_KEY'], true) => new SecretGenerator(
                'vapid-keys', 'Generate VAPID key pair', 'pair', ['VAPID_PUBLIC_KEY', 'VAPID_PRIVATE_KEY'],
                function (): array {
                    [$public, $private] = self::vapidKeyPair();

                    return ['VAPID_PUBLIC_KEY' => $public, 'VAPID_PRIVATE_KEY' => $private];
                },
                publicKeys: ['VAPID_PUBLIC_KEY'],
                note: 'Replaces both keys. Existing push subscriptions stop working until browsers subscribe again.',
            ),
            $key === 'REVERB_APP_ID' => self::value('reverb-app-id', 'Generate app ID', $key, fn () => (string) random_int(100000, 999999)),
            in_array($key, ['REVERB_APP_KEY', 'REVERB_APP_SECRET'], true) => self::value(
                'reverb-credential', 'Generate', $key, fn () => self::randomString(20, 'abcdefghijklmnopqrstuvwxyz0123456789'),
                $key === 'REVERB_APP_KEY' ? 'Front ends that embed VITE_REVERB_APP_KEY need rebuilding.' : null,
            ),
            $key === 'SECRET_KEY_BASE' => self::value('rails-secret-key-base', 'Generate secret', $key, fn () => bin2hex(random_bytes(64))),
            in_array($key, ['SECRET_KEY', 'DJANGO_SECRET_KEY'], true) => self::value(
                'django-secret-key', 'Generate secret key', $key, fn () => self::randomString(50, 'abcdefghijklmnopqrstuvwxyz0123456789!@%^&*(-_=+)'),
            ),
            in_array($key, ['AUTH_SECRET', 'NEXTAUTH_SECRET', 'BETTER_AUTH_SECRET', 'PAYLOAD_SECRET'], true) => self::value(
                'base64-secret', 'Generate secret', $key, fn () => base64_encode(random_bytes(32)),
            ),
            $key === 'APP_KEYS' => self::value(
                'strapi-app-keys', 'Generate app keys', $key,
                fn () => implode(',', array_map(fn () => base64_encode(random_bytes(16)), range(1, 4))),
            ),
            in_array($key, ['API_TOKEN_SALT', 'ADMIN_JWT_SECRET', 'TRANSFER_TOKEN_SALT'], true) => self::value(
                'strapi-secret', 'Generate secret', $key, fn () => base64_encode(random_bytes(16)),
            ),
            in_array($key, self::WORDPRESS_KEYS, true) => self::value(
                'wordpress-salt', 'Generate key', $key, fn () => self::randomString(64, self::ALPHANUMERIC . self::SAFE_SYMBOLS),
            ),
            $key === 'CRAFT_SECURITY_KEY' => self::value('craft-security-key', 'Generate key', $key, fn () => self::randomString(32, self::ALPHANUMERIC)),
            $key === 'APP_SECRET' => self::value('symfony-app-secret', 'Generate secret', $key, fn () => bin2hex(random_bytes(16))),
            $key === 'CIPHERSWEET_KEY' => self::value('hex-secret', 'Generate key', $key, fn () => bin2hex(random_bytes(32))),
            default => null,
        };
    }

    /**
     * Rules based on the words in a key, for everything without a specific format.
     *
     * @param  list<string>  $words
     */
    private function generic(string $key, array $words): ?SecretGenerator
    {
        $joined = implode('', $words);
        $looksSecret = array_intersect($words, [...self::PASSWORD_WORDS, ...self::RANDOM_WORDS, 'KEY', 'PASSPHRASE', ...self::EXTERNAL_WORDS]) !== []
            || str_contains($joined, 'CONNECTIONSTRING');

        if (!$looksSecret) {
            return null;
        }

        $providerWord = collect($words)->first(fn (string $word) => isset(self::PROVIDERS[$word]));
        $isWebhookSecret = in_array('WEBHOOK', $words, true) && array_intersect($words, ['SECRET', 'TOKEN']) !== [];

        // A webhook secret is chosen by you, then pasted into the sender, unless the
        // provider issues it (Stripe's whsec_..., for one).
        if ($isWebhookSecret && ($providerWord === null || in_array($providerWord, self::SELF_CHOSEN_WEBHOOK_PROVIDERS, true))) {
            return self::value('hex-secret', 'Generate secret', $key, fn () => bin2hex(random_bytes(32)),
                'Paste the new secret into the service that sends the webhooks too.');
        }

        if ($providerWord !== null) {
            return self::external($key, self::PROVIDERS[$providerWord]);
        }

        $isKeyMaterial = array_intersect($words, ['PUBLIC', 'PRIVATE', 'PASSPHRASE']) !== [];

        // JWT signing secrets are shared HMAC secrets the app generates itself.
        // Public and private keys are PEM pairs and a passphrase protects one.
        if ((in_array('JWT', $words, true) || self::hasPhrase($words, ['SIGNING', 'KEY']))
            && array_intersect($words, ['SECRET', 'KEY']) !== []
            && !$isKeyMaterial) {
            return self::value('hex-secret', 'Generate secret', $key, fn () => bin2hex(random_bytes(32)));
        }

        if ($isKeyMaterial && in_array('JWT', $words, true)) {
            return self::external($key, null);
        }

        $isExternal = collect(self::EXTERNAL_PHRASES)->contains(fn (array $phrase) => self::hasPhrase($words, $phrase))
            || array_intersect($words, self::EXTERNAL_WORDS) !== []
            || str_contains($joined, 'CONNECTIONSTRING');

        if ($isExternal) {
            return self::external($key, null);
        }

        if (array_intersect($words, self::PASSWORD_WORDS) !== []) {
            return new SecretGenerator('password', 'Generate password', 'password', [$key], fn () => [$key => self::password()]);
        }

        if (array_intersect($words, self::RANDOM_WORDS) !== []) {
            return self::value('hex-secret', 'Generate secret', $key, fn () => bin2hex(random_bytes(32)));
        }

        // A bare *_KEY with no known issuer could be either, so don't guess.
        return self::external($key, null);
    }

    /**
     * @param  callable(): string  $make
     */
    private static function value(string $id, string $label, string $key, callable $make, ?string $note = null): SecretGenerator
    {
        return new SecretGenerator($id, $label, 'value', [$key], fn () => [$key => $make()], note: $note);
    }

    private static function external(string $key, ?string $issuer): SecretGenerator
    {
        return new SecretGenerator('external', 'Issued elsewhere', 'external', [$key], issuer: $issuer);
    }

    /**
     * @param  list<string>  $words
     * @param  list<string>  $phrase
     */
    private static function hasPhrase(array $words, array $phrase): bool
    {
        foreach (array_keys($words) as $start) {
            if (array_slice($words, $start, count($phrase)) === $phrase) {
                return true;
            }
        }

        return false;
    }

    /** Laravel's APP_KEY format for the given cipher, as `php artisan key:generate` makes it. */
    public static function laravelAppKey(string $cipher = 'AES-256-CBC'): string
    {
        return 'base64:' . base64_encode(Encrypter::generateKey($cipher));
    }

    /** A 32-character password of letters and digits, at least one of each. */
    public static function password(int $length = 32): string
    {
        do {
            $password = self::randomString($length, self::ALPHANUMERIC);
        } while (!preg_match('/\d/', $password) || !preg_match('/[A-Za-z]/', $password));

        return $password;
    }

    /** Picks uniformly from an alphabet using a cryptographically secure source. */
    public static function randomString(int $length, string $alphabet): string
    {
        $max = strlen($alphabet) - 1;
        $out = '';

        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, $max)];
        }

        return $out;
    }

    /**
     * An RSA key pair as PEM strings, like `php artisan passport:keys`.
     *
     * @return array{0: string, 1: string} private, public
     */
    public static function rsaKeyPair(int $bits = 4096): array
    {
        $key = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        if ($key === false || !openssl_pkey_export($key, $private)) {
            throw new RuntimeException('Could not generate an RSA key pair.');
        }

        $details = openssl_pkey_get_details($key);

        return [$private, $details['key']];
    }

    /**
     * A Web Push (VAPID) key pair: the uncompressed P-256 public point and the
     * private scalar, both base64url without padding.
     *
     * @return array{0: string, 1: string} public, private
     */
    public static function vapidKeyPair(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $details = $key === false ? false : openssl_pkey_get_details($key);

        if ($details === false || !isset($details['ec'])) {
            throw new RuntimeException('Could not generate a VAPID key pair.');
        }

        $pad = fn (string $bytes) => str_pad($bytes, 32, "\0", STR_PAD_LEFT);
        $base64Url = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        return [
            $base64Url("\x04" . $pad($details['ec']['x']) . $pad($details['ec']['y'])),
            $base64Url($pad($details['ec']['d'])),
        ];
    }
}
