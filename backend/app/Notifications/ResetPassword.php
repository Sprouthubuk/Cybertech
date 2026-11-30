<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ResetPassword extends Notification
{
    public function __construct(public string $token) {}

    public function via(object $notifiable): array { return ['mail']; }

    public function toMail(object $notifiable): MailMessage
    {
        $url = rtrim(config('services.frontend_url'), '/').'/reset-password?token='.$this->token.'&email='.urlencode($notifiable->email);
        return (new MailMessage)
            ->subject('Reset your CyberTech Vaults password')
            ->line('We received a request to reset your password.')
            ->action('Reset password', $url)
            ->line('This link expires in 60 minutes. If you didn\'t ask for this, you can ignore this email.');
    }
}
