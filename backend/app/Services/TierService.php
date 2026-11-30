<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Vault Clearance: 100 points per £1 spent on paid entries (1 point = 1p).
 * Unlocking Silver or Gold pays a one-off site-credit bonus.
 */
class TierService
{
    public function __construct(private WalletService $wallet) {}

    public static function tiers(): array
    {
        return collect(Setting::get('tiers'))->sortBy('points')->values()->all();
    }

    public static function tierFor(int $points): array
    {
        $current = self::tiers()[0];
        foreach (self::tiers() as $t) if ($points >= $t['points']) $current = $t;
        return $current;
    }

    public static function progress(User $user): array
    {
        $tiers = self::tiers();
        $current = self::tierFor($user->points);
        $next = collect($tiers)->first(fn ($t) => $t['points'] > $user->points);
        return [
            'tier' => $current['key'],
            'tier_name' => $current['name'],
            'points' => $user->points,
            'next_tier' => $next['key'] ?? null,
            'next_tier_name' => $next['name'] ?? null,
            'next_points' => $next['points'] ?? null,
            'percent' => $next ? (int) floor($user->points / max(1, $next['points']) * 100) : 100,
            'pence_to_next' => $next ? (int) ceil(($next['points'] - $user->points) / max(1, Setting::get('points_per_pound')) * 100) : 0,
        ];
    }

    public function awardForSpend(User $user, int $paidEntryPence): void
    {
        $earned = intdiv($paidEntryPence * (int) Setting::get('points_per_pound'), 100);
        if ($earned <= 0) return;

        // Lock the player row so parallel orders read the real running total and a bonus pays once.
        DB::transaction(function () use ($user, $earned) {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $before = self::tierFor($locked->points);
            $locked->forceFill(['points' => $locked->points + $earned])->save();
            $after = self::tierFor($locked->points);
            $user->setRawAttributes($locked->getAttributes(), true);

            if ($after['key'] === $before['key']) return;

            $locked->forceFill(['tier' => $after['key']])->save();
            $user->setRawAttributes($locked->getAttributes(), true);
            // Pay every bonus between old and new tier (e.g. Bronze straight to Gold pays both).
            foreach (self::tiers() as $t) {
                if ($t['points'] > $before['points'] && $t['points'] <= $after['points'] && ($t['bonus_pence'] ?? 0) > 0) {
                    $this->wallet->adjust($locked, (int) $t['bonus_pence'], 'tier_bonus', $t['name'].' clearance unlocked');
                }
            }
            app(Omnisend::class)->event($locked, Omnisend::TIER_UNLOCKED, [
                'new_tier' => $after['name'], 'previous_tier' => $before['name'], 'points' => (int) $locked->points,
                'bonus_credit' => collect(self::tiers())->filter(fn ($t) => $t['points'] > $before['points'] && $t['points'] <= $after['points'])->sum('bonus_pence') / 100,
                'perks' => array_values($after['perks'] ?? []),
            ]);
        });
    }
}
