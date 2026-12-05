<?php

namespace App\Support;

use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Laravel\Passport\ClientRepository;

/**
 * The OAuth client the Envault CLI signs in as with the device flow: the CLI
 * shows a short code, the person approves it in the browser, and the CLI
 * polls for the token. There is no redirect, so it works over SSH and doesn't
 * depend on MCP_REDIRECT_DOMAINS.
 *
 * Envault creates the client itself the first time it is needed. Dynamic
 * registration only ever creates authorization code clients, so no one else
 * can register a device client that passes for this one.
 */
class CliOAuthClient
{
    public const NAME = 'Envault CLI';

    public const DEVICE_GRANT = 'urn:ietf:params:oauth:grant-type:device_code';

    public static function find(): ?Client
    {
        return Passport::client()->newQuery()
            ->where('name', self::NAME)
            ->whereNull('secret')
            ->whereNull('owner_id')
            ->where('revoked', false)
            ->orderBy('created_at')
            ->get()
            ->first(fn (Client $client): bool => in_array(self::DEVICE_GRANT, $client->grant_types ?? [], true));
    }

    public static function get(): Client
    {
        return self::find()
            ?? app(ClientRepository::class)->createDeviceAuthorizationGrantClient(self::NAME, confidential: false);
    }

    public static function is(?string $clientId): bool
    {
        return $clientId !== null && self::find()?->getKey() === $clientId;
    }
}
