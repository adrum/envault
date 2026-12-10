<?php

namespace App\Mcp\Tools;

use App\Models\Variable;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\ResponseFactory;
use App\Mcp\Support\RotationProposals;
use App\Mcp\Support\ResolvesVaultAccess;
use Laravel\Mcp\Server\Attributes\Description;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use App\Actions\Variables\GenerateAndSaveSecrets;

#[Description('Propose replacing variables with new values that Envault generates itself, so no value ever passes through you. Writes nothing: it returns what would be generated (key pairs such as Passport\'s include every key in the pair) and a generation_id. Show the plan to the person, get an explicit yes, then call apply-secret-generation-tool, which submits it for approval in Envault. Works for values Envault can create (APP_KEY, passwords, JWT/HMAC secrets, framework secrets, Passport and VAPID key pairs); keys issued by another service (Stripe, AWS, API keys) are refused. Get variable_ids from list-variables-tool or match-secret-tool.')]
class ProposeSecretGenerationTool extends Tool
{
    use ResolvesVaultAccess;

    public function handle(Request $request, GenerateAndSaveSecrets $secrets, RotationProposals $proposals): Response|ResponseFactory
    {
        $access = $this->access($request);

        if ($access->user === null) {
            return Response::error('Saving values is attributed to a person, so it needs a signed-in connection over OAuth.');
        }

        $validated = $request->validate([
            'variable_ids' => ['required', 'array', 'min:1', 'max:50'],
            'variable_ids.*' => ['integer'],
        ]);

        $requestedIds = array_values(array_unique($validated['variable_ids']));
        $variables = $access->variables()->whereKey($requestedIds)->with(['app', 'environment', 'openRotationRequest'])->get()->keyBy('id');

        $problems = [];
        $groups = [];

        foreach ($requestedIds as $id) {
            /** @var Variable|null $variable */
            $variable = $variables->get($id);

            if ($variable === null || $variable->environment === null) {
                $problems[] = "variable_ids: {$id} is not a variable you can see. Call list-variables-tool for valid ids.";

                continue;
            }

            if ($access->user->cannot('createVariable', $variable->app)) {
                $problems[] = "{$variable->key} in {$variable->app->name}: you can view this app but not change its values.";

                continue;
            }

            $generator = $secrets->generatorFor($variable->environment, $variable->key);

            if ($generator === null) {
                $problems[] = "{$variable->key}: not a secret Envault recognizes, so it won't generate a value for it.";

                continue;
            }

            if (!$generator->canGenerate()) {
                $problems[] = "{$variable->key}: issued by " . ($generator->issuer ?? 'the service it connects to') . ", so it can't be generated here. A person has to create a new one there and paste it into Envault.";

                continue;
            }

            $groupKey = $generator->type === 'pair' ? "{$variable->environment_id}:{$generator->id}" : "variable:{$variable->id}";

            $groups[$groupKey] ??= [
                'variable' => $variable,
                'plan' => [
                    'generator' => $generator->label,
                    'app' => ['id' => $variable->app->id, 'name' => $variable->app->name],
                    'environment' => ['id' => $variable->environment->id, 'label' => $variable->environment->label],
                    'keys' => $generator->id === 'laravel-app-key' ? ['APP_KEY', 'APP_PREVIOUS_KEYS'] : $generator->keys,
                    'closes_rotation_flag' => $variable->openRotationRequest !== null,
                    'note' => $generator->note,
                ],
            ];
        }

        if ($problems !== []) {
            return Response::error("Nothing was proposed. Fix every problem below and call propose-secret-generation-tool again:\n- " . implode("\n- ", $problems));
        }

        $plan = array_values(array_map(fn (array $group) => $group['plan'], $groups));
        $variableIds = array_values(array_map(fn (array $group) => $group['variable']->id, $groups));

        return Response::structured([
            'will_generate' => $plan,
            'generation_id' => $proposals->store($access->user, $variableIds, 'generate', RotationProposals::KIND_GENERATE_SECRETS),
            'expires_in_minutes' => RotationProposals::TTL_MINUTES,
            'next_step' => 'Show will_generate (including each note) to the person. Only after an explicit yes, call apply-secret-generation-tool with this generation_id. That queues the change for approval on the Proposals page; nothing changes until someone approves it there.',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'variable_ids' => $schema->array()->items($schema->integer())->min(1)->max(50)
                ->description('Variables to replace with generated values. One key of a pair is enough; the whole pair is included.')
                ->required(),
        ];
    }
}
