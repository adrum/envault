<?php

namespace App\Http\Controllers\Api;

use App\Models\App;
use App\Models\AppSetupToken;
use App\Support\CliEnvironment;
use Illuminate\Http\JsonResponse;
use App\Http\Controllers\Controller;

class SetupAppController extends Controller
{
    public function __invoke(App $app, string $token): JsonResponse
    {
        $setupToken = AppSetupToken::where('app_id', $app->id)
            ->where('token', $token)
            ->where('created_at', '>=', now()->subMinutes(10))
            ->first();

        if (!$setupToken) {
            return response()->json([
                'error' => 'Invalid or expired setup token.',
            ], 401);
        }

        /** @var \App\Models\User $user */
        $user = $setupToken->user;

        if ($user->cannot('view', $app)) {
            return response()->json([
                'error' => 'Unauthorized.',
            ], 403);
        }

        // The API token remembers the environment, so later pulls stay on it.
        $environment = $setupToken->environment ?? $app->environments()->orderBy('id')->first();
        $authToken = $user->createToken(uniqid(), $environment ? ['*', CliEnvironment::ability($environment)] : ['*'])->plainTextToken;

        $app->setRelation('variables', $environment ? $environment->variables()->where('is_commented', false)->get() : collect());

        $setupToken->delete();

        return response()->json([
            'authToken' => $authToken,
            'app' => $app,
            'environment' => $environment ? CliEnvironment::describe($environment) : null,
        ]);
    }
}
