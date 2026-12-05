<?php

namespace App\Http\Controllers\Oauth;

use Illuminate\Http\Request;
use App\Support\CliEnvironment;
use Laravel\Passport\Contracts\ApprovedDeviceAuthorizationResponse;
use Laravel\Passport\Http\Controllers\ApproveDeviceAuthorizationController;

/**
 * Approves a device-flow sign-in, refusing to hand variable values to any
 * device client other than the Envault CLI's own, whoever clicks approve.
 *
 * Registered over Passport's POST /oauth/device/authorize in routes/web.php,
 * which loads after Passport's routes, so it wins.
 */
class ApproveCliDeviceAuthorizationController extends ApproveDeviceAuthorizationController
{
    public function __invoke(Request $request, ApprovedDeviceAuthorizationResponse $response): ApprovedDeviceAuthorizationResponse
    {
        $deviceCode = $this->getDeviceCodeFromSession($request);

        $requestsValues = collect($deviceCode->getScopes())
            ->contains(fn ($scope): bool => $scope->getIdentifier() === CliEnvironment::SCOPE);

        abort_if(
            $requestsValues && !CliEnvironment::mayReadValues($deviceCode->getClient()->getIdentifier()),
            403,
            'Only the Envault CLI can be given access to variable values.',
        );

        $this->withErrorHandling(fn () => $this->server->completeDeviceAuthorizationRequest(
            $deviceCode->getIdentifier(),
            $deviceCode->getUserIdentifier(),
            true,
        ));

        return $response;
    }
}
