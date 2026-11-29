<?php

namespace Tests;

use Laravel\Fortify\Features;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** @var array{private: string, public: string}|null */
    private static ?array $passportKeys = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->configurePassportKeys();
    }

    /**
     * Passport keys are gitignored, and without them every MCP request fails.
     * Generate a pair in memory once per process rather than running
     * passport:keys, which parallel workers would race on.
     */
    private function configurePassportKeys(): void
    {
        if (file_exists(storage_path('oauth-private.key'))) {
            return;
        }

        self::$passportKeys ??= (function (): array {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($key, $private);

            return ['private' => $private, 'public' => openssl_pkey_get_details($key)['key']];
        })();

        config([
            'passport.private_key' => self::$passportKeys['private'],
            'passport.public_key' => self::$passportKeys['public'],
        ]);
    }

    protected function skipUnlessFortifyFeature(string $feature, ?string $message = null): void
    {
        if (!Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
