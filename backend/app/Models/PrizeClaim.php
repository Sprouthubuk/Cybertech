<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PrizeClaim extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['delivery_address' => 'array', 'photo_featured' => 'boolean', 'forfeit_requested_at' => 'datetime', 'forfeited_at' => 'datetime'];
    }

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function competition(): BelongsTo { return $this->belongsTo(Competition::class); }
    public function ticket(): BelongsTo { return $this->belongsTo(Ticket::class); }
}
