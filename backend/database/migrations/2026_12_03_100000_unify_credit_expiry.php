<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Final site-credit rules (James, 3 Dec 2026):
 * - One 28-day expiry for all prize credit: free-draw £1/£2 credits no longer expire after 7 days.
 * - No minimum basket: credit just has to be paired with a card payment for at least one ticket.
 * Existing free-draw credit still open is extended to 28 days from when it was issued.
 */
return new class extends Migration
{
    public function up(): void
    {
        $days = (int) json_decode((string) DB::table('settings')->where('key', 'credit_expiry_days_safe')->value('value') ?: '28');
        DB::table('settings')->whereIn('key', ['credit_expiry_days_promo', 'credit_expiry_days_safe', 'min_basket_with_credit_pence'])->delete();
        if ($days > 0 && $days !== 28) {
            DB::table('settings')->updateOrInsert(['key' => 'credit_expiry_days'], ['value' => json_encode($days), 'updated_at' => now(), 'created_at' => now()]);
        }

        DB::table('wallet_transactions')
            ->where('credit_type', 'promo')->where('remaining_pence', '>', 0)->whereNotNull('expires_at')->where('expires_at', '>', now())
            ->orderBy('id')->each(function ($t) use ($days) {
                if ($days <= 0) {
                    DB::table('wallet_transactions')->where('id', $t->id)->update(['expires_at' => null, 'expiry_reminded_at' => null]);
                    return;
                }
                $new = \Illuminate\Support\Carbon::parse($t->created_at)->addDays($days);
                if ($new->gt($t->expires_at)) {
                    DB::table('wallet_transactions')->where('id', $t->id)->update(['expires_at' => $new, 'expiry_reminded_at' => null]);
                }
            });
        Cache::forget('settings.all');
    }

    public function down(): void {}
};
