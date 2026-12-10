<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Site credit. Every credit is a "lot" with its own expiry (instant-win credit from the free draw and
 * The Safe: 28 days from issue; bonuses, photo credit, refunds and admin credit never expire). Spending always uses the credit
 * that expires soonest; refunds put credit back into the lots it came from.
 */
class WalletService
{
    public const PROMO = 'promo';
    public const SAFE = 'safe';

    /** Expiry for a new credit of this type, or null when it never expires. */
    public static function expiryFor(?string $creditType, ?Carbon $from = null): ?Carbon
    {
        $days = match ($creditType) {
            // One expiry for all prize credit (free-draw £1/£2 and Safe instant wins): 28 days from issue.
            self::PROMO, self::SAFE => (int) Setting::get('credit_expiry_days', 28),
            default => 0,
        };
        return $days > 0 ? ($from ?? now())->copy()->addDays($days) : null;
    }

    /** Positive amount credits the wallet, negative debits it. Safe inside or outside a transaction. */
    public function adjust(User $user, int $amountPence, string $type, string $description, ?Model $source = null, ?string $creditType = null): WalletTransaction
    {
        $tx = DB::transaction(function () use ($user, $amountPence, $type, $description, $source, $creditType) {
            $fresh = User::query()->lockForUpdate()->findOrFail($user->id);
            $new = $fresh->wallet_pence + $amountPence;
            if ($new < 0) throw new RuntimeException('Insufficient site credit.');
            $fresh->forceFill(['wallet_pence' => $new])->save();
            $user->wallet_pence = $new;

            $row = [
                'user_id' => $user->id,
                'amount_pence' => $amountPence,
                'balance_after_pence' => $new,
                'type' => $type,
                'description' => $description,
                'source_type' => $source ? $source::class : null,
                'source_id' => $source?->getKey(),
            ];

            if ($amountPence > 0) {
                // A refund first goes back into the lots the order spent (keeping their expiry dates).
                $restored = $type === 'refund' && $source ? $this->restoreLots($user, $source, $amountPence) : 0;
                $row += [
                    'credit_type' => $creditType,
                    // Terms 9.2(b): all site credit expires (28 days by default); only money refunded to the wallet doesn't.
                    'expires_at' => $type === 'refund' ? null : self::expiryFor($creditType ?? self::PROMO),
                    'remaining_pence' => $amountPence - $restored,
                ];
            } else {
                $row['allocations'] = $this->consume($user, -$amountPence);
            }

            return WalletTransaction::create($row);
        });

        // Keep Omnisend's balance/expiry properties current, and tell it about new credit.
        app(Omnisend::class)->syncContact($user);
        // Instant-win credit is announced when the keycard is scratched, not before (no spoilers).
        if ($amountPence > 0 && in_array($type, ['photo_reward', 'tier_bonus', 'admin'], true)) {
            app(Omnisend::class)->event($user, Omnisend::CREDIT_ADDED, [
                'amount' => $amountPence / 100,
                'credit_type' => $creditType ?? 'standard',
                'expires_at' => $tx->expires_at?->toIso8601String(),
                'reason' => $description,
                'wallet_credit_balance' => $user->wallet_pence / 100,
                'credit_needs_paid_ticket' => true,
            ]);
        }
        return $tx;
    }

    /** Take credit from open lots, soonest expiry first. Returns [[lot id, pence], ...]. */
    private function consume(User $user, int $pence): array
    {
        $out = [];
        $lots = WalletTransaction::query()->where('user_id', $user->id)->openLots()
            ->orderByRaw('expires_at is null')->orderBy('expires_at')->orderBy('id')
            ->lockForUpdate()->get();
        foreach ($lots as $lot) {
            if ($pence <= 0) break;
            $take = min($pence, $lot->remaining_pence);
            $lot->forceFill(['remaining_pence' => $lot->remaining_pence - $take])->save();
            $out[] = [$lot->id, $take];
            $pence -= $take;
        }
        // Anything left came from balance that pre-dates credit lots (never expires).
        return $out;
    }

    private function restoreLots(User $user, Model $source, int $max): int
    {
        $debit = WalletTransaction::query()->where('user_id', $user->id)->where('amount_pence', '<', 0)
            ->where('source_type', $source::class)->where('source_id', $source->getKey())
            ->whereNotNull('allocations')->latest('id')->lockForUpdate()->first();
        if (! $debit || ! $debit->allocations) return 0;
        $restored = 0;
        foreach ($debit->allocations as [$lotId, $pence]) {
            $give = min($pence, $max - $restored);
            if ($give <= 0) break;
            WalletTransaction::query()->whereKey($lotId)->increment('remaining_pence', $give);
            $restored += $give;
        }
        $debit->forceFill(['allocations' => []])->save(); // never restore the same spend twice
        return $restored;
    }

    /** Remove credit whose expiry has passed. Returns how many lots expired. */
    public function expireDue(): int
    {
        $n = 0;
        WalletTransaction::query()->where('remaining_pence', '>', 0)->whereNotNull('expires_at')->where('expires_at', '<=', now())
            ->lazyById(200)->each(function (WalletTransaction $lot) use (&$n) {
                DB::transaction(function () use ($lot, &$n) {
                    $lot = WalletTransaction::query()->lockForUpdate()->find($lot->id);
                    $user = User::query()->lockForUpdate()->find($lot->user_id);
                    if (! $lot || ! $user || $lot->remaining_pence <= 0) return;
                    $amt = min($lot->remaining_pence, $user->wallet_pence);
                    $lot->forceFill(['remaining_pence' => 0])->save();
                    if ($amt <= 0) return;
                    $user->forceFill(['wallet_pence' => $user->wallet_pence - $amt])->save();
                    WalletTransaction::create([
                        'user_id' => $user->id, 'amount_pence' => -$amt, 'balance_after_pence' => $user->wallet_pence,
                        'type' => 'expired', 'description' => 'Expired: '.$lot->description,
                        'source_type' => WalletTransaction::class, 'source_id' => $lot->id,
                    ]);
                    $n++;
                    app(Omnisend::class)->syncContact($user);
                });
            });
        return $n;
    }

    /** The soonest-expiring open credit for a player (for reminders and Omnisend). */
    public static function nextExpiry(User $user): ?WalletTransaction
    {
        return WalletTransaction::query()->where('user_id', $user->id)->openLots()->whereNotNull('expires_at')
            ->orderBy('expires_at')->first();
    }
}
