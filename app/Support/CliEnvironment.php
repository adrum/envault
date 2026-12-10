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
     * The OAuth scope that lets the Envault CLI create environments and
     * variables and save values, within what the person may do in the web app.
     * The CLI always asks for it; the person grants it by ticking "Allow
     * changes" on the approval screen, which is off by default.
     */
    public const WRITE_SCOPE = 'cli:write';

    /**
     * The OAuth scope that lets the Envault CLI propose changes: they queue
     * as a proposal that someone approves in the web app. The level for AI
     * agents, chosen on the approval screen.
     */
    public const PROPOSE_SCOPE = 'cli:propose';

    /** Every scope only the Envault CLI's own client may be granted. */
    public const SCOPES = [self::SCOPE, self::PROPOSE_SCOPE, self::WRITE_SCOPE];

    /**
     * Whether an OAuth client may be granted SCOPE: only the Envault CLI's own
     * device-flow client. Clients that register through MCP's dynamic
     * registration never can, whatever they redirect to.
     */
    public static function mayReadValues(?string $clientId): bool
    {
        return CliOAuthClient::is($clientId);
    }

    /**
     * Finds an app by id or slug, or fails with a 404.
     */
    public static function app(string $app): App
    {
        return App::query()
            ->where(fn ($query) => is_numeric($app) ? $query->whereKey((int) $app)->orWhere('slug', $app) : $query->where('slug', $app))
            ->firstOrFail();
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
     * @return array{id: int, label: string, slug: string, type: string|null, is_local: bool}
     */
    public static function describe(Environment $environment): array
    {
        return [
            'id' => $environment->id,
            'label' => $environment->label,
            'slug' => $environment->slug,
            'type' => $environment->environmentType?->name,
            'is_local' => (bool) $environment->environmentType?->is_local,
        ];
    }
}
