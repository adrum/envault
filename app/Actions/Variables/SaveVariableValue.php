<?php

namespace App\Actions\Variables;

use App\Models\User;
use App\Models\LogEntry;
use App\Models\Variable;
use App\Notifications\VariableUpdatedNotification;

/**
 * Saves a new value for a variable: a new version (which also clears an open
 * rotation flag when the value changed), an audit log entry and the app's
 * Slack notification. Shared by editing a variable and rotating a flagged one.
 */
class SaveVariableValue
{
    public function handle(Variable $variable, string $value, User $user): void
    {
        $variable->loadMissing('app');
        $app = $variable->app;

        $variable->versions()->create(['value' => $value, 'user_id' => $user->id]);

        LogEntry::create([
            'action' => 'updated_value',
            'description' => "Updated value of \"{$variable->key}\" in \"{$app->name}\"",
            'loggable_type' => 'variable',
            'loggable_id' => $variable->id,
            'user_id' => $user->id,
        ]);

        if ($app->notificationsEnabled()) {
            $app->notify(new VariableUpdatedNotification($variable, $user, 'value'));
        }
    }
}
