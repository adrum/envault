<?php

namespace App\Observers;

use App\Models\VariableVersion;
use App\Enums\RotationResolution;
use App\Actions\Rotation\ResolveRotationRequest;

class VariableVersionObserver
{
    /**
     * Close the variable's open rotation request once a different value is
     * saved. Saving the flagged value again (e.g. rolling back to it) leaves
     * the request open.
     */
    public function created(VariableVersion $version): void
    {
        $request = $version->variable()->first()?->openRotationRequest()->first();

        if ($request === null) {
            return;
        }

        if ($request->flagged_fingerprint !== null && hash_equals($request->flagged_fingerprint, (string) $version->fingerprint)) {
            return;
        }

        app(ResolveRotationRequest::class)->handle(
            $request,
            RotationResolution::ROTATED,
            $version->user_id ? $version->user()->first() : null,
        );
    }
}
