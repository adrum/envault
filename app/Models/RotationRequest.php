<?php

namespace App\Models;

use App\Enums\RotationSource;
use App\Enums\RotationResolution;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * @property RotationSource $source
 * @property RotationResolution|null $resolution
 * @property \Carbon\CarbonImmutable|null $resolved_at
 */
class RotationRequest extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['flagged_fingerprint'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => RotationSource::class,
            'resolution' => RotationResolution::class,
            'resolved_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return $this->resolved_at === null;
    }

    /**
     * Mark this request resolved. A no-op when it is already resolved.
     */
    public function resolve(RotationResolution $resolution, ?User $by, ?string $note = null): void
    {
        if (!$this->isOpen()) {
            return;
        }

        $this->update([
            'resolved_at' => now(),
            'resolved_by' => $by?->id,
            'resolution' => $resolution,
            'resolution_note' => $note,
        ]);
    }

    /**
     * Requests still waiting on a rotation, ignoring ones whose variable was deleted.
     *
     * @param  Builder<RotationRequest>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('resolved_at')->whereHas('variable');
    }

    /**
     * Requests on apps the given user can view.
     *
     * @param  Builder<RotationRequest>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->isAdminOrOwner()) {
            return;
        }

        $query->whereIn('app_id', DB::table('app_collaborators')->where('user_id', $user->id)->select('app_id'));
    }

    /** @return BelongsTo<Variable, $this> */
    public function variable(): BelongsTo
    {
        return $this->belongsTo(Variable::class);
    }

    /** @return BelongsTo<Environment, $this> */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /** @return BelongsTo<App, $this> */
    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
