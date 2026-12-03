<?php

namespace App\Mcp\Tools;

use App\Models\Variable;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use App\Mcp\Support\VaultAccess;
use Laravel\Mcp\ResponseFactory;
use App\Mcp\Support\ResolvesVaultAccess;
use App\Support\Rotation\SecretKeyDetector;
use App\Support\Generators\SecretGenerators;
use Laravel\Mcp\Server\Attributes\Description;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('List the variable keys in an app, optionally one environment, with whether each looks like a secret, how Envault could generate a new value for it (generator.type: value, password, pair, or external when another service issues it) and whether it is flagged for rotation. Never returns values.')]
class ListVariablesTool extends Tool
{
    use ResolvesVaultAccess;

    public function handle(Request $request, SecretKeyDetector $detector, SecretGenerators $generators): Response|ResponseFactory
    {
        $validated = $request->validate([
            'app' => ['required'],
            'environment' => ['nullable'],
        ]);

        $access = $this->access($request);
        $app = $access->findApp($validated['app']);

        if ($app === null) {
            return Response::error("No app \"{$validated['app']}\" that you can see. Call list-apps-tool for valid ids and slugs.");
        }

        $environment = null;

        if (filled($validated['environment'] ?? null)) {
            $environment = $access->findEnvironment($app, $validated['environment']);

            if ($environment === null) {
                return Response::error("App \"{$app->slug}\" has no environment \"{$validated['environment']}\". Call list-apps-tool for its environments.");
            }
        }

        $variables = $app->variables()
            ->where('key', '!=', '')
            ->when($environment, fn ($query) => $query->where('environment_id', $environment->id))
            ->with(['app', 'environment', 'openRotationRequest.requester'])
            ->orderBy('environment_id')
            ->orderBy('sort_order')
            ->get();

        return Response::structured([
            'app' => ['id' => $app->id, 'name' => $app->name, 'slug' => $app->slug],
            'variables' => $variables->map(fn (Variable $variable) => [
                ...VaultAccess::describeVariable($variable),
                'is_commented' => $variable->is_commented,
                'looks_secret' => $detector->isSecret($variable->key),
                'generator' => $generators->for($variable->key)?->toArray(),
                'rotation_request' => $variable->openRotationRequest
                    ? VaultAccess::describeRotationRequest($variable->openRotationRequest)
                    : null,
            ])->values()->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'app' => $schema->string()->description('App id or slug, from list-apps-tool.')->required(),
            'environment' => $schema->string()->description('Environment id or slug. Omit for every environment.'),
        ];
    }
}
