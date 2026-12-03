<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Draw extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['seed']; // only exposed once drawn (see resource)

    protected function casts(): array
    {
        return ['drawn_at' => 'datetime', 'unawarded' => 'boolean'];
    }

    public function competition(): BelongsTo { return $this->belongsTo(Competition::class); }
    public function winningTicket(): BelongsTo { return $this->belongsTo(Ticket::class, 'winning_ticket_id'); }
}
