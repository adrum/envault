<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use App\Mcp\Support\VaultAccess;
use Laravel\Mcp\ResponseFactory;
use App\Mcp\Support\SecretMatcher;
use App\Mcp\Support\ResolvesVaultAccess;
use App\Support\Rotation\SecretFingerprint;
use Laravel\Mcp\Server\Attributes\Description;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Find which app, environment and key a leaked value belongs to, without sending the value. Pass the SHA-256 hex digest of the exact value (printf \'%s\' "$VALUE" | shasum -a 256). Each match says whether it is the variable\'s current value (still live: flag it) or an older one (already rotated). Only apps you can see are searched.')]
class MatchSecretTool extends Tool
{
    use ResolvesVaultAccess;

    public function handle(Request $request, SecretMatcher $matcher): Response|ResponseFactory
    {
        $validated = $request->validate([
            'sha256_hashes' => ['required', 'array', 'min:1', 'max:50'],
            'sha256_hashes.*' => ['string'],
        ]);

        // Report positions only: an invalid entry may be a raw secret sent by mistake.
        $invalidPositions = array_keys(array_filter($validated['sha256_hashes'], fn ($hash) => !SecretFingerprint::isDigest($hash)));

        if ($invalidPositions !== []) {
            return Response::error('sha256_hashes entries ' . implode(', ', $invalidPositions) . ' are not SHA-256 hex digests (64 hex characters). Hash the raw value locally first; never send the value itself.');
        }

        $matches = $matcher->match($this->access($request), array_map('strtolower', $validated['sha256_hashes']));

        return Response::structured([
            'results' => collect($matches)->map(fn (array $found, string $digest) => [
                'sha256' => $digest,
                'matched' => $found !== [],
                'matches' => array_map(fn (array $match) => [
                    ...VaultAccess::describeVariable($match['variable']),
                    'status' => $match['is_current'] ? 'current' : 'previous',
                    'rotation_request' => $match['variable']->openRotationRequest
                        ? VaultAccess::describeRotationRequest($match['variable']->openRotationRequest)
                        : null,
                ], $found),
            ])->values()->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'sha256_hashes' => $schema->array()
                ->items($schema->string())
                ->min(1)
                ->max(50)
                ->description('SHA-256 hex digests of the exact leaked values. Never pass the values themselves.')
                ->required(),
        ];
    }
}
