<?php

namespace App\Mcp\Tools;

use App\Models\App;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use App\Models\Environment;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\ResponseFactory;
use App\Mcp\Support\ResolvesVaultAccess;
use Laravel\Mcp\Server\Attributes\Description;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('List the apps you can see, each with its environments and how many of its secrets are flagged for rotation. Use the app and environment ids or slugs with list-variables-tool and propose-rotation-flags-tool.')]
class ListAppsTool extends Tool
{
    use ResolvesVaultAccess;

    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        $apps = $this->access($request)->apps()
            ->when(filled($validated['search'] ?? null), fn ($query) => $query->where('name', 'like', '%' . $validated['search'] . '%'))
            ->with('environments')
            ->withCount(['rotationRequests as open_rotation_requests' => fn ($query) => $query->open()])
            ->orderBy('name')
            ->get();

        return Response::structured([
            'apps' => $apps->map(fn (App $app) => [
                'id' => $app->id,
                'name' => $app->name,
                'slug' => $app->slug,
                'open_rotation_requests' => $app->getAttribute('open_rotation_requests'),
                'environments' => $app->environments->map(fn (Environment $environment) => [
                    'id' => $environment->id,
                    'label' => $environment->label,
                    'slug' => $environment->slug,
                ])->values()->all(),
            ])->values()->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->description('Only return apps whose name contains this text.'),
        ];
    }
}
