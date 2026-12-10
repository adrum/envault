<?php

namespace App\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;
use App\Models\Proposal;
use App\Models\ProposalItem;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use App\Actions\Proposals\ReviewProposal;
use App\Support\Rotation\SecretFingerprint;

/**
 * The Proposals page: changes proposed from the CLI or an MCP client,
 * waiting for approval, and the history of reviewed ones, grouped by app and
 * environment. Anyone who could make a change can approve it, including the
 * person (or agent) who proposed it; the approval itself only happens here,
 * in a browser session, never through an API token.
 */
class ProposalController extends Controller
{
    /** Reviewed proposals kept on the page, newest first. */
    private const HISTORY_LIMIT = 100;

    public function index(Request $request, SecretFingerprint $fingerprints): Response
    {
        $user = $request->user();
        $with = ['app:id,name,slug', 'environment', 'proposer:id,first_name,last_name', 'reviewer:id,first_name,last_name', 'items'];

        $pending = Proposal::query()->visibleTo($user)->pending()->with($with)->oldest()->get();
        $history = Proposal::query()->visibleTo($user)->whereNotIn('id', $pending->modelKeys())->with($with)->latest('updated_at')->limit(self::HISTORY_LIMIT)->get();

        $describe = fn (Proposal $proposal): array => [
            'id' => $proposal->id,
            'status' => $proposal->effectiveStatus(),
            'source' => $proposal->source,
            'client_name' => $proposal->client_name,
            'proposer' => $proposal->proposer?->name,
            'reviewer' => $proposal->reviewer?->name,
            'review_note' => $proposal->review_note,
            'created_at' => $proposal->created_at?->toIso8601String(),
            'updated_at' => $proposal->updated_at?->toIso8601String(),
            'reviewed_at' => $proposal->reviewed_at?->toIso8601String(),
            'expires_at' => $proposal->expires_at?->toIso8601String(),
            'can_review' => $proposal->isPending() && $user->can('createVariable', $proposal->app),
            'app' => ['name' => $proposal->app->name, 'slug' => $proposal->app->slug],
            'environment' => ['label' => $proposal->environment->label, 'slug' => $proposal->environment->slug],
            'items' => $proposal->items->map(fn (ProposalItem $item): array => [
                'id' => $item->id,
                'action' => $item->action,
                'key' => $item->key,
                'status' => $item->status,
                'existed' => $item->existed,
                'stale' => $item->status === ProposalItem::PENDING && $this->stale($proposal, $item, $fingerprints),
            ])->values(),
        ];

        $groups = $pending->concat($history)
            ->groupBy(fn (Proposal $proposal): string => "{$proposal->app_id}-{$proposal->environment_id}")
            ->map(fn ($proposals, string $key): array => [
                'key' => $key,
                'app' => ['id' => $proposals->first()->app_id, 'name' => $proposals->first()->app->name, 'slug' => $proposals->first()->app->slug],
                'environment' => ['label' => $proposals->first()->environment->label, 'slug' => $proposals->first()->environment->slug],
                'pending' => $proposals->filter(fn (Proposal $proposal): bool => $proposal->isPending())->count(),
                'proposals' => $proposals->map($describe)->values(),
            ])
            ->sortByDesc('pending')
            ->values();

        return Inertia::render('proposals/index', [
            'groups' => $groups,
            'focus' => $request->integer('proposal') ?: null,
        ]);
    }

    /**
     * A pending change's current and proposed values, for the reviewer to
     * compare. Only for people who can see the app, and only until the
     * proposal is reviewed, after which proposed values are erased.
     */
    public function values(Request $request, Proposal $proposal, ProposalItem $item): JsonResponse
    {
        abort_unless($item->proposal_id === $proposal->id, 404);
        $this->authorize('view', $proposal->app);
        abort_unless($proposal->isPending() && $item->status === ProposalItem::PENDING, 410, 'This change was already reviewed; its proposed value is no longer kept.');

        $variable = $proposal->environment->variables()->where('key', $item->key)->where('is_commented', false)->first();

        return response()->json([
            'current' => $variable === null ? null : (string) $variable->versions()->latest('id')->first()?->value,
            'proposed' => $item->action === ProposalItem::GENERATE ? null : (string) $item->value,
        ]);
    }

    public function approve(Request $request, Proposal $proposal, ReviewProposal $review): RedirectResponse
    {
        $this->authorize('createVariable', $proposal->app);
        abort_unless($proposal->isPending(), 409, 'This proposal was already reviewed or has expired.');

        $validated = $request->validate([
            'item_ids' => ['nullable', 'array'],
            'item_ids.*' => ['integer'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $reviewed = $review->approve(
            $proposal,
            $request->user(),
            isset($validated['item_ids']) ? array_map('intval', $validated['item_ids']) : null,
            $validated['note'] ?? null,
        );

        $applied = $reviewed->items()->where('status', ProposalItem::APPLIED)->count();
        $conflicts = $reviewed->items()->where('status', ProposalItem::CONFLICT)->count();

        toastSuccess(
            ($applied === 1 ? '1 change applied.' : "{$applied} changes applied.")
            . ($conflicts > 0 ? " {$conflicts} skipped because the variable changed since it was proposed." : ''),
        );

        return back();
    }

    public function reject(Request $request, Proposal $proposal, ReviewProposal $review): RedirectResponse
    {
        $this->authorize('createVariable', $proposal->app);
        abort_unless($proposal->isPending(), 409, 'This proposal was already reviewed or has expired.');

        $validated = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);

        $review->reject($proposal, $request->user(), $validated['note'] ?? null);
        toastSuccess("Proposal #{$proposal->id} rejected.");

        return back();
    }

    /**
     * Whether the variable changed after the change was proposed, so
     * approving it would be skipped as a conflict.
     */
    private function stale(Proposal $proposal, ProposalItem $item, SecretFingerprint $fingerprints): bool
    {
        $variable = $proposal->environment->variables()->where('key', $item->key)->where('is_commented', false)->first();

        if ($item->existed !== ($variable !== null)) {
            return true;
        }

        if ($variable === null) {
            return false;
        }

        $latest = $variable->versions()->latest('id')->first();
        $current = $latest === null ? null : ($latest->fingerprint ?? $fingerprints->forValue((string) $latest->value));

        return $current !== $item->base_fingerprint;
    }
}
