<?php

namespace App\Actions\Proposals;

use App\Models\User;
use App\Models\Proposal;
use App\Models\Variable;
use App\Models\Environment;
use App\Models\ProposalItem;
use App\Support\Rotation\SecretFingerprint;

/**
 * Adds a change to the person's pending proposal for an environment,
 * starting one if needed. Proposing the same key again replaces the earlier
 * change, so a proposal holds at most one change per key.
 */
class QueueChange
{
    public function __construct(private SecretFingerprint $fingerprints) {}

    public function handle(Environment $environment, User $user, string $source, ?string $clientName, string $action, string $key, ?string $value = null): ProposalItem
    {
        $proposal = Proposal::query()
            ->pending()
            ->where('environment_id', $environment->id)
            ->where('proposed_by', $user->id)
            ->where('source', $source)
            ->where('client_name', $clientName)
            ->latest('id')
            ->first()
            ?? Proposal::create([
                'app_id' => $environment->app_id,
                'environment_id' => $environment->id,
                'proposed_by' => $user->id,
                'source' => $source,
                'client_name' => $clientName,
                'status' => Proposal::PENDING,
                'expires_at' => now()->addDays(Proposal::LIFETIME_DAYS),
            ]);

        $variable = $this->activeVariable($environment, $key);
        $latest = $variable?->versions()->latest('id')->first();

        $item = $proposal->items()->updateOrCreate(
            ['key' => $key, 'status' => ProposalItem::PENDING],
            [
                'action' => $action,
                'value' => $action === ProposalItem::GENERATE ? null : $value,
                'existed' => $variable !== null,
                'base_fingerprint' => $latest === null ? null : ($latest->fingerprint ?? $this->fingerprints->forValue((string) $latest->value)),
            ],
        );

        $proposal->touch();

        return $item->setRelation('proposal', $proposal);
    }

    private function activeVariable(Environment $environment, string $key): ?Variable
    {
        return $environment->variables()->where('key', $key)->where('is_commented', false)->first();
    }
}
