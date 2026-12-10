<?php

namespace App\Mcp\Prompts;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('The procedure to follow when you find an exposed secret (in a repo, log, transcript or file): match it to Envault without sending it, propose rotation flags, confirm with the person, apply.')]
class FoundASecretPrompt extends Prompt
{
    public function handle(Request $request): Response
    {
        $where = $request->get('where_found');
        $context = filled($where) ? "The secret was found here: {$where}.\n\n" : '';

        return Response::text($context . <<<'TEXT'
            You found what looks like an exposed secret. Track it in Envault so it gets rotated.

            1. Never paste the secret into a tool call, a file or your reply. Hash it locally instead, using the exact value with no surrounding quotes and no trailing newline:
               printf '%s' "$VALUE" | shasum -a 256
               If you found several, hash each one.
            2. Call match-secret-tool with the hashes.
               - "current" means it is still the live value: it needs rotating.
               - "previous" means it was already rotated: tell the person, nothing to flag.
               - No match means Envault does not store it (or you cannot see that app): tell the person it needs rotating at its source.
            3. Call propose-rotation-flags-tool with the hashes and a reason that says exactly where the secret was exposed (repo and commit, file path, log name, and so on).
            4. Show the person what will be flagged and the reason, and ask for an explicit yes. Do not apply without it.
            5. Call apply-rotation-flags-tool with the generation_id.
            6. For flagged keys Envault can generate itself (APP_KEY, passwords, JWT secrets, Passport or VAPID key pairs: list-variables-tool shows generator.type value, password or pair), offer to replace them now: propose-secret-generation-tool, show the plan, get a yes, then apply-secret-generation-tool, which queues it for approval on Envault's Proposals page (share the review_url). You never see the new values. Remind the person to redeploy.
            7. For the rest, tell the person which keys to rotate in which app and environment. The flag clears itself once a new value is saved in Envault. If the secret also lives somewhere else (a git history, a CI log), mention that it should be cleaned up there too.
            TEXT);
    }

    /**
     * @return array<int, Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument('where_found', 'Where the secret was exposed, e.g. "commit a1b2c3d in marketing-site".', required: false),
        ];
    }
}
