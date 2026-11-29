<?php

namespace App\Mcp\Tools;

use App\Models\Variable;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use App\Mcp\Support\VaultAccess;
use Laravel\Mcp\ResponseFactory;
use App\Mcp\Support\SecretMatcher;
use App\Mcp\Support\RotationProposals;
use App\Mcp\Support\ResolvesVaultAccess;
use App\Support\Rotation\SecretFingerprint;
use App\Support\Rotation\SecretKeyDetector;
use Laravel\Mcp\Server\Attributes\Description;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

#[Description('Propose flagging secrets for rotation. Writes nothing: it returns what would be flagged and a generation_id. Show the proposal to the person, get an explicit yes, then call apply-rotation-flags-tool with the generation_id. Target exactly one of: sha256_hashes (leaked values, hashed), variable_ids (from list-variables-tool or match-secret-tool), or app (optionally with environment) to flag every secret-looking key in it.')]
class ProposeRotationFlagsTool extends Tool
{
    use ResolvesVaultAccess;

    public function handle(
        Request $request,
        SecretMatcher $matcher,
        SecretKeyDetector $detector,
        RotationProposals $proposals,
    ): Response|ResponseFactory {
        $access = $this->access($request);

        if ($access->user === null) {
            return Response::error('Flagging is attributed to a person, so it needs a signed-in connection. Connect to Envault over HTTP with OAuth (in Claude Code: claude mcp add --transport http envault <url>/mcp, then /mcp to sign in).');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'sha256_hashes' => ['nullable', 'array', 'max:50'],
            'sha256_hashes.*' => ['string'],
            'variable_ids' => ['nullable', 'array', 'max:200'],
            'variable_ids.*' => ['integer'],
            'app' => ['nullable'],
            'environment' => ['nullable'],
        ]);

        $modes = array_filter([
            'sha256_hashes' => filled($validated['sha256_hashes'] ?? null),
            'variable_ids' => filled($validated['variable_ids'] ?? null),
            'app' => filled($validated['app'] ?? null),
        ]);

        if (count($modes) !== 1) {
            return Response::error('Pass exactly one of sha256_hashes, variable_ids or app.');
        }

        $problems = [];
        $skipped = [];
        $variables = collect();

        if (isset($modes['sha256_hashes'])) {
            $hashes = array_map('strtolower', $validated['sha256_hashes']);

            // Report positions only: an invalid entry may be a raw secret sent by mistake.
            foreach ($hashes as $position => $hash) {
                if (!SecretFingerprint::isDigest($hash)) {
                    $problems[] = "sha256_hashes: entry {$position} is not a SHA-256 hex digest. Hash the raw value locally; never send the value itself.";
                }
            }

            if ($problems === []) {
                foreach ($matcher->match($access, $hashes) as $hash => $found) {
                    if ($found === []) {
                        $problems[] = "sha256_hashes: {$hash} matches no variable you can see. Check it with match-secret-tool.";

                        continue;
                    }

                    foreach ($found as $match) {
                        $match['is_current']
                            ? $variables->push($match['variable'])
                            : $skipped[] = [...VaultAccess::describeVariable($match['variable']), 'why' => 'The leaked value is an older version; this variable has already been rotated.'];
                    }
                }
            }
        }

        if (isset($modes['variable_ids'])) {
            $requestedIds = array_values(array_unique($validated['variable_ids']));
            $variables = $access->variables()->whereKey($requestedIds)->get();
            $missing = array_diff($requestedIds, $variables->modelKeys());

            foreach ($missing as $id) {
                $problems[] = "variable_ids: {$id} is not a variable you can see. Call list-variables-tool for valid ids.";
            }
        }

        if (isset($modes['app'])) {
            $app = $access->findApp($validated['app']);

            if ($app === null) {
                $problems[] = "app: no app \"{$validated['app']}\" that you can see. Call list-apps-tool for valid ids and slugs.";
            } else {
                $environment = filled($validated['environment'] ?? null) ? $access->findEnvironment($app, $validated['environment']) : null;

                if (filled($validated['environment'] ?? null) && $environment === null) {
                    $problems[] = "environment: app \"{$app->slug}\" has no environment \"{$validated['environment']}\".";
                } else {
                    $variables = $app->variables()
                        ->where('key', '!=', '')
                        ->when($environment, fn ($query) => $query->where('environment_id', $environment->id))
                        ->get()
                        ->filter(fn (Variable $variable) => $detector->isSecret($variable->key))
                        ->values();
                }
            }
        }

        if ($problems !== []) {
            return Response::error("Nothing was proposed. Fix every problem below and call propose-rotation-flags-tool again:\n- " . implode("\n- ", $problems));
        }

        $variables = EloquentCollection::make($variables->unique('id')->values())->load(['app', 'environment', 'openRotationRequest.requester']);
        [$alreadyFlagged, $toFlag] = $variables->partition(fn (Variable $variable) => $variable->openRotationRequest !== null);

        $result = [
            'reason' => $validated['reason'],
            'will_flag' => VaultAccess::describeVariables($toFlag),
            'already_flagged' => $alreadyFlagged->map(fn (Variable $variable) => [
                ...VaultAccess::describeVariable($variable),
                'rotation_request' => VaultAccess::describeRotationRequest($variable->openRotationRequest),
            ])->values()->all(),
            'skipped' => $skipped,
        ];

        if ($toFlag->isEmpty()) {
            return Response::structured([...$result, 'generation_id' => null, 'next_step' => 'Nothing new to flag. Tell the person what is already flagged or was skipped.']);
        }

        return Response::structured([
            ...$result,
            'generation_id' => $proposals->store($access->user, $toFlag->modelKeys(), $validated['reason']),
            'expires_in_minutes' => RotationProposals::TTL_MINUTES,
            'next_step' => 'Show will_flag and the reason to the person. Only after an explicit yes, call apply-rotation-flags-tool with this generation_id.',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'reason' => $schema->string()->description('Where and how the secret was exposed, e.g. "Committed to the marketing-site repo in a1b2c3d". Shown on the flag, in the audit log and in notifications.')->required(),
            'sha256_hashes' => $schema->array()->items($schema->string())->max(50)->description('SHA-256 hex digests of leaked values. Only current values are flagged; older versions are reported as already rotated.'),
            'variable_ids' => $schema->array()->items($schema->integer())->max(200)->description('Variable ids to flag.'),
            'app' => $schema->string()->description('App id or slug: flag every secret-looking key in it.'),
            'environment' => $schema->string()->description('With app: limit to one environment (id or slug).'),
        ];
    }
}
