<?php

namespace App\Http\Controllers\Oauth;

use Illuminate\Http\Request;
use App\Support\McpTokenScope;
use App\Support\CliEnvironment;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Bridge\Scope;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;

/**
 * Lets the consent screen approve a narrower grant than the client asked for.
 *
 * Passport's own controller approves exactly the scopes in the original
 * request. When "Only allow read access" is ticked and the request implied
 * write access, this narrows it to mcp:read before completing. It only ever
 * narrows.
 *
 * Registered over Passport's POST /oauth/authorize in routes/web.php, which
 * loads after Passport's routes, so it wins.
 */
class ApproveMcpAuthorizationController extends ApproveAuthorizationController
{
    public function approve(Request $request, ResponseInterface $psrResponse): Response
    {
        $authRequest = $this->getAuthRequestFromSession($request);

        $requestsValues = collect($authRequest->getScopes())
            ->contains(fn ($scope): bool => in_array($scope->getIdentifier(), CliEnvironment::SCOPES, true));

        // Reading values is for the Envault CLI's own client only, which signs
        // in with the device flow, never through this one, whatever a client
        // asks for and whoever clicks approve.
        abort_if(
            $requestsValues && !CliEnvironment::mayReadValues($authRequest->getClient()->getIdentifier()),
            403,
            'Only the Envault CLI can be given access to variable values.',
        );

        if ($request->boolean('reduce_to_read_only')) {
            $impliesWrite = collect($authRequest->getScopes())
                ->map(fn ($scope): string => $scope->getIdentifier())
                ->intersect([Registrar::OAUTH_SCOPE, McpTokenScope::WRITE])
                ->isNotEmpty();

            if ($impliesWrite) {
                $authRequest->setScopes([new Scope(McpTokenScope::READ)]);
            }
        }

        $authRequest->setAuthorizationApproved(true);

        return $this->withErrorHandling(fn () => $this->convertResponse(
            $this->server->completeAuthorizationRequest($authRequest, $psrResponse)
        ), $authRequest->getGrantTypeId() === 'implicit');
    }
}
