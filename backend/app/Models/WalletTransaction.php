<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WalletTransaction extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'expiry_reminded_at' => 'datetime', 'allocations' => 'array'];
    }

    public function user(): BelongsTo { return $this->belongsTo(User::class); }

    /** Credit still available to spend (unspent and not expired). */
    public function scopeOpenLots($q)
    {
        return $q->where('remaining_pence', '>', 0)->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }
}
