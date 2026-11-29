<?php

namespace App\Support;

use Laravel\Mcp\Server\Registrar;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\Contracts\ScopeAuthorizable;

/**
 * The single place that decides whether the current MCP request may call an
 * `mcp:read` or `mcp:write` tool.
 *
 * The MCP route authenticates with Passport only (routes/ai.php), whose guard
 * attaches the OAuth access token to the user. `mcp:use`, the scope
 * laravel/mcp grants by default, is kept as an alias for both.
 */
class McpTokenScope
{
    public const READ = 'mcp:read';

    public const WRITE = 'mcp:write';

    public static function allowsRead(): bool
    {
        return self::allows(self::READ);
    }

    public static function allowsWrite(): bool
    {
        return self::allows(self::WRITE);
    }

    public static function allows(string $scope): bool
    {
        $token = Auth::user()?->currentAccessToken();

        // Only a Passport token carries MCP scopes. With none in play (the local
        // stdio server) there is nothing to narrow; write tools refuse there on
        // their own because no user is signed in.
        if (!$token instanceof ScopeAuthorizable) {
            return true;
        }

        return $token->can(Registrar::OAUTH_SCOPE) || $token->can($scope);
    }
}
