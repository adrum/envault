<?php

use Illuminate\Http\Request;
use Sentry\Laravel\Integration;
use Illuminate\Foundation\Application;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\AuthenticateSessionExpiration;
use League\OAuth2\Server\Exception\OAuthServerException;
use Laravel\Passport\Exceptions\InvalidAuthTokenException;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(Bepsvpt\SecureHeaders\SecureHeadersMiddleware::class);
        $middleware->replace(
            Illuminate\Http\Middleware\TrustProxies::class,
            Monicahq\Cloudflare\Http\Middleware\TrustProxies::class
        );

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            AuthenticateSessionExpiration::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        Integration::handles($exceptions);

        // An expired or revoked bearer token is the MCP client's cue to refresh, not an error.
        $exceptions->dontReportWhen(
            fn (Throwable $e): bool => $e instanceof OAuthServerException && $e->getErrorType() === 'access_denied',
        );

        // Passport keeps one pending authorization per session, so a connector retry
        // or second tab makes an open consent page stale. Approving it would otherwise
        // be a silent 403. prepareException() has already wrapped the original
        // InvalidAuthTokenException by the time render callbacks run.
        $exceptions->render(function (AccessDeniedHttpException $e, Request $request) {
            if (!$e->getPrevious() instanceof InvalidAuthTokenException) {
                return null;
            }

            return inertia('auth/oauth-authorize-expired')
                ->toResponse($request)
                ->setStatusCode(409);
        });
    })->create();
