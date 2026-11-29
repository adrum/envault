<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Passport\Passport;
use Laravel\Passport\AccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * The MCP endpoint is OAuth only. `auth:api` also accepts Passport personal
 * access tokens, which never expire on their own and skip the consent screen,
 * so refuse any token minted by a personal access client.
 */
class RejectPersonalAccessTokens
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof AccessToken && filled($token->oauth_client_id)) {
            // The guard has already refused tokens whose client is unknown or revoked.
            $client = Passport::client()->newQuery()->find($token->oauth_client_id);

            if ($client?->hasGrantType('personal_access')) {
                return response()->json([
                    'error' => 'Personal access tokens cannot be used with the Envault MCP server. Connect through OAuth instead (in Claude Code: run /mcp and sign in).',
                ], 403);
            }
        }

        return $next($request);
    }
}
