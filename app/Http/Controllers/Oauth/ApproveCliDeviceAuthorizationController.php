<?php

namespace App\Http\Controllers\Oauth;

use Illuminate\Http\Request;
use Laravel\Passport\Passport;
use App\Support\CliEnvironment;
use Laravel\Passport\Contracts\ApprovedDeviceAuthorizationResponse;
use Laravel\Passport\Http\Controllers\ApproveDeviceAuthorizationController;

/**
 * Approves a device-flow sign-in.
 *
 * It refuses to hand the CLI scopes to any device client other than the
 * Envault CLI's own, whoever clicks approve. Write access is opt-in: unless
 * "Allow changes" was ticked, cli:write is dropped from the device code before
 * it is approved, so the token is read-only.
 *
 * Registered over Passport's POST /oauth/device/authorize in routes/web.php,
 * which loads after Passport's routes, so it wins.
 */
class ApproveCliDeviceAuthorizationController extends ApproveDeviceAuthorizationController
{
    public function __invoke(Request $request, ApprovedDeviceAuthorizationResponse $response): ApprovedDeviceAuthorizationResponse
    {
        $deviceCode = $this->getDeviceCodeFromSession($request);

        $scopes = collect($deviceCode->getScopes())->map(fn ($scope): string => $scope->getIdentifier());

        abort_if(
            $scopes->intersect(CliEnvironment::SCOPES)->isNotEmpty()
                && !CliEnvironment::mayReadValues($deviceCode->getClient()->getIdentifier()),
            403,
            'Only the Envault CLI can be given access to variable values.',
        );

        if ($scopes->contains(CliEnvironment::WRITE_SCOPE) && !$request->boolean('allow_writes')) {
            Passport::deviceCode()->newQuery()->whereKey($deviceCode->getIdentifier())->update([
                'scopes' => json_encode($scopes->reject(fn (string $scope): bool => $scope === CliEnvironment::WRITE_SCOPE)->values()->all()),
            ]);
        }

        $this->withErrorHandling(fn () => $this->server->completeDeviceAuthorizationRequest(
            $deviceCode->getIdentifier(),
            $deviceCode->getUserIdentifier(),
            true,
        ));

        return $response;
    }
}
