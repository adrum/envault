<?php

namespace App\Actions\Variables;

use App\Models\User;
use App\Models\LogEntry;
use App\Models\Variable;
use App\Models\Environment;
use InvalidArgumentException;
use Illuminate\Support\Facades\DB;
use App\Support\Webhooks\WebhookEvents;
use App\Support\Generators\SecretGenerator;
use App\Support\Webhooks\WebhookDispatcher;
use App\Support\Generators\SecretGenerators;

/**
 * Generates new values server-side and saves them, so the values never pass
 * through a browser form or an agent. A key pair writes every key in its
 * group; replacing APP_KEY keeps the old key in APP_PREVIOUS_KEYS.
 *
 * Each save is a normal new version: audited, notified, sent to webhooks,
 * reversible by rollback, and it resolves an open rotation flag.
 */
class GenerateAndSaveSecrets
{
    public function __construct(
        private SecretGenerators $generators,
        private SaveVariableValue $save,
        private WebhookDispatcher $webhooks,
    ) {}

    /**
     * The generator that would run for this key in this environment.
     */
    public function generatorFor(Environment $environment, string $key): ?SecretGenerator
    {
        return $this->generators->for($key, $this->currentValues($environment));
    }

    /**
     * @return list<array{key: string, variable_id: int, created: bool, public_value: string|null}>
     */
    /**
     * The generator for each of the environment's variables, worked out from
     * one read of its values, so listing many keys stays cheap.
     *
     * @return array<string, SecretGenerator|null>
     */
    public function generators(Environment $environment): array
    {
        $values = $this->currentValues($environment);

        return collect($values)
            ->mapWithKeys(fn (string $value, string $key): array => [$key => $this->generators->for($key, $values)])
            ->all();
    }

    public function handle(Environment $environment, string $key, User $user): array
    {
        $generator = $this->generatorFor($environment, $key);

        if ($generator === null || !$generator->canGenerate()) {
            throw new InvalidArgumentException("Envault can't generate a value for {$key}.");
        }

        $environment->loadMissing('app');
        $values = $generator->generate();

        if ($generator->id === 'laravel-app-key') {
            $values += $this->previousKeys($environment, $values['APP_KEY']);
        }

        return DB::transaction(fn () => collect($values)
            ->map(fn (string $value, string $variableKey) => $this->store($environment, $variableKey, $value, $user, in_array($variableKey, $generator->publicKeys, true)))
            ->values()
            ->all());
    }

    /**
     * @return array{key: string, variable_id: int, created: bool, public_value: string|null}
     */
    private function store(Environment $environment, string $key, string $value, User $user, bool $isPublic): array
    {
        $app = $environment->app;
        $variable = $this->activeVariable($environment, $key);
        $created = $variable === null;

        if ($created) {
            $variable = $app->variables()->create([
                'key' => $key,
                'environment_id' => $environment->id,
                'sort_order' => ((int) $app->variables()->where('environment_id', $environment->id)->max('sort_order')) + 1,
            ]);
            $variable->versions()->create(['value' => $value, 'user_id' => $user->id]);

            LogEntry::create([
                'action' => 'created',
                'description' => "Created variable \"{$key}\" in \"{$app->name}\" with a generated value",
                'loggable_type' => 'variable',
                'loggable_id' => $variable->id,
                'user_id' => $user->id,
            ]);
        } else {
            $this->save->handle($variable, $value, $user);
        }

        $this->webhooks->dispatch(
            $created ? WebhookEvents::VARIABLE_CREATED : WebhookEvents::VARIABLE_UPDATED,
            $app,
            $environment,
            $user,
            ['variable' => $variable],
        );

        return [
            'key' => $key,
            'variable_id' => $variable->id,
            'created' => $created,
            'public_value' => $isPublic ? $value : null,
        ];
    }

    /**
     * Laravel decrypts with APP_PREVIOUS_KEYS when the current key fails, so the
     * outgoing key goes to the front of that list.
     *
     * @return array<string, string>
     */
    private function previousKeys(Environment $environment, string $newKey): array
    {
        $current = $this->currentValues($environment);
        $outgoing = $current['APP_KEY'] ?? '';

        if ($outgoing === '' || $outgoing === $newKey) {
            return [];
        }

        $previous = array_filter(array_map('trim', explode(',', $current['APP_PREVIOUS_KEYS'] ?? '')));

        return ['APP_PREVIOUS_KEYS' => implode(',', array_values(array_unique([$outgoing, ...$previous])))];
    }

    private function activeVariable(Environment $environment, string $key): ?Variable
    {
        return Variable::where('environment_id', $environment->id)
            ->where('key', $key)
            ->where('is_commented', false)
            ->first();
    }

    /**
     * @return array<string, string>
     */
    private function currentValues(Environment $environment): array
    {
        return Variable::where('environment_id', $environment->id)
            ->where('is_commented', false)
            ->where('key', '!=', '')
            ->get()
            ->mapWithKeys(fn (Variable $variable) => [$variable->key => (string) $variable->versions()->latest('id')->first()?->value])
            ->all();
    }
}
