<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $guarded = ['id', 'is_admin', 'admin_role', 'points', 'tier', 'wallet_pence'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'date_of_birth' => 'date',
            'is_admin' => 'boolean',
            'marketing_opt_in' => 'boolean',
            'sms_opt_in' => 'boolean',
            'email_consent_at' => 'datetime',
            'sms_consent_at' => 'datetime',
            'two_factor_enabled' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'cooling_off_until' => 'datetime',
            'pending_limit_at' => 'datetime',
            'self_excluded_until' => 'datetime',
            'suspended_at' => 'datetime',
            'closed_at' => 'datetime',
            'delivery_address' => 'array',
        ];
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new \App\Notifications\ResetPassword($token));
    }

    public function tickets(): HasMany { return $this->hasMany(Ticket::class); }
    public function orders(): HasMany { return $this->hasMany(Order::class); }
    public function walletTransactions(): HasMany { return $this->hasMany(WalletTransaction::class); }
    public function claims(): HasMany { return $this->hasMany(PrizeClaim::class); }

    public function isBlockedFromPlay(): ?string
    {
        if ($this->closed_at) return 'This account has been closed.';
        if ($this->suspended_at) return 'Your account is suspended. Please contact support.';
        if ($this->self_excluded_until && $this->self_excluded_until->isFuture()) return 'You are self-excluded until '.$this->self_excluded_until->format('j M Y').'.';
        if ($this->cooling_off_until && $this->cooling_off_until->isFuture()) return 'You are on a cooling-off break until '.$this->cooling_off_until->format('j M Y H:i').'.';
        return null;
    }

    public function spentThisMonthPence(): int
    {
        return (int) $this->orders()->where('status', 'paid')
            ->where('paid_at', '>=', now()->startOfMonth())
            ->sum('subtotal_pence');
    }

    /**
     * Card payments this calendar month that could have been made by credit card: anything paid (or still being
     * paid) through the any-card payment page. Debit-only payments don't count. Counting every any-card payment
     * as credit is deliberately cautious, so the cap can never be exceeded.
     */
    public function creditCardSpendThisMonthPence(): int
    {
        return (int) $this->orders()
            ->where(fn ($q) => $q->where('card_route', 'any')->orWhere(fn ($w) => $w->whereNull('card_route')->where('gateway', 'cashflows')))
            ->where(fn ($q) => $q->where(fn ($p) => $p->where('status', 'paid')->where('paid_at', '>=', now()->startOfMonth()))
                ->orWhere(fn ($p) => $p->where('status', 'pending')->where('created_at', '>=', now()->subHours(2))))
            ->sum('total_pence');
    }

    /** Hours a raised or removed monthly spend limit waits before it applies. */
    public const LIMIT_INCREASE_DELAY_HOURS = 24;

    /** Apply a raised/removed spend limit once its 24-hour wait is over. Safe to call any time. */
    public function applyPendingLimit(): void
    {
        if ($this->pending_limit_at && $this->pending_limit_at->isPast()) {
            $this->forceFill(['monthly_limit_pence' => $this->pending_limit_pence, 'pending_limit_pence' => null, 'pending_limit_at' => null])->save();
        }
    }
}
