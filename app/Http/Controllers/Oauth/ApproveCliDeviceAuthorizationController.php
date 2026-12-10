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
 * Envault CLI's own, whoever clicks approve. Write access is opt-in: the
 * person chooses read only (the default), propose changes (cli:propose, which
 * queues them for approval) or make changes directly (cli:write), and the
 * scopes they didn't choose are dropped from the device code before it is
 * approved.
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

        // "read" (the default), "propose" or "direct"; allow_writes=1 is the
        // older checkbox and means direct.
        $level = $request->input('write_access', $request->boolean('allow_writes') ? 'direct' : 'read');
        $drop = match ($level) {
            'direct' => [],
            'propose' => [CliEnvironment::WRITE_SCOPE],
            default => [CliEnvironment::WRITE_SCOPE, CliEnvironment::PROPOSE_SCOPE],
        };

        if ($scopes->intersect($drop)->isNotEmpty()) {
            Passport::deviceCode()->newQuery()->whereKey($deviceCode->getIdentifier())->update([
                'scopes' => json_encode($scopes->diff($drop)->values()->all()),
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
