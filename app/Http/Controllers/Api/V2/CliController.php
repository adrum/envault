<?php

namespace App\Http\Controllers\Api\V2;

use App\Models\App;
use App\Models\User;
use App\Models\Variable;
use App\Models\Environment;
use Illuminate\Http\Request;
use App\Support\CliEnvironment;
use App\Support\CliOAuthClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;

/**
 * The API behind `envault login`: the CLI signs in through OAuth and reads
 * values with the cli:read scope, so no API token is pasted or stored per
 * project. Every endpoint sees only the apps the signed-in person can see.
 */
class CliController extends Controller
{
    /**
     * How the CLI signs in: its client id and the device-flow endpoints.
     */
    public function signIn(): JsonResponse
    {
        return response()->json([
            'client_id' => CliOAuthClient::get()->getKey(),
            'scope' => CliEnvironment::SCOPE,
            'device_authorization_endpoint' => route('passport.device.code'),
            'token_endpoint' => route('passport.token'),
            'verification_uri' => route('passport.device'),
        ]);
    }

    public function user(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'name' => $user->name,
            'email' => $user->email,
        ]);
    }

    public function apps(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $apps = App::query()
            ->when(!$user->isAdminOrOwner(), fn (Builder $query) => $query->whereIn('apps.id', DB::table('app_collaborators')->where('user_id', $user->id)->select('app_id')))
            ->with('environments')
            ->orderBy('name')
            ->get()
            ->map(fn (App $app) => [
                'id' => $app->id,
                'name' => $app->name,
                'slug' => $app->slug,
                'environments' => $app->environments->map(fn (Environment $environment) => CliEnvironment::describe($environment))->values(),
            ]);

        return response()->json(['apps' => $apps]);
    }

    /**
     * One environment's variable values. The app and environment may be given
     * by id or slug. Commented-out variables are left out.
     */
    public function variables(Request $request, string $app, string $environment): JsonResponse
    {
        $model = App::query()
            ->where(fn (Builder $query) => is_numeric($app) ? $query->whereKey((int) $app)->orWhere('slug', $app) : $query->where('slug', $app))
            ->firstOrFail();

        $this->authorize('view', $model);

        $resolved = CliEnvironment::resolve($model, $request->user(), $environment);
        abort_if($resolved === null, 404, 'That environment does not belong to this app.');

        $variables = $resolved->variables()
            ->where('is_commented', false)
            ->where('key', '!=', '')
            ->orderBy('sort_order')
            ->get()
            ->map(fn (Variable $variable) => [
                'key' => $variable->key,
                'value' => (string) $variable->versions()->latest('id')->first()?->value,
            ]);

        return response()->json([
            'app' => ['id' => $model->id, 'name' => $model->name, 'slug' => $model->slug],
            'environment' => CliEnvironment::describe($resolved),
            'variables' => $variables,
        ]);
    }
}
