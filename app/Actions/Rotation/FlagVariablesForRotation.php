<?php

namespace App\Actions\Rotation;

use App\Models\User;
use App\Models\LogEntry;
use App\Models\Variable;
use Illuminate\Support\Str;
use App\Enums\RotationSource;
use App\Models\RotationRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use App\Support\Webhooks\WebhookEvents;
use App\Support\Rotation\SecretFingerprint;
use App\Support\Webhooks\WebhookDispatcher;
use App\Notifications\RotationRequestedNotification;

/**
 * The single entry point for flagging variables as needing rotation, shared
 * by the web UI, the API and the MCP server so every path logs, notifies and
 * fires webhooks the same way.
 */
class FlagVariablesForRotation
{
    public function __construct(
        private SecretFingerprint $fingerprints,
        private WebhookDispatcher $webhooks,
    ) {}

    /**
     * Flag each variable that does not already have an open request.
     *
     * @param  iterable<Variable>  $variables
     * @return array{created: Collection<int, RotationRequest>, already_flagged: Collection<int, Variable>}
     */
    public function handle(iterable $variables, string $reason, RotationSource $source, ?User $user): array
    {
        $variables = collect($variables)
            ->unique('id')
            ->each(fn (Variable $variable) => $variable->loadMissing(['app', 'environment', 'openRotationRequest']));

        [$alreadyFlagged, $toFlag] = $variables->partition(fn (Variable $variable) => $variable->openRotationRequest !== null);

        $batchId = $toFlag->count() > 1 ? (string) Str::uuid() : null;

        /** @var Collection<int, RotationRequest> $created */
        $created = DB::transaction(fn () => $toFlag->map(fn (Variable $variable) => RotationRequest::create([
            'variable_id' => $variable->id,
            'environment_id' => $variable->environment_id,
            'app_id' => $variable->app_id,
            'batch_id' => $batchId,
            'reason' => $reason,
            'source' => $source,
            'flagged_fingerprint' => $this->currentFingerprint($variable),
            'requested_by' => $user?->id,
        ]))->values());

        $toFlag->each(fn (Variable $variable) => LogEntry::create([
            'action' => 'rotation_requested',
            'description' => "Flagged variable \"{$variable->key}\" in \"{$variable->app->name}\" for rotation: {$reason}",
            'loggable_type' => 'variable',
            'loggable_id' => $variable->id,
            'user_id' => $user?->id,
        ]));

        $toFlag->groupBy('environment_id')->each(function (Collection $group) use ($reason, $source, $user, $batchId) {
            /** @var Variable $first */
            $first = $group->first();
            $keys = $group->pluck('key')->values()->all();

            if ($first->app->notificationsEnabled()) {
                $first->app->notify(new RotationRequestedNotification($keys, $first->environment->label ?? 'Default', $reason, $user));
            }

            $this->webhooks->dispatch(
                WebhookEvents::ROTATION_REQUESTED,
                $first->app,
                $first->environment,
                $user,
                array_filter([
                    'variable' => $group->count() === 1 ? $first : null,
                    'rotation' => [
                        'batch_id' => $batchId,
                        'reason' => $reason,
                        'source' => $source->value,
                        'keys' => $keys,
                    ],
                ]),
            );
        });

        return ['created' => $created, 'already_flagged' => $alreadyFlagged->values()];
    }

    private function currentFingerprint(Variable $variable): ?string
    {
        $latest = $variable->versions()->latest('id')->first();

        if ($latest === null) {
            return null;
        }

        return $latest->fingerprint ?? $this->fingerprints->forValue($latest->value);
    }
}
