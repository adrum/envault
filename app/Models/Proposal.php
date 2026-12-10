<?php

namespace App\Models;

use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Changes to one environment's variables, proposed from the CLI or an MCP
 * client and waiting for approval in the web app. New changes from the same
 * person and client join their pending proposal for that environment until
 * it is reviewed. Reviewed proposals stay as the history of who proposed
 * what, who approved it and what was applied.
 *
 * @property int $id
 * @property int $app_id
 * @property int $environment_id
 * @property int|null $proposed_by
 * @property string $source
 * @property string|null $client_name
 * @property string $status
 * @property int|null $reviewed_by
 * @property \Carbon\CarbonImmutable|null $reviewed_at
 * @property string|null $review_note
 * @property \Carbon\CarbonImmutable|null $expires_at
 * @property-read App $app
 * @property-read Environment $environment
 * @property-read User|null $proposer
 * @property-read User|null $reviewer
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ProposalItem> $items
 */
class Proposal extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const PARTIALLY_APPROVED = 'partially_approved';

    public const REJECTED = 'rejected';

    public const EXPIRED = 'expired';

    /** How long a proposal waits for review before it expires. */
    public const LIFETIME_DAYS = 7;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    /**
     * The status to show, counting a pending proposal past its expiry as expired.
     */
    public function effectiveStatus(): string
    {
        return $this->status === self::PENDING && !$this->isPending() ? self::EXPIRED : $this->status;
    }

    /** @param Builder<Proposal> $query */
    public function scopePending(Builder $query): void
    {
        $query->where('status', self::PENDING)
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /** @param Builder<Proposal> $query */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->isAdminOrOwner()) {
            return;
        }

        $query->whereIn('app_id', DB::table('app_collaborators')->where('user_id', $user->id)->select('app_id'));
    }

    /** @return BelongsTo<App, $this> */
    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    /** @return BelongsTo<Environment, $this> */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** @return HasMany<ProposalItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ProposalItem::class)->orderBy('id');
    }
}
