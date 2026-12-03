<?php

namespace App\Mcp\Tools;

use App\Models\Variable;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use App\Enums\RotationSource;
use App\Models\RotationRequest;
use App\Mcp\Support\VaultAccess;
use Laravel\Mcp\ResponseFactory;
use App\Mcp\Support\RotationProposals;
use App\Mcp\Support\ResolvesVaultAccess;
use Laravel\Mcp\Server\Attributes\Description;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use App\Actions\Rotation\FlagVariablesForRotation;

#[Description('Apply a proposal from propose-rotation-flags-tool. Only call this after the person has seen the proposal and said yes. A generation_id works once, only for the person who proposed it, and expires after 15 minutes.')]
class ApplyRotationFlagsTool extends Tool
{
    use ResolvesVaultAccess;

    public function handle(Request $request, RotationProposals $proposals, FlagVariablesForRotation $flag): Response|ResponseFactory
    {
        $access = $this->access($request);

        if ($access->user === null) {
            return Response::error('Flagging is attributed to a person, so it needs a signed-in connection over OAuth.');
        }

        $validated = $request->validate([
            'generation_id' => ['required', 'string', 'max:64'],
        ]);

        $proposal = $proposals->find($validated['generation_id'], $access->user, RotationProposals::KIND_ROTATION_FLAGS);

        if ($proposal === null) {
            return Response::error('That generation_id is unknown, expired or already applied. Call propose-rotation-flags-tool again.');
        }

        if (!$proposals->claim($validated['generation_id'])) {
            return Response::error('That proposal was already applied.');
        }

        // Re-check visibility: access may have changed since the proposal.
        $variables = $access->variables()->whereKey($proposal['variable_ids'])->with(['app', 'environment'])->get();

        $result = $flag->handle($variables, $proposal['reason'], RotationSource::MCP, $access->user);

        return Response::structured([
            'flagged' => $result['created']->map(fn (RotationRequest $rotation) => [
                ...VaultAccess::describeVariable($variables->firstWhere('id', $rotation->variable_id)),
                'rotation_request_id' => $rotation->id,
            ])->values()->all(),
            'already_flagged' => $result['already_flagged']->map(fn (Variable $variable) => VaultAccess::describeVariable($variable))->values()->all(),
            'next_step' => 'Tell the person which secrets to rotate and where. Each flag clears itself when a new value is saved in Envault.',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'generation_id' => $schema->string()->description('The generation_id returned by propose-rotation-flags-tool.')->required(),
        ];
    }
}
