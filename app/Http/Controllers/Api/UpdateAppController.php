<?php

namespace App\Http\Controllers\Api;

use App\Models\App;
use Illuminate\Http\Request;
use App\Support\CliEnvironment;
use Illuminate\Http\JsonResponse;
use App\Http\Controllers\Controller;

class UpdateAppController extends Controller
{
    /**
     * The variables of one environment for the CLI to sync into a local .env:
     * the one named by ?environment= (id or slug), else the one the token was
     * set up for, else the app's default environment.
     */
    public function __invoke(Request $request, App $app): JsonResponse
    {
        $this->authorize('view', $app);

        $environment = CliEnvironment::resolve($app, $request->user(), $request->query('environment'));

        abort_if($environment === null, 404, 'That environment does not belong to this app.');

        $app->setRelation('variables', $environment->variables()->where('is_commented', false)->get());
        $app->setAttribute('environment', CliEnvironment::describe($environment));

        return response()->json($app);
    }
}
