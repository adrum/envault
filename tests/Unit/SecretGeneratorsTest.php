<?php

use App\Support\Generators\SecretGenerators;

test('it classifies keys by what Envault can generate', function (string $key, ?string $type, ?string $id = null, ?string $issuer = null) {
    $generator = (new SecretGenerators)->for($key);

    expect($generator?->type)->toBe($type);

    if ($id !== null) {
        expect($generator->id)->toBe($id);
    }

    if ($issuer !== null) {
        expect($generator->issuer)->toBe($issuer);
    }
})->with([
    ['APP_KEY', 'value', 'laravel-app-key'],
    ['PASSPORT_PRIVATE_KEY', 'pair', 'passport-keys'],
    ['PASSPORT_PUBLIC_KEY', 'pair', 'passport-keys'],
    ['VAPID_PUBLIC_KEY', 'pair', 'vapid-keys'],
    ['REVERB_APP_SECRET', 'value', 'reverb-credential'],
    ['SECRET_KEY_BASE', 'value', 'rails-secret-key-base'],
    ['SECRET_KEY', 'value', 'django-secret-key'],
    ['AUTH_SECRET', 'value', 'base64-secret'],
    ['APP_KEYS', 'value', 'strapi-app-keys'],
    ['NONCE_SALT', 'value', 'wordpress-salt'],
    ['DB_PASSWORD', 'password'],
    ['MailSettings__Password', 'password'],
    ['JWT_SECRET', 'value', 'hex-secret'],
    ['MERCURE_JWT_SECRET', 'value', 'hex-secret'],
    ['MERCURE_PUBLISHER_JWT_KEY', 'value', 'hex-secret'],
    ['Jwt__SigningKey', 'value', 'hex-secret'],
    ['HASH_SALT', 'value', 'hex-secret'],
    ['GITHUB_WEBHOOK_SECRET', 'value', 'hex-secret'],
    ['WEBHOOK_SECRET', 'value', 'hex-secret'],
    ['STRIPE_WEBHOOK_SECRET', 'external', null, 'Stripe'],
    ['STRIPE_SECRET', 'external', null, 'Stripe'],
    ['AWS_SECRET_ACCESS_KEY', 'external', null, 'AWS'],
    ['Stripe__ApiKey', 'external', null, 'Stripe'],
    ['OPENWEATHER_API_KEY', 'external'],
    ['OAUTH_CLIENT_SECRET', 'external'],
    ['JWT_PUBLIC_KEY', 'external'],
    ['JWT_PASSPHRASE', 'external'],
    ['SENTRY_LARAVEL_DSN', 'external', null, 'Sentry'],
    ['LICENSE_KEY', 'external'],
    ['APP_NAME', null],
    ['DB_HOST', null],
    ['MailSettings__FromEmail', null],
    ['', null],
]);

test('generated values match each format', function () {
    $generators = new SecretGenerators;
    $value = fn (string $key) => $generators->for($key)->generate()[$key];

    expect(strlen(base64_decode(substr($value('APP_KEY'), 7))))->toBe(32)
        ->and($value('SECRET_KEY_BASE'))->toMatch('/^[0-9a-f]{128}$/')
        ->and($value('JWT_SECRET'))->toMatch('/^[0-9a-f]{64}$/')
        ->and($value('DB_PASSWORD'))->toMatch('/^[A-Za-z0-9]{32}$/')
        ->and($value('REVERB_APP_SECRET'))->toMatch('/^[a-z0-9]{20}$/')
        ->and($value('REVERB_APP_ID'))->toMatch('/^\d{6}$/')
        ->and(strlen(base64_decode($value('AUTH_SECRET'), true)))->toBe(32)
        ->and(explode(',', $value('APP_KEYS')))->toHaveCount(4)
        ->and($value('NONCE_SALT'))->toHaveLength(64)->not->toMatch('/["\'`$#\\\\\s]/');

    expect($value('JWT_SECRET'))->not->toBe($value('JWT_SECRET'));
});

test('APP_KEY follows the environment cipher', function () {
    $key = (new SecretGenerators)->for('APP_KEY', ['APP_CIPHER' => 'AES-128-CBC'])->generate()['APP_KEY'];

    expect(strlen(base64_decode(substr($key, 7))))->toBe(16);
});

test('the Passport pair is a matching RSA-4096 key pair', function () {
    $pair = (new SecretGenerators)->for('PASSPORT_PUBLIC_KEY')->generate();

    $private = openssl_pkey_get_private($pair['PASSPORT_PRIVATE_KEY']);
    $public = openssl_pkey_get_public($pair['PASSPORT_PUBLIC_KEY']);

    expect(openssl_pkey_get_details($private)['bits'])->toBe(4096);

    openssl_sign('envault', $signature, $private, OPENSSL_ALGO_SHA256);
    expect(openssl_verify('envault', $signature, $public, OPENSSL_ALGO_SHA256))->toBe(1);
});

test('the VAPID pair is an uncompressed P-256 public key and a 32-byte private key', function () {
    $pair = (new SecretGenerators)->for('VAPID_PRIVATE_KEY')->generate();
    $decode = fn (string $value) => base64_decode(strtr($value, '-_', '+/'), true);

    $public = $decode($pair['VAPID_PUBLIC_KEY']);

    expect(strlen($public))->toBe(65)
        ->and($public[0])->toBe("\x04")
        ->and(strlen($decode($pair['VAPID_PRIVATE_KEY'])))->toBe(32)
        ->and($pair['VAPID_PUBLIC_KEY'])->not->toContain('=');
});
