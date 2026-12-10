<?php

namespace App\Notifications;

use App\Models\PrizeClaim;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PrizeWon extends Notification
{
    public function __construct(public PrizeClaim $claim) {}

    public function via(object $notifiable): array { return ['mail']; }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Breach confirmed: you\'ve won '.$this->claim->prize_name)
            ->greeting('You\'ve won, '.($notifiable->first_name ?: $notifiable->username).'!')
            ->line('Your code '.$this->claim->ticket?->code.' has won **'.$this->claim->prize_name.'**.')
            ->line('To claim it, confirm a delivery address in Great Britain and upload photo ID (passport or driving licence) matching the name and date of birth on your account **within 14 days**. Prizes not claimed within 14 days are forfeited.')
            ->action('Claim my prize', rtrim(config('services.frontend_url'), '/').'/account/wins')
            ->line('Upload a winner or unboxing photo once it arrives and earn bonus site credit.');
    }
}
