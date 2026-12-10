<?php

namespace App\Notifications;

use App\Models\Competition;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells entrants a drop's draw time has changed: it sold out early (terms 7.2) or the draw had to move (7.7).
 * Queued, because a drop can have thousands of entrants.
 */
class DrawTimeChanged extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Competition $competition, public bool $soldOut) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $c = $this->competition;
        $when = $c->draw_at?->copy()->timezone('Europe/London')->format('l j F Y \a\t g:ia');
        $url = rtrim(config('services.frontend_url'), '/').'/competitions/'.$c->slug;

        return (new MailMessage)
            ->subject(($this->soldOut ? 'Sold out: new draw time for ' : 'New draw time for ').$c->title)
            ->greeting('Hi '.($notifiable->first_name ?: $notifiable->username).',')
            ->line($this->soldOut
                ? 'Every ticket in **'.$c->title.'** has now sold, so the draw is moving forward.'
                : 'The draw for **'.$c->title.'** has had to move.')
            ->line($when ? 'It will now take place live on stream on **'.$when.'** (UK time).' : 'We will confirm the new time on the drop page.')
            ->line('Your entries are already in the draw. You don\'t need to do anything.')
            ->action('View the drop', $url);
    }
}
