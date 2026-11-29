<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\SlackMessage;

class RotationRequestedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<string>  $keys
     */
    public function __construct(
        public array $keys,
        public string $environmentLabel,
        public string $reason,
        public ?User $user,
    ) {}

    public function via($notifiable): array
    {
        return ['slack'];
    }

    public function toSlack($notifiable): SlackMessage
    {
        $app = $notifiable;
        $who = $this->user === null ? 'Someone' : $this->user->name;
        $count = count($this->keys);
        $what = $count === 1 ? "\"{$this->keys[0]}\"" : "{$count} variables";

        return (new SlackMessage)
            ->warning()
            ->content("{$who} flagged {$what} in {$app->name} ({$this->environmentLabel}) for rotation: {$this->reason}")
            ->to($app->slack_notification_channel);
    }
}
