<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InstantWin extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['ticket_number']; // never leak unclaimed winning numbers

    protected function casts(): array
    {
        return ['won_at' => 'datetime'];
    }

    public function competition(): BelongsTo { return $this->belongsTo(Competition::class); }
    public function ticket(): BelongsTo { return $this->belongsTo(Ticket::class); }
}
