<?php

use Laravel\Mcp\Facades\Mcp;
use App\Support\McpTokenScope;
use Laravel\Mcp\Server\Registrar;
use App\Mcp\Servers\EnvaultServer;
use Illuminate\Support\Facades\Route;
use App\Http\Middleware\RejectPersonalAccessTokens;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;

/**
 * Local stdio transport for someone with shell access to the server. It has no
 * signed-in user, so reads see every app and writes refuse.
 */
Mcp::local('envault', EnvaultServer::class);

/**
 * OAuth only: `api` is the Passport guard. Sanctum tokens (used by the CLI and
 * the Vault API) are deliberately not accepted here, and Passport personal
 * access tokens are refused so every connection goes through the consent screen.
 */
Mcp::web('mcp', EnvaultServer::class)
    ->middleware(['auth:api', RejectPersonalAccessTokens::class, 'throttle:60,1'])
    ->name('mcp.server');

/**
 * `.well-known` discovery documents and dynamic client registration.
 */
Mcp::oauthRoutes();

/**
 * Registration is unauthenticated and the package adds no throttle. The last
 * route registered for the same method and URI wins, so this replaces it.
 */
Route::post('oauth/register', OAuthRegisterController::class)
    ->middleware('throttle:10,1')
    ->name('mcp.oauth.register');

/**
 * Re-register the discovery documents so `scopes_supported` advertises
 * mcp:read and mcp:write (laravel/mcp hardcodes mcp:use). The nested `{path}`
 * variants are the ones clients hit: every 401 points at them.
 */
$mcpScopesSupported = [Registrar::OAUTH_SCOPE, McpTokenScope::READ, McpTokenScope::WRITE];

$protectedResource = fn (string $resource) => response()->json([
    'resource' => $resource,
    'authorization_servers' => [config('mcp.authorization_server') ?? url('/')],
    'scopes_supported' => $mcpScopesSupported,
]);

$authorizationServer = fn () => response()->json([
    'issuer' => config('mcp.authorization_server') ?? url('/'),
    'authorization_endpoint' => route('passport.authorizations.authorize'),
    'token_endpoint' => route('passport.token'),
    'registration_endpoint' => route('mcp.oauth.register'),
    'response_types_supported' => ['code'],
    'code_challenge_methods_supported' => ['S256'],
    'scopes_supported' => $mcpScopesSupported,
    'grant_types_supported' => ['authorization_code', 'refresh_token'],
    'token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post'],
]);

Route::get('/.well-known/oauth-protected-resource', fn () => $protectedResource(url('/')))
    ->name('mcp.oauth.protected-resource');

Route::get('/.well-known/oauth-protected-resource/{path}', fn (string $path) => $protectedResource(url('/' . $path)))
    ->where('path', '.*')
    ->name('mcp.oauth.protected-resource.nested');

Route::get('/.well-known/oauth-authorization-server', $authorizationServer)
    ->name('mcp.oauth.authorization-server');

Route::get('/.well-known/oauth-authorization-server/{path}', $authorizationServer)
    ->where('path', '.*')
    ->name('mcp.oauth.authorization-server.nested');
