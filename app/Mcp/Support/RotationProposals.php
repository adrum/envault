<?php

namespace App\Mcp\Support;

use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;

/**
 * Holds proposals between a propose tool and its apply tool (rotation flags,
 * or generated secrets). A proposal belongs to the person who made it, has a
 * kind so it can only be applied by the matching tool, expires after 15
 * minutes and applies at most once.
 */
class RotationProposals
{
    public const TTL_MINUTES = 15;

    public const KIND_ROTATION_FLAGS = 'rotation-flags';

    public const KIND_GENERATE_SECRETS = 'generate-secrets';

    /**
     * @param  list<int>  $variableIds
     */
    public function store(User $user, array $variableIds, string $reason, string $kind = self::KIND_ROTATION_FLAGS): string
    {
        $generationId = (string) Str::uuid();

        Cache::put($this->key($generationId), [
            'kind' => $kind,
            'user_id' => $user->id,
            'variable_ids' => $variableIds,
            'reason' => $reason,
        ], now()->addMinutes(self::TTL_MINUTES));

        return $generationId;
    }

    /**
     * The proposal, if it exists, is of the given kind and belongs to the user.
     *
     * @return array{kind: string, user_id: int, variable_ids: list<int>, reason: string}|null
     */
    public function find(string $generationId, User $user, string $kind = self::KIND_ROTATION_FLAGS): ?array
    {
        $proposal = Cache::get($this->key($generationId));

        if (!is_array($proposal) || $proposal['user_id'] !== $user->id || ($proposal['kind'] ?? self::KIND_ROTATION_FLAGS) !== $kind) {
            return null;
        }

        return $proposal;
    }

    /**
     * Atomically mark a proposal as applied. False when it already was.
     */
    public function claim(string $generationId): bool
    {
        $claimed = Cache::add($this->key($generationId) . ':applied', true, now()->addMinutes(self::TTL_MINUTES));

        if ($claimed) {
            Cache::forget($this->key($generationId));
        }

        return $claimed;
    }

    private function key(string $generationId): string
    {
        return "mcp:rotation-proposal:{$generationId}";
    }
}
