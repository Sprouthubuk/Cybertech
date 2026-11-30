<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Plain alert to the support inbox (contact form messages, refunds needed). */
class StaffAlert extends Notification
{
    public function __construct(public string $subject, public array $lines, public ?string $replyTo = null) {}

    public function via(object $notifiable): array { return ['mail']; }

    public function toMail(object $notifiable): MailMessage
    {
        $m = (new MailMessage)->subject($this->subject);
        if ($this->replyTo) $m->replyTo($this->replyTo);
        foreach ($this->lines as $l) $m->line($l);
        return $m;
    }
}
