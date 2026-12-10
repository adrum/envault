<?php

namespace App\Http\Controllers\Api\V2;

use App\Models\App;
use App\Models\User;
use App\Models\LogEntry;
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
use App\Actions\Proposals\QueueChange;
use App\Support\Webhooks\WebhookEvents;
use App\Actions\Variables\CreateVariable;
use App\Support\Rotation\SecretFingerprint;
use App\Support\Webhooks\WebhookDispatcher;
use Illuminate\Support\Facades\RateLimiter;
use App\Actions\Variables\SaveVariableValue;
use App\Actions\Variables\GenerateAndSaveSecrets;

/**
 * Changes the Envault CLI can make with the cli:write scope, which the person
 * grants by ticking "Allow changes" when approving the CLI's sign-in. Every
 * change is checked against the same policies as the web app, and no
 * response ever contains a secret value.
 */
class CliWriteController extends Controller
{
    private const KEY_RULES = ['required', 'string', 'alpha_dash', 'max:255'];

    public function createEnvironment(Request $request, WebhookDispatcher $webhooks, string $app): JsonResponse
    {
        $model = CliEnvironment::app($app);
        $this->authorize('update', $model);

        $validated = $request->validate([
            'type' => ['required', 'string'],
            'label' => ['nullable', 'string', 'max:255'],
        ]);

        $type = EnvironmentType::query()
            ->where(fn ($query) => is_numeric($validated['type']) ? $query->whereKey((int) $validated['type'])->orWhere('name', $validated['type']) : $query->where('name', $validated['type']))
            ->first();
        abort_if($type === null, 422, "There's no environment type called \"{$validated['type']}\".");

        if ($type->per_app_limit !== null) {
            $count = $model->environments()->where('environments.environment_type_id', $type->id)->count();
            abort_if($count >= $type->per_app_limit, 422, "{$model->name} already has the maximum number of \"{$type->name}\" environments.");
        }

        $label = $type->per_app_limit !== 1 && filled($validated['label'] ?? null) ? $validated['label'] : null;

        /** @var User $user */
        $user = $request->user();

        $environment = $model->environments()->create([
            'environment_type_id' => $type->id,
            'label' => $type->name,
            'color' => $type->color,
            'custom_label' => $label,
        ]);

        $webhooks->dispatch(WebhookEvents::ENVIRONMENT_CREATED, $model, $environment, $user);

        LogEntry::create([
            'action' => 'environment_added',
            'description' => 'Added "' . ($label ?? $type->name) . "\" environment to \"{$model->name}\"",
            'loggable_type' => 'app',
            'loggable_id' => $model->id,
            'user_id' => $user->id,
        ]);

        return response()->json(['environment' => CliEnvironment::describe($environment->refresh())], 201);
    }

    /**
     * Saves one variable's value. A key the environment doesn't have yet is
     * only added when `create` is set, so a typo doesn't quietly add a variable.
     */
    public function set(Request $request, SaveVariableValue $save, CreateVariable $create, string $app, string $environment, string $key): JsonResponse
    {
        [$model, $resolved] = $this->target($request, $app, $environment);

        $validated = validator(['key' => $key, ...$request->all()], [
            'key' => self::KEY_RULES,
            'value' => ['present', 'nullable', 'string'],
            'create' => ['sometimes', 'boolean'],
        ])->validate();

        /** @var User $user */
        $user = $request->user();
        $value = (string) ($validated['value'] ?? '');
        $variable = $this->activeVariable($resolved, $key);

        if ($variable === null) {
            abort_unless($validated['create'] ?? false, 404, "{$key} isn't in this environment. To add it, pass create (`--create` in the CLI).");
            $this->authorize('createVariable', $model);

            if ($this->queues($request, $resolved)) {
                return $this->queued([$this->queue($request, $resolved, ProposalItem::CREATE, $key, $value)], ['key' => $key, 'created' => false]);
            }

            $create->handle($resolved, $key, $value, $user);

            return response()->json(['key' => $key, 'created' => true], 201);
        }

        $this->authorize('update', $variable);

        if ($this->queues($request, $resolved)) {
            return $this->queued([$this->queue($request, $resolved, ProposalItem::SET, $key, $value)], ['key' => $key, 'created' => false]);
        }

        $save->handle($variable, $value, $user);
        $this->dispatchUpdated($model, $resolved, $user, $variable);

        return response()->json(['key' => $key, 'created' => false]);
    }

