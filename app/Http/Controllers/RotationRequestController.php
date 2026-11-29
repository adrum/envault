<?php

namespace App\Http\Controllers;

use App\Models\App;
use Inertia\Inertia;
use Inertia\Response;
use App\Models\Variable;
use Illuminate\Http\Request;
use App\Enums\RotationSource;
use App\Models\RotationRequest;
use App\Enums\RotationResolution;
use Illuminate\Http\RedirectResponse;
use App\Support\Rotation\SecretKeyDetector;
use App\Actions\Rotation\ResolveRotationRequest;
use App\Actions\Rotation\FlagVariablesForRotation;

class RotationRequestController extends Controller
{
    /**
     * Every open rotation request on apps the user can see, oldest first.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();

        $requests = RotationRequest::query()
            ->open()
            ->visibleTo($user)
            ->with([
                'variable:id,key,app_id,environment_id',
                'app:id,name,slug',
                'environment',
                'requester:id,first_name,last_name',
            ])
            ->oldest()
            ->get()
            ->map(fn (RotationRequest $rotation) => [
                ...$rotation->toArray(),
                'can_dismiss' => $user->can('dismissRotation', $rotation->app),
            ]);

        return Inertia::render('rotations/index', [
            'requests' => $requests,
        ]);
    }

    /**
     * Flag one variable for rotation.
     */
    public function storeForVariable(Request $request, Variable $variable, FlagVariablesForRotation $flag): RedirectResponse
    {
        $this->authorize('flagRotation', $variable->app);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $result = $flag->handle([$variable], $validated['reason'], RotationSource::WEB, $request->user());

        $result['created']->isEmpty()
            ? toastInfo("\"{$variable->key}\" is already flagged for rotation.")
            : toastSuccess("\"{$variable->key}\" flagged for rotation.");

        return back();
    }

    /**
     * Flag several variables of an app at once, optionally limited to one
     * environment. Without an explicit selection, every secret-looking key
     * in scope is flagged.
     */
    public function storeForApp(Request $request, App $app, FlagVariablesForRotation $flag, SecretKeyDetector $detector): RedirectResponse
    {
        $this->authorize('flagRotation', $app);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'environment_id' => ['nullable', 'integer'],
            'variable_ids' => ['nullable', 'array'],
            'variable_ids.*' => ['integer'],
        ]);

        $query = $app->variables()->where('key', '!=', '');

        if (!empty($validated['environment_id'])) {
            abort_unless($app->environments()->whereKey($validated['environment_id'])->exists(), 404);
            $query->where('environment_id', $validated['environment_id']);
        }

        if (isset($validated['variable_ids'])) {
            $variables = $query->whereKey($validated['variable_ids'])->get();
        } else {
            $variables = $query->get()->filter(fn (Variable $variable) => $detector->isSecret($variable->key));
        }

        if ($variables->isEmpty()) {
            return back()->withErrors(['variable_ids' => 'Select at least one variable to flag.']);
        }

        $result = $flag->handle($variables, $validated['reason'], RotationSource::WEB, $request->user());
        $count = $result['created']->count();

        $count === 0
            ? toastInfo('Those variables are already flagged for rotation.')
            : toastSuccess($count === 1 ? '1 variable flagged for rotation.' : "{$count} variables flagged for rotation.");

        return back();
    }

    /**
     * Close a rotation request as a false positive.
     */
    public function dismiss(Request $request, RotationRequest $rotationRequest, ResolveRotationRequest $resolve): RedirectResponse
    {
        $rotationRequest->loadMissing(['app', 'variable']);

        $this->authorize('dismissRotation', $rotationRequest->app);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $resolve->handle($rotationRequest, RotationResolution::DISMISSED, $request->user(), $validated['note'] ?? null);

        toastSuccess("Rotation flag on \"{$rotationRequest->variable->key}\" dismissed.");

        return back();
    }
}
