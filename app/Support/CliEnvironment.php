<?php

namespace App\Support;

use App\Models\App;
use App\Models\User;
use App\Models\Environment;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Works out which environment a CLI request is for. Setup records the
 * environment on the API token it issues (as an `environment:{id}` ability),
 * so later pulls keep returning that environment's variables. A request can
 * also name one explicitly; tokens issued before environments were recorded
 * fall back to the app's default (first) environment, where every variable
 * lived before environments existed.
 */
class CliEnvironment
{
    public const ABILITY_PREFIX = 'environment:';

    /**
     * The OAuth scope that lets the Envault CLI read variable values. Only the
     * CLI can be granted it (see mayReadValues); MCP connectors never are.
     */
    public const SCOPE = 'cli:read';

    /**
     * Whether an OAuth client may be granted SCOPE: the Envault CLI's own
     * device-flow client, or (for CLI 0.3 and 0.4, which sign in through a
     * loopback callback) a client redirecting to the signing-in computer.
     */
    public static function mayReadValues(?string $clientId, ?string $redirectUri = null): bool
    {
        return CliOAuthClient::is($clientId) || self::isLoopbackRedirect($redirectUri);
    }

    /**
     * Whether an OAuth redirect URI lands on the signing-in computer itself,
     * as the CLI's sign-in does. Hosted connectors redirect elsewhere.
     */
    public static function isLoopbackRedirect(?string $redirectUri): bool
    {
        $parts = parse_url((string) $redirectUri);

        return is_array($parts)
            && ($parts['scheme'] ?? null) === 'http'
            && !isset($parts['user'], $parts['pass'])
            && in_array($parts['host'] ?? null, ['localhost', '127.0.0.1', '[::1]'], true);
    }

    public static function ability(Environment $environment): string
    {
        return self::ABILITY_PREFIX . $environment->id;
    }

    /**
     * @return Environment|null null when $requested names an environment the app doesn't have
     */
    public static function resolve(App $app, User $user, ?string $requested): ?Environment
    {
        if (filled($requested)) {
            return $app->environments()
                ->where(fn ($query) => is_numeric($requested)
                    ? $query->whereKey((int) $requested)->orWhere('slug', $requested)
                    : $query->where('slug', $requested))
                ->first();
        }

        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            foreach ($token->abilities ?? [] as $ability) {
                if (str_starts_with($ability, self::ABILITY_PREFIX)) {
                    $environment = $app->environments()->whereKey((int) substr($ability, strlen(self::ABILITY_PREFIX)))->first();

                    if ($environment !== null) {
                        return $environment;
                    }
                }
            }
        }

        return $app->environments()->orderBy('id')->first();
    }

    /**
     * @return array{id: int, label: string, slug: string}
     */
    public static function describe(Environment $environment): array
    {
        return ['id' => $environment->id, 'label' => $environment->label, 'slug' => $environment->slug];
    }
}
