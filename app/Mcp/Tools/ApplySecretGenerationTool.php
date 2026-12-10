<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use App\Models\ProposalItem;
use Laravel\Mcp\Server\Tool;
use Laravel\Passport\Passport;
use Laravel\Mcp\ResponseFactory;
use Laravel\Passport\AccessToken;
use App\Actions\Proposals\QueueChange;
use App\Mcp\Support\RotationProposals;
use App\Mcp\Support\ResolvesVaultAccess;
use Laravel\Mcp\Server\Attributes\Description;
use Illuminate\Contracts\JsonSchema\JsonSchema;

#[Description('Submit a plan from propose-secret-generation-tool for approval: each key joins a proposal on the Proposals page in Envault, and Envault generates the new values only when someone approves it there. Nothing changes until then. Only call this after the person has seen the plan and said yes. Values are never returned. A generation_id works once, only for the person who proposed it, and expires after 15 minutes.')]
class ApplySecretGenerationTool extends Tool
{
    use ResolvesVaultAccess;

    public function handle(Request $request, RotationProposals $proposals, QueueChange $queue): Response|ResponseFactory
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

        $queued = [];
        $skipped = [];

        // Re-check access: it may have changed since the proposal. Nothing is
        // generated here: each key joins a proposal that someone approves on
        // the Proposals page, where Envault generates the value.
        foreach ($access->variables()->whereKey($proposal['variable_ids'])->with(['app', 'environment'])->get() as $variable) {
            if ($variable->environment === null || $access->user->cannot('createVariable', $variable->app)) {
                $skipped[] = ['key' => $variable->key, 'why' => 'You can no longer change values in this app.'];

                continue;
            }

            $item = $queue->handle($variable->environment, $access->user, 'mcp', $this->clientName(), ProposalItem::GENERATE, $variable->key);
            $queued[$item->proposal_id] ??= [
                'proposal_id' => $item->proposal_id,
                'app' => $variable->app->name,
                'environment' => $variable->environment->label,
                'keys' => [],
                'review_url' => route('proposals.index', ['proposal' => $item->proposal_id]),
            ];
            $queued[$item->proposal_id]['keys'][] = $variable->key;
        }

        return Response::structured([
            'queued_for_approval' => array_values($queued),
            'skipped' => $skipped,
            'next_step' => 'Nothing has changed yet. Tell the person the new values are waiting for approval on the Proposals page in Envault (give them review_url); Envault generates them when someone approves. After approval, the app needs redeploying or restarting to pick them up. Don\'t ask for the values or try to read them.',
        ]);
    }

    /**
     * The name of the OAuth client (Claude Code, claude.ai, ...) the person
     * connected, shown on the proposal.
     */
    private function clientName(): ?string
    {
        $token = auth()->user()?->currentAccessToken();

        if ($token instanceof AccessToken && filled($token->oauth_client_id)) {
            return Passport::client()->newQuery()->find($token->oauth_client_id)?->name;
        }

        return null;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'generation_id' => $schema->string()->description('The generation_id returned by propose-secret-generation-tool.')->required(),
        ];
    }
}
