<?php

namespace App\Notifications;

use App\Models\Ticket;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A postal or free entry's ticket matched a site-credit instant win (terms 8.3: winners are told by email). */
class PostalInstantWin extends Notification
{
    public function __construct(public Ticket $ticket, public string $prizeName) {}

    public function via(object $notifiable): array { return ['mail']; }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Instant win: your entry won '.$this->prizeName)
            ->greeting('Good news, '.($notifiable->first_name ?: $notifiable->username).'!')
            ->line('Your entry into **'.$this->ticket->competition?->title.'** was given code '.$this->ticket->code.', which has won **'.$this->prizeName.'**.')
            ->line('It has been added to your wallet. Site credit expires after 28 days, has no cash value and can only be used alongside at least one ticket paid by card.')
            ->action('View my wallet', rtrim(config('services.frontend_url'), '/').'/account/wallet');
    }
}
