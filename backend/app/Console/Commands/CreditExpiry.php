<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Models\WalletTransaction;
use App\Services\Omnisend;
use App\Services\WalletService;
use Illuminate\Console\Command;

/** Expires site credit past its date and sends "expiring soon" reminders 48 hours before. */
class CreditExpiry extends Command
{
    protected $signature = 'ctv:credit-expiry';
    protected $description = 'Expire old site credit and remind players 48 hours before credit expires';

    public function handle(WalletService $wallet, Omnisend $omnisend): int
    {
        $expired = $wallet->expireDue();

        $reminded = 0;
        WalletTransaction::query()->with('user')->openLots()->whereNotNull('expires_at')
            ->where('expires_at', '<=', now()->addHours(48))->whereNull('expiry_reminded_at')
            ->lazyById(200)->each(function (WalletTransaction $lot) use ($omnisend, &$reminded) {
                $lot->forceFill(['expiry_reminded_at' => now()])->save();
                if (! $lot->user) return;
                $omnisend->event($lot->user, Omnisend::CREDIT_EXPIRING, [
                    'amount_expiring' => $lot->remaining_pence / 100,
                    'expires_at' => $lot->expires_at->toIso8601String(),
                    'credit_type' => $lot->credit_type,
                    'wallet_credit_balance' => $lot->user->wallet_pence / 100,
                    'min_basket' => (int) Setting::get('min_basket_with_credit_pence') / 100,
                    'spend_url' => rtrim(config('services.frontend_url'), '/').'/competitions',
                ]);
                $reminded++;
            });

        $this->info("Expired {$expired} credit lots, sent {$reminded} reminders.");
        return self::SUCCESS;
    }
}
