<?php

namespace App\Mcp\Support;

use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;

/**
 * Holds proposed rotation flags between propose-rotation-flags-tool and
 * apply-rotation-flags-tool. A proposal belongs to the person who made it,
 * expires after 15 minutes and applies at most once.
 */
class RotationProposals
{
    public const TTL_MINUTES = 15;

    /**
     * @param  list<int>  $variableIds
     */
    public function store(User $user, array $variableIds, string $reason): string
    {
        $generationId = (string) Str::uuid();

        Cache::put($this->key($generationId), [
            'user_id' => $user->id,
            'variable_ids' => $variableIds,
            'reason' => $reason,
        ], now()->addMinutes(self::TTL_MINUTES));

        return $generationId;
    }

    /**
     * @return array{user_id: int, variable_ids: list<int>, reason: string}|null
     */
    public function find(string $generationId): ?array
    {
        return Cache::get($this->key($generationId));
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
