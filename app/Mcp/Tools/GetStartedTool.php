<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\ResponseFactory;
use App\Mcp\Support\ResolvesVaultAccess;
use Laravel\Mcp\Server\Attributes\Description;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Start here. Explains what this server does, how to hash a leaked value so it can be matched without sending it, and summarizes the apps you can see and how many secrets are waiting to be rotated.')]
class GetStartedTool extends Tool
{
    use ResolvesVaultAccess;

    public function handle(Request $request): ResponseFactory
    {
        $access = $this->access($request);

        return Response::structured([
            'signed_in_as' => $access->user?->name,
            'apps_visible' => $access->apps()->count(),
            'open_rotation_requests' => $access->openRotationRequests()->count(),
            'what_this_server_does' => 'Envault stores environment variables. This server tracks which secrets need rotating. It never returns or accepts secret values: tools work only with keys, metadata and SHA-256 hashes.',
            'when_you_find_a_secret' => [
                '1. Hash the exact value locally, without quotes or a trailing newline: printf \'%s\' "$VALUE" | shasum -a 256',
                '2. Call match-secret-tool with the hash to find which app, environment and key it belongs to, and whether it is still the live value.',
                '3. Call propose-rotation-flags-tool with the hash (or variable ids) and a reason saying where it was exposed. It writes nothing and returns a generation_id.',
                '4. Show the proposal to the person and get an explicit yes.',
                '5. Call apply-rotation-flags-tool with the generation_id.',
                '6. If Envault can generate the replacement itself (list-variables-tool shows generator.type value, password or pair), offer propose-secret-generation-tool then apply-secret-generation-tool: the change waits on the Proposals page in Envault, and when someone approves it the new value is created and saved without you ever seeing it, and the flag clears. Otherwise tell the person which secrets to rotate at the provider; a flag clears once someone saves a new value in Envault.',
            ],
            'other_tools' => [
                'list-apps-tool' => 'Apps and environments you can see, with open flag counts.',
                'list-variables-tool' => 'Keys in an app or environment and whether each is flagged. No values.',
                'list-rotation-requests-tool' => 'Open rotation flags, oldest first.',
                'propose-secret-generation-tool' => 'Plan replacing secrets with values Envault generates itself (APP_KEY, passwords, JWT secrets, Passport and VAPID key pairs). After a yes, apply-secret-generation-tool submits it for approval on the Proposals page.',
            ],
            'playbook_prompt' => 'found-a-secret-prompt walks through the whole procedure.',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