    /** Tests allowed per person, app, environment and key, per minute and per day. */
    private const TESTS_PER_MINUTE = 5;

    private const TESTS_PER_DAY = 100;

    /**
     * Whether a variable holds an expected value, answering only match,
     * no_match, missing or empty. The CLI sends the SHA-256 of the expected
     * value, hashed on the client, so the value itself never reaches the
     * server, its logs or this response; it is compared in constant time
     * through the keyed fingerprint stored with every value.
     *
     * A yes/no answer can be used to guess weak values one try at a time, so
     * it needs the same permission as saving the value, is rate limited per
     * key, and every test is written to the activity log (without the hash).
     */
    public function test(Request $request, SecretFingerprint $fingerprints, string $app, string $environment, string $key): JsonResponse
    {
        [$model, $resolved] = $this->target($request, $app, $environment);

        $validated = validator(['key' => $key, ...$request->only('sha256')], [
            'key' => self::KEY_RULES,
            'sha256' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/i'],
        ], [
            'sha256.regex' => 'Send the SHA-256 hex digest of the expected value, hashed locally; never the value itself.',
        ])->validate();

        /** @var User $user */
        $user = $request->user();
        $variable = $this->activeVariable($resolved, $key);

        $variable === null
            ? $this->authorize('createVariable', $model)
            : $this->authorize('update', $variable);

        $limiter = "cli-test:{$user->id}:{$model->id}:{$resolved->id}:{$key}";
        foreach ([[self::TESTS_PER_MINUTE, 60, 'minute'], [self::TESTS_PER_DAY, 86400, 'day']] as [$limit, $decay, $period]) {
            if (RateLimiter::tooManyAttempts("{$limiter}:{$period}", $limit)) {
                return response()->json([
                    'message' => "Too many tests of {$key}. Try again in " . RateLimiter::availableIn("{$limiter}:{$period}") . ' seconds.',
                ], 429);
            }
        }
        RateLimiter::hit("{$limiter}:minute", 60);
        RateLimiter::hit("{$limiter}:day", 86400);

        $latest = $variable?->versions()->latest('id')->first();
        $stored = $latest === null ? null : ($latest->fingerprint ?? $fingerprints->forValue((string) $latest->value));

        $result = match (true) {
            $variable === null => 'missing',
            $stored === null || hash_equals($stored, $fingerprints->forValue('')) => 'empty',
            hash_equals($stored, $fingerprints->forDigest($validated['sha256'])) => 'match',
            default => 'no_match',
        };

        LogEntry::create([
            'action' => 'tested_value',
            'description' => "Tested the value of \"{$key}\" in \"{$model->name}\" ({$resolved->label}): " . str_replace('_', ' ', $result),
            'loggable_type' => $variable !== null ? 'variable' : 'app',
            'loggable_id' => $variable !== null ? $variable->id : $model->id,
            'user_id' => $user->id,
        ]);

        return response()->json(['key' => $key, 'result' => $result]);
    }

