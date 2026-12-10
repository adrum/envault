<?php

namespace App\Actions\Proposals;

use App\Models\User;
use App\Models\LogEntry;
use App\Models\Proposal;
use App\Models\Variable;
use App\Models\ProposalItem;
use Illuminate\Support\Facades\DB;
use App\Support\Webhooks\WebhookEvents;
use App\Actions\Variables\CreateVariable;
use App\Support\Rotation\SecretFingerprint;
use App\Support\Webhooks\WebhookDispatcher;
use App\Actions\Variables\SaveVariableValue;
use App\Actions\Variables\GenerateAndSaveSecrets;

/**
 * Approves some or all of a proposal's changes and rejects the rest.
 *
 * A change whose variable changed after it was proposed (a different value,
 * or added or removed since) is marked as a conflict and not applied, so an
 * approval never silently overwrites someone else's newer value. Values are
 * attributed to the person who proposed them; the approval is logged. Once
 * reviewed, proposed values are erased: what was applied lives on as
 * variable versions, and what wasn't is not kept.
 */
class ReviewProposal
{
    public function __construct(
        private SaveVariableValue $save,
        private CreateVariable $create,
        private GenerateAndSaveSecrets $secrets,
        private SecretFingerprint $fingerprints,
        private WebhookDispatcher $webhooks,
    ) {}

    /**
     * @param  list<int>|null  $approvedItemIds  null approves every pending change
     */
    public function approve(Proposal $proposal, User $reviewer, ?array $approvedItemIds = null, ?string $note = null): Proposal
    {
        DB::transaction(function () use ($proposal, $reviewer, $approvedItemIds): void {
            $proposal->loadMissing(['environment.app', 'proposer']);
            $author = $proposal->proposer ?? $reviewer;

            foreach ($proposal->items()->where('status', ProposalItem::PENDING)->get() as $item) {
                if ($approvedItemIds !== null && !in_array($item->id, $approvedItemIds, true)) {
                    $item->update(['status' => ProposalItem::REJECTED, 'value' => null]);

                    continue;
                }

                $item->update(['status' => $this->apply($proposal, $item, $author), 'value' => null]);
            }
        });

        $items = $proposal->items()->get();
        $applied = $items->where('status', ProposalItem::APPLIED)->count();

        return $this->finish(
            $proposal,
            $reviewer,
            $applied === 0 ? Proposal::REJECTED : ($applied === $items->count() ? Proposal::APPROVED : Proposal::PARTIALLY_APPROVED),
            $note,
        );
    }

    public function reject(Proposal $proposal, User $reviewer, ?string $note = null): Proposal
    {
        $proposal->items()->where('status', ProposalItem::PENDING)->update(['status' => ProposalItem::REJECTED, 'value' => null]);

        return $this->finish($proposal, $reviewer, Proposal::REJECTED, $note);
    }

    /**
     * Applies one change and returns the item's new status.
     */
    private function apply(Proposal $proposal, ProposalItem $item, User $author): string
    {
        $environment = $proposal->environment;
        $variable = $environment->variables()->where('key', $item->key)->where('is_commented', false)->first();

        if ($this->changedSinceProposed($item, $variable)) {
            return ProposalItem::CONFLICT;
        }

        match ($item->action) {
            ProposalItem::GENERATE => $this->secrets->handle($environment, $item->key, $author),
            ProposalItem::CREATE => $this->create->handle($environment, $item->key, (string) $item->value, $author),
            default => $this->saveExisting($proposal, $variable, (string) $item->value, $author),
        };

        return ProposalItem::APPLIED;
    }

    private function saveExisting(Proposal $proposal, ?Variable $variable, string $value, User $author): void
    {
        if ($variable === null) {
            return;
        }

        $this->save->handle($variable, $value, $author);
        $this->webhooks->dispatch(WebhookEvents::VARIABLE_UPDATED, $proposal->app, $proposal->environment, $author, ['variable' => $variable]);
    }

    private function changedSinceProposed(ProposalItem $item, ?Variable $variable): bool
    {
        if ($item->existed !== ($variable !== null)) {
            return true;
        }

        if ($variable === null) {
            return false;
        }

        $latest = $variable->versions()->latest('id')->first();
        $current = $latest === null ? null : ($latest->fingerprint ?? $this->fingerprints->forValue((string) $latest->value));

        return $current !== $item->base_fingerprint;
    }

    private function finish(Proposal $proposal, User $reviewer, string $status, ?string $note): Proposal
    {
        $proposal->update([
            'status' => $status,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'review_note' => $note,
        ]);

        $proposal->loadMissing(['app', 'environment']);

        LogEntry::create([
            'action' => $status === Proposal::REJECTED ? 'proposal_rejected' : 'proposal_approved',
            'description' => sprintf(
                '%s proposal #%d for "%s" (%s)',
                $status === Proposal::REJECTED ? 'Rejected' : ($status === Proposal::APPROVED ? 'Approved' : 'Partly approved'),
                $proposal->id,
                $proposal->app->name,
                $proposal->environment->label,
            ),
            'loggable_type' => 'app',
            'loggable_id' => $proposal->app_id,
            'user_id' => $reviewer->id,
        ]);

        return $proposal->refresh();
    }
}
