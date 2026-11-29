<?php

namespace App\Actions\Rotation;

use App\Models\User;
use App\Models\LogEntry;
use App\Models\RotationRequest;
use App\Enums\RotationResolution;
use App\Support\Webhooks\WebhookEvents;
use App\Support\Webhooks\WebhookDispatcher;

/**
 * Closes an open rotation request as rotated or dismissed, recording it in
 * the audit log and notifying webhook subscribers.
 */
class ResolveRotationRequest
{
    public function __construct(private WebhookDispatcher $webhooks) {}

    public function handle(RotationRequest $request, RotationResolution $resolution, ?User $user, ?string $note = null): void
    {
        if (!$request->isOpen()) {
            return;
        }

        $request->resolve($resolution, $user, $note);
        $request->loadMissing(['variable.app', 'environment']);

        $variable = $request->variable;
        $verb = $resolution === RotationResolution::ROTATED ? 'Rotated' : 'Dismissed the rotation flag on';

        LogEntry::create([
            'action' => $resolution === RotationResolution::ROTATED ? 'rotation_completed' : 'rotation_dismissed',
            'description' => "{$verb} variable \"{$variable->key}\" in \"{$variable->app->name}\"" . ($note ? ": {$note}" : ''),
            'loggable_type' => 'variable',
            'loggable_id' => $variable->id,
            'user_id' => $user?->id,
        ]);

        $this->webhooks->dispatch(
            WebhookEvents::ROTATION_RESOLVED,
            $variable->app,
            $request->environment,
            $user,
            [
                'variable' => $variable,
                'rotation' => [
                    'batch_id' => $request->batch_id,
                    'resolution' => $resolution->value,
                    'note' => $note,
                    'requested_at' => $request->created_at?->toIso8601String(),
                ],
            ],
        );
    }
}
