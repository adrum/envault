<?php

namespace App\Actions\Variables;

use App\Models\User;
use App\Models\LogEntry;
use App\Models\Variable;
use App\Models\Environment;
use App\Support\Webhooks\WebhookEvents;
use App\Support\Webhooks\WebhookDispatcher;
use App\Notifications\VariableCreatedNotification;

/**
 * Adds a variable with its first value to an environment, logging it and
 * telling the app's notification channels and webhooks, as the web app does.
 */
class CreateVariable
{
    public function __construct(private WebhookDispatcher $webhooks) {}

    public function handle(Environment $environment, string $key, string $value, User $user): Variable
    {
        $environment->loadMissing('app');
        $app = $environment->app;

        /** @var Variable $variable */
        $variable = $app->variables()->create([
            'key' => $key,
            'environment_id' => $environment->id,
            'sort_order' => ((int) $app->variables()->max('sort_order')) + 1,
        ]);
        $variable->versions()->create(['value' => $value, 'user_id' => $user->id]);

        LogEntry::create([
            'action' => 'created',
            'description' => "Created variable \"{$key}\" in \"{$app->name}\"",
            'loggable_type' => 'variable',
            'loggable_id' => $variable->id,
            'user_id' => $user->id,
        ]);

        if ($app->notificationsEnabled()) {
            $app->notify(new VariableCreatedNotification($variable, $user));
        }

        $this->webhooks->dispatch(WebhookEvents::VARIABLE_CREATED, $app, $environment, $user, ['variable' => $variable]);

        return $variable;
    }
}
