<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    /** Statuses where a card payment may still arrive (holds can expire while the player is on the payment page). */
    public const AWAITING_PAYMENT = ['pending', 'expired', 'cancelled', 'failed'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['meta' => 'array', 'paid_at' => 'datetime'];
    }

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function items(): HasMany { return $this->hasMany(OrderItem::class); }
    public function tickets(): HasMany { return $this->hasMany(Ticket::class); }
}
