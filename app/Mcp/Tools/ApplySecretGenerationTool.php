<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\ResponseFactory;
use App\Mcp\Support\RotationProposals;
use App\Mcp\Support\ResolvesVaultAccess;
use Laravel\Mcp\Server\Attributes\Description;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use App\Actions\Variables\GenerateAndSaveSecrets;

#[Description('Apply a proposal from propose-secret-generation-tool: Envault generates the new values and saves them as new versions. Only call this after the person has seen the plan and said yes. Secret values are never returned; only public halves of key pairs (such as a VAPID or Passport public key) are. A generation_id works once, only for the person who proposed it, and expires after 15 minutes.')]
class ApplySecretGenerationTool extends Tool
{
    use ResolvesVaultAccess;

    public function handle(Request $request, RotationProposals $proposals, GenerateAndSaveSecrets $secrets): Response|ResponseFactory
    {
        $access = $this->access($request);

        if ($access->user === null) {
            return Response::error('Saving values is attributed to a person, so it needs a signed-in connection over OAuth.');
        }

        $validated = $request->validate([
            'generation_id' => ['required', 'string', 'max:64'],
        ]);

        $proposal = $proposals->find($validated['generation_id'], $access->user, RotationProposals::KIND_GENERATE_SECRETS);

        if ($proposal === null) {
            return Response::error('That generation_id is unknown, expired or already applied. Call propose-secret-generation-tool again.');
        }

        if (!$proposals->claim($validated['generation_id'])) {
            return Response::error('That proposal was already applied.');
        }

        $saved = [];
        $skipped = [];

        // Re-check access: it may have changed since the proposal.
        foreach ($access->variables()->whereKey($proposal['variable_ids'])->with(['app', 'environment'])->get() as $variable) {
            if ($variable->environment === null || $access->user->cannot('createVariable', $variable->app)) {
                $skipped[] = ['key' => $variable->key, 'why' => 'You can no longer change values in this app.'];

                continue;
            }

            foreach ($secrets->handle($variable->environment, $variable->key, $access->user) as $result) {
                $saved[] = [
                    'key' => $result['key'],
                    'app' => $variable->app->name,
                    'environment' => $variable->environment->label,
                    'created' => $result['created'],
                    ...($result['public_value'] !== null ? ['public_value' => $result['public_value']] : []),
                ];
            }
        }

        return Response::structured([
            'saved' => $saved,
            'skipped' => $skipped,
            'next_step' => 'Tell the person which keys were replaced and that the app needs redeploying or restarting to pick them up (and anything that embeds a public key, such as a front end, rebuilding). The values stay in Envault: don\'t ask for them or try to read them.',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'generation_id' => $schema->string()->description('The generation_id returned by propose-secret-generation-tool.')->required(),
        ];
    }
}
