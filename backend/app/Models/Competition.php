<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

class Competition extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'gallery' => 'array',
            'specs' => 'array',
            'bundles' => 'array',
            'skill_options' => 'array',
            'gold_only' => 'boolean',
            'featured' => 'boolean',
            'opens_at' => 'datetime',
            'closes_at' => 'datetime',
            'draw_at' => 'datetime',
        ];
    }

    public function tickets(): HasMany { return $this->hasMany(Ticket::class); }
    public function instantWins(): HasMany { return $this->hasMany(InstantWin::class); }
    public function draw(): HasOne { return $this->hasOne(Draw::class); }
    public function category(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(Category::class); }

    public function isPaid(): bool { return $this->type !== 'free'; }

    public function soldCount(): int
    {
        return $this->tickets_count ?? $this->tickets()->count();
    }

    public function remaining(): ?int
    {
        return $this->max_tickets === null ? null : max(0, $this->max_tickets - $this->soldCount());
    }

    /** Price in pence for a quantity, using a matching bundle when there is one. */
    public function priceFor(int $qty): int
    {
        foreach ($this->bundles ?? [] as $b) {
            if ((int) $b['qty'] === $qty) return (int) $b['price_pence'];
        }
        return $qty * $this->price_pence;
    }

    /** When the given user may start entering (tier early access applied). */
    public function opensFor(?User $user): ?Carbon
    {
        if (! $this->opens_at) return null;
        $tier = $user?->tier ?? 'bronze';
        if ($this->early_access_hours > 0 && in_array($tier, ['silver', 'gold'], true)) {
            return $this->opens_at->copy()->subHours($this->early_access_hours);
        }
        return $this->opens_at;
    }

    /** Null when the user can enter right now, otherwise a reason code. */
    public function entryBlockReason(?User $user): ?string
    {
        if ($this->status !== 'live') return 'closed';
        if ($this->closes_at && $this->closes_at->isPast()) return 'closed';
        if ($this->gold_only && ($user?->tier ?? 'bronze') !== 'gold') return 'gold_only';
        $opens = $this->opensFor($user);
        if ($opens && $opens->isFuture()) return 'locked';
        if ($this->max_tickets !== null && $this->remaining() <= 0) return 'sold_out';
        return null;
    }
}
