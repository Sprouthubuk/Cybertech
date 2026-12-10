<?php

namespace App\Notifications;

use App\Models\Order;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class OrderConfirmed extends Notification
{
    public function __construct(public Order $order) {}

    public function via(object $notifiable): array { return ['mail']; }

    public function toMail(object $notifiable): MailMessage
    {
        $o = $this->order->loadMissing(['items.competition', 'tickets.competition']);
        $mail = (new MailMessage)
            ->subject('Access granted: order '.$o->reference)
            ->greeting('Access granted, '.($notifiable->first_name ?: $notifiable->username).'!')
            ->line('Your payment is confirmed. Your encrypted entry codes are below and saved in your account.');
        foreach ($o->items as $item) {
            $codes = $o->tickets->where('competition_id', $item->competition_id)->pluck('code');
            $mail->line('**'.$item->competition->title.'** ('.$item->quantity.' '.($item->quantity === 1 ? 'entry' : 'entries').')'.($item->skill_correct ? '' : ' - incorrect skill answer, entries not valid'));
            $mail->line($codes->take(50)->implode(', ').($codes->count() > 50 ? ' and '.($codes->count() - 50).' more' : ''));
        }
        // Terms 8.3: winners are told by email. Credit prizes are revealed when the keycard is scratched.
        $wins = $o->tickets->whereNotNull('instant_win_id')->count();
        if ($wins > 0) {
            $mail->line('**Instant win!** '.($wins === 1 ? 'One of your codes has' : $wins.' of your codes have').' won an instant prize. Scratch your keycards in your account to see what you\'ve won.');
        }
        return $mail->line('Total paid: £'.number_format($o->total_pence / 100, 2).($o->wallet_pence ? ' + £'.number_format($o->wallet_pence / 100, 2).' site credit' : ''))
            ->action('View my entries', rtrim(config('services.frontend_url'), '/').'/orders/'.$o->reference)
            ->line('Good luck! 18+ only. Play responsibly.');
    }
}
