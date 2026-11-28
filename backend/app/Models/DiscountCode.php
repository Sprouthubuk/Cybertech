<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DiscountCode extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'active' => 'boolean'];
    }

    public function isUsable(int $subtotalPence): bool
    {
        return $this->active
            && (! $this->expires_at || $this->expires_at->isFuture())
            && ($this->max_uses === null || $this->used < $this->max_uses)
            && $subtotalPence >= $this->min_basket_pence;
    }

    public function discountFor(int $subtotalPence): int
    {
        $d = $this->type === 'percent' ? intdiv($subtotalPence * $this->value, 100) : $this->value;
        return min($d, $subtotalPence);
    }
}
