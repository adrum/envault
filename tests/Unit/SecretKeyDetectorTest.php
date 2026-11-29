<?php

use App\Support\Rotation\SecretKeyDetector;

test('it recognizes secret keys in snake, camel and Pascal case', function (string $key, bool $isSecret) {
    expect((new SecretKeyDetector)->isSecret($key))->toBe($isSecret);
})->with([
    ['APP_KEY', true],
    ['DB_PASSWORD', true],
    ['AWS_SECRET_ACCESS_KEY', true],
    ['MailSettings__Password', true],
    ['MailSettings__AzureCommunicationServicesConnectionString', true],
    ['ConnectionStrings__DefaultConnection', true],
    ['Stripe__ApiKey', true],
    ['JwtSecret', true],
    ['APP_NAME', false],
    ['MailSettings__FromEmail', false],
    ['MailSettings__Host', false],
    ['HtmlToPdfUrl', false],
    ['InvoicingRefreshTimeout', false],
    ['STRIPE_KEY', false],
    ['STRIPE_PUBLISHABLE_KEY', false],
    ['VITE_REVERB_APP_KEY', false],
]);
