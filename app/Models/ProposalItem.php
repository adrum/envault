<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One proposed change: save a value for an existing variable (`set`), add a
 * variable (`create`) or have Envault generate a value when the proposal is
 * approved (`generate`, which stores no value). The proposed value is
 * encrypted like a variable's. `base_fingerprint` is the variable's value
 * when the change was proposed, so approving can tell if it changed since.
 *
 * @property int $id
 * @property int $proposal_id
 * @property string $action
 * @property string $key
 * @property string|null $value
 * @property string|null $base_fingerprint
 * @property bool $existed
 * @property string $status
 * @property-read Proposal $proposal
 */
class ProposalItem extends Model
{
    public const SET = 'set';

    public const CREATE = 'create';

    public const GENERATE = 'generate';

    public const PENDING = 'pending';

    public const APPLIED = 'applied';

    public const REJECTED = 'rejected';

    /** The variable changed after the proposal was made, so it wasn't applied. */
    public const CONFLICT = 'conflict';

    protected $guarded = [];

    protected $hidden = ['value'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'value' => 'encrypted',
            'existed' => 'boolean',
        ];
    }

    /** @return BelongsTo<Proposal, $this> */
    public function proposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class);
    }
}
