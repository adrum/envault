<?php

namespace App\Http\Controllers\Api\V2;

use App\Models\App;
use App\Models\User;
use App\Models\Proposal;
use App\Models\Variable;
use App\Models\Environment;
use App\Models\ProposalItem;
use Illuminate\Http\Request;
use App\Models\EnvironmentType;
use App\Support\CliEnvironment;
use App\Support\CliOAuthClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use App\Actions\Variables\GenerateAndSaveSecrets;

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
            'server_version' => config('app.version'),
            // Every scope this server knows, so the CLI only asks for those.
            'scope' => implode(' ', CliEnvironment::SCOPES),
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
            'can_write' => $user->tokenCan(CliEnvironment::WRITE_SCOPE) || $user->tokenCan(CliEnvironment::PROPOSE_SCOPE),
            'write_access' => match (true) {
                $user->tokenCan(CliEnvironment::WRITE_SCOPE) => 'direct',
                $user->tokenCan(CliEnvironment::PROPOSE_SCOPE) => 'propose',
                default => 'read',
            },
        ]);
    }

    /**
     * The environment types an environment can be created with.
     */
    public function environmentTypes(): JsonResponse
    {
        return response()->json([
            'environment_types' => EnvironmentType::query()->orderBy('sort_order')->get()->map(fn (EnvironmentType $type): array => [
                'id' => $type->id,
                'name' => $type->name,
                'is_local' => (bool) $type->is_local,
                'per_app_limit' => $type->per_app_limit,
            ]),
        ]);
    }

    /**
     * One environment's variables without their values: what an agent needs
     * to see what's there, what's flagged for rotation and what Envault can
     * generate, without reading a secret.
     */
    public function keys(Request $request, GenerateAndSaveSecrets $secrets, string $app, string $environment): JsonResponse
    {
        [$model, $resolved] = $this->target($request, $app, $environment);

        $generators = $secrets->generators($resolved);

        $variables = $resolved->variables()
            ->where('key', '!=', '')
            ->with(['openRotationRequest', 'versions' => fn ($query) => $query->latest('id')->limit(1)])
            ->orderBy('sort_order')
            ->get()
            ->map(function (Variable $variable) use ($generators): array {
                $generator = $generators[$variable->key] ?? null;
                $latest = $variable->versions->first();

                return [
                    'key' => $variable->key,
                    'commented' => (bool) $variable->is_commented,
                    'empty' => $latest === null || (string) $latest->value === '',
                    'needs_rotation' => $variable->openRotationRequest !== null,
                    'generator' => $generator?->canGenerate() ? ['id' => $generator->id, 'label' => $generator->label] : null,
                    'updated_at' => $latest?->created_at?->toIso8601String(),
                ];
            });

        return response()->json([
            'app' => ['id' => $model->id, 'name' => $model->name, 'slug' => $model->slug],
            'environment' => CliEnvironment::describe($resolved),
            'variables' => $variables,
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
     * Proposals the person can see, newest first, optionally for one app or
     * environment: their status and which keys they change, never values.
     */
    public function proposals(Request $request): JsonResponse
    {
        $query = Proposal::query()->visibleTo($request->user())->with(['app', 'environment', 'proposer', 'reviewer', 'items'])->latest('id');

        if (filled($request->query('app'))) {
            $app = CliEnvironment::app((string) $request->query('app'));
            $query->where('app_id', $app->id);

            if (filled($request->query('env'))) {
                $environment = CliEnvironment::resolve($app, $request->user(), (string) $request->query('env'));
                abort_if($environment === null, 404, 'That environment does not belong to this app.');
                $query->where('environment_id', $environment->id);
            }
        }

        if ($request->boolean('pending')) {
            $query->pending();
        }

        return response()->json(['proposals' => $query->limit(50)->get()->map(fn (Proposal $proposal) => $this->describeProposal($proposal))]);
    }

    /**
     * One proposal's status, for `envault proposals --wait`.
     */
    public function proposal(Request $request, Proposal $proposal): JsonResponse
    {
        $this->authorize('view', $proposal->app);

        return response()->json(['proposal' => $this->describeProposal($proposal->load(['app', 'environment', 'proposer', 'reviewer', 'items']))]);
    }

    /**
     * @return array<string, mixed>
     */
    private function describeProposal(Proposal $proposal): array
    {
        return [
            'id' => $proposal->id,
            'status' => $proposal->effectiveStatus(),
            'app' => $proposal->app->slug,
            'environment' => $proposal->environment->slug,
            'proposed_by' => $proposal->proposer?->name,
            'reviewed_by' => $proposal->reviewer?->name,
            'review_note' => $proposal->review_note,
            'created_at' => $proposal->created_at?->toIso8601String(),
            'reviewed_at' => $proposal->reviewed_at?->toIso8601String(),
            'url' => route('proposals.index', ['proposal' => $proposal->id]),
            'changes' => $proposal->items->map(fn (ProposalItem $item): array => [
                'key' => $item->key,
                'action' => $item->action,
                'status' => $item->status,
            ])->values(),
        ];
    }

    /**
     * One environment's variable values. The app and environment may be given
     * by id or slug. Commented-out variables are left out.
     */
    public function variables(Request $request, string $app, string $environment): JsonResponse
    {
        [$model, $resolved] = $this->target($request, $app, $environment);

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

    /**
     * The app (by id or slug) and one of its environments (by id or slug),
     * after checking the person can see the app.
     *
     * @return array{0: App, 1: Environment}
     */
    private function target(Request $request, string $app, string $environment): array
    {
        $model = CliEnvironment::app($app);

        $this->authorize('view', $model);

        $resolved = CliEnvironment::resolve($model, $request->user(), $environment);
        abort_if($resolved === null, 404, 'That environment does not belong to this app.');

        return [$model, $resolved];
    }
}
