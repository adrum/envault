<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use App\Models\RotationRequest;
use App\Mcp\Support\VaultAccess;
use Laravel\Mcp\ResponseFactory;
use App\Mcp\Support\ResolvesVaultAccess;
use Laravel\Mcp\Server\Attributes\Description;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('List open rotation flags on the apps you can see, oldest first, optionally for one app.')]
class ListRotationRequestsTool extends Tool
{
    use ResolvesVaultAccess;

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'app' => ['nullable'],
        ]);

        $access = $this->access($request);
        $query = $access->openRotationRequests();

        if (filled($validated['app'] ?? null)) {
            $app = $access->findApp($validated['app']);

            if ($app === null) {
                return Response::error("No app \"{$validated['app']}\" that you can see. Call list-apps-tool for valid ids and slugs.");
            }

            $query->where('app_id', $app->id);
        }

        $requests = $query->with(['variable.app', 'variable.environment', 'requester'])->oldest()->limit(200)->get();

        return Response::structured([
            'rotation_requests' => $requests->map(fn (RotationRequest $rotation) => [
                ...VaultAccess::describeRotationRequest($rotation),
                ...VaultAccess::describeVariable($rotation->variable),
            ])->values()->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'app' => $schema->string()->description('App id or slug. Omit for every app you can see.'),
        ];
    }
}
