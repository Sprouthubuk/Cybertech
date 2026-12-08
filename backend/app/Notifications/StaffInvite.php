<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Sent when an owner adds someone to the staff: a link to choose their password. */
class StaffInvite extends Notification
{
    public function __construct(public string $token, public string $role, public string $invitedBy) {}

    public function via(object $notifiable): array { return ['mail']; }

    public function toMail(object $notifiable): MailMessage
    {
        $front = rtrim(config('services.frontend_url'), '/');
        $url = $front.'/reset-password?token='.$this->token.'&email='.urlencode($notifiable->email);
        return (new MailMessage)
            ->subject('You\'ve been added to the CyberTech Vaults admin')
            ->line("{$this->invitedBy} has given you {$this->role} access to the CyberTech Vaults admin.")
            ->line('Choose a password to get started:')
            ->action('Set your password', $url)
            ->line('This link lasts 3 days. If it has expired, ask for a new invite or use "Forgot password" on the login page.')
            ->line('Staff accounts use two-factor sign-in: after choosing your password you\'ll scan a QR code with an authenticator app (such as Google Authenticator or Microsoft Authenticator).')
            ->line('Then sign in at '.$front.'/admin/login');
    }
}
