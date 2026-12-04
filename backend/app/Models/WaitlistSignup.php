<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WaitlistSignup extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'email_opt_in' => 'boolean', 'sms_opt_in' => 'boolean',
            'email_consent_at' => 'datetime', 'sms_consent_at' => 'datetime', 'omnisend_queued_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