    /**
     * Generates new values on the server and saves them, without returning
     * them (only the public half of a key pair is returned).
     */
    public function generate(Request $request, GenerateAndSaveSecrets $secrets, string $app, string $environment): JsonResponse
    {
        [$model, $resolved] = $this->target($request, $app, $environment);
        $this->authorize('createVariable', $model);

        $validated = $request->validate([
            'keys' => ['required', 'array', 'min:1', 'max:50'],
            'keys.*' => self::KEY_RULES,
            'create' => ['sometimes', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $saved = [];
        $queued = [];
        $queues = $this->queues($request, $resolved);

        foreach (array_unique($validated['keys']) as $key) {
            if (collect($saved)->contains('key', $key)) {
                continue; // The other half of a key pair generated earlier.
            }

            abort_unless(
                ($validated['create'] ?? false) || $this->activeVariable($resolved, $key) !== null,
                404,
                "{$key} isn't in this environment. To add it, pass create (`--create` in the CLI).",
            );

            $generator = $secrets->generatorFor($resolved, $key);
            abort_unless($generator !== null && $generator->canGenerate(), 422, "Envault can't generate a value for {$key}.");

            if ($queues) {
                $queued[] = $this->queue($request, $resolved, ProposalItem::GENERATE, $key);

                continue;
            }

            foreach ($secrets->handle($resolved, $key, $user) as $result) {
                $saved[] = [
                    'key' => $result['key'],
                    'created' => $result['created'],
                    'generator' => $generator->label,
                    'public_value' => $result['public_value'],
                ];
            }
        }

        if ($queues) {
            return $this->queued($queued, ['saved' => []]);
        }

        return response()->json(['saved' => $saved]);
    }

    /**
     * Adds the keys an environment is missing from a template such as
     * .env.example. Existing variables are never changed. With `generate`,
     * keys Envault can generate get fresh values instead of the template's.
     */
    public function import(Request $request, GenerateAndSaveSecrets $secrets, CreateVariable $create, string $app, string $environment): JsonResponse
    {
        [$model, $resolved] = $this->target($request, $app, $environment);
        $this->authorize('createVariable', $model);

        $validated = $request->validate([
            'variables' => ['required', 'array', 'max:500'],
            'variables.*' => ['nullable', 'string'],
            'generate' => ['sometimes', 'boolean'],
        ]);
        $this->validateKeys(array_keys($validated['variables']));

        /** @var User $user */
        $user = $request->user();
        $existing = $resolved->variables()->where('is_commented', false)->pluck('key')->all();
        $missing = array_diff_key($validated['variables'], array_flip($existing));

        $created = [];
        $generated = [];
        $queued = [];
        $queues = $this->queues($request, $resolved);

        DB::transaction(function () use ($request, $queues, $missing, $validated, $secrets, $resolved, $user, $create, &$created, &$generated, &$queued): void {
            foreach ($missing as $key => $value) {
                $key = (string) $key;

                if (in_array($key, $generated, true) || in_array($key, $created, true)) {
                    continue;
                }

                $generator = ($validated['generate'] ?? false) ? $secrets->generatorFor($resolved, $key) : null;

                if ($queues) {
                    $generates = $generator !== null && $generator->canGenerate();
                    $queued[] = $this->queue($request, $resolved, $generates ? ProposalItem::GENERATE : ProposalItem::CREATE, $key, $generates ? null : (string) $value);
                    $generates ? $generated[] = $key : $created[] = $key;

                    continue;
                }

                if ($generator !== null && $generator->canGenerate()) {
                    foreach ($secrets->handle($resolved, $key, $user) as $result) {
                        $generated[] = $result['key'];
                    }

                    continue;
                }

                $create->handle($resolved, $key, (string) $value, $user);
                $created[] = $key;
            }
        });

        $result = [
            'created' => $created,
            'generated' => $generated,
            'skipped' => array_values(array_intersect(array_keys($validated['variables']), $existing)),
        ];

        return $queues && $queued !== [] ? $this->queued($queued, $result) : response()->json($result);
    }

    /**
     * Sends a local .env up: changed values are saved and new keys added. Only
     * allowed for environments whose type is marked for local development, so
     * a laptop's .env can never overwrite staging or production.
     */
    public function push(Request $request, SaveVariableValue $save, CreateVariable $create, string $app, string $environment): JsonResponse
    {
        [$model, $resolved] = $this->target($request, $app, $environment);

        abort_unless(
            (bool) $resolved->environmentType?->is_local,
            403,
            "{$resolved->label} isn't a local development environment, so a .env can't be pushed to it. Use set or import instead.",
        );

        $validated = $request->validate([
            'variables' => ['required', 'array', 'max:500'],
            'variables.*' => ['nullable', 'string'],
        ]);
        $this->validateKeys(array_keys($validated['variables']));

        /** @var User $user */
        $user = $request->user();
        $variables = $resolved->variables()->where('is_commented', false)->get()->keyBy('key');
        $updated = [];
        $created = [];
        $queued = [];
        $queues = $this->queues($request, $resolved);

        DB::transaction(function () use ($request, $queues, $validated, $variables, $model, $resolved, $user, $save, $create, &$updated, &$created, &$queued): void {
            foreach ($validated['variables'] as $key => $value) {
                $key = (string) $key;
                $value = (string) $value;
                /** @var Variable|null $variable */
                $variable = $variables->get($key);

                if ($variable === null) {
                    $this->authorize('createVariable', $model);
                    $queues
                        ? $queued[] = $this->queue($request, $resolved, ProposalItem::CREATE, $key, $value)
                        : $create->handle($resolved, $key, $value, $user);
                    $created[] = $key;

                    continue;
                }

                if ((string) $variable->latestVersion?->value === $value) {
                    continue;
                }

                $this->authorize('update', $variable);

                if ($queues) {
                    $queued[] = $this->queue($request, $resolved, ProposalItem::SET, $key, $value);
                } else {
                    $save->handle($variable, $value, $user);
                    $this->dispatchUpdated($model, $resolved, $user, $variable);
                }
                $updated[] = $key;
            }
        });

        $result = ['updated' => $updated, 'created' => $created];

        return $queues && $queued !== [] ? $this->queued($queued, $result) : response()->json($result);
    }

    /**
     * Whether changes from this login go into a proposal for approval in the
     * web app instead of applying: always for a login approved to propose
     * changes, and for any login when the environment's type needs approval.
     */
    private function queues(Request $request, Environment $environment): bool
    {
        /** @var User $user */
        $user = $request->user();

        return !$user->tokenCan(CliEnvironment::WRITE_SCOPE) || (bool) $environment->environmentType?->requires_approval;
    }

    private function queue(Request $request, Environment $environment, string $action, string $key, ?string $value = null): ProposalItem
    {
        /** @var User $user */
        $user = $request->user();

        return app(QueueChange::class)->handle($environment, $user, 'cli', CliOAuthClient::NAME, $action, $key, $value);
    }

    /**
     * The answer when changes were queued instead of applied: which proposal
     * they joined and where to review it.
     *
     * @param  list<ProposalItem>  $items
     * @param  array<string, mixed>  $result
     */
    private function queued(array $items, array $result): JsonResponse
    {
        $proposal = $items[0]->proposal;

        return response()->json([
            ...$result,
            'queued' => true,
            'proposal' => [
                'id' => $proposal->id,
                'changes' => $proposal->items()->where('status', ProposalItem::PENDING)->count(),
                'url' => route('proposals.index', ['proposal' => $proposal->id]),
            ],
        ], 202);
    }

    /**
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

    private function activeVariable(Environment $environment, string $key): ?Variable
    {
        return $environment->variables()->where('key', $key)->where('is_commented', false)->first();
    }

    /**
     * @param  list<int|string>  $keys
     */
    private function validateKeys(array $keys): void
    {
        validator(['keys' => array_map('strval', $keys)], ['keys.*' => self::KEY_RULES])->validate();
    }

    private function dispatchUpdated(App $app, Environment $environment, User $user, Variable $variable): void
    {
        app(WebhookDispatcher::class)->dispatch(WebhookEvents::VARIABLE_UPDATED, $app, $environment, $user, ['variable' => $variable]);
    }
}
