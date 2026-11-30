<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OmnisendOutbox extends Model
{
    protected $table = 'omnisend_outbox';
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'available_at' => 'datetime', 'sent_at' => 'datetime'];
    }
}
