<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Omnisend;
use Illuminate\Console\Command;

/** Sends one of every CyberTech event for an existing account, so each Omnisend flow trigger can be checked. */
class OmnisendTest extends Command
{
    protected $signature = 'omnisend:test {email : Email of an account on this site}';
    protected $description = 'Send a sample of every Omnisend event for one account';

    public function handle(Omnisend $omnisend): int
    {
        if (! $omnisend->enabled()) { $this->error('OMNISEND_API_KEY is not set.'); return self::FAILURE; }
        $u = User::query()->where('email', strtolower($this->argument('email')))->first();
        if (! $u) { $this->error('No account with that email.'); return self::FAILURE; }
        $front = rtrim(config('services.frontend_url'), '/');
        $code = 'CTV-TEST-0000-0001';
        $win = fn (string $prize, string $type, ?int $p) => Omnisend::winProps($prize, $type, $p, $code, null) + ['competition' => 'TEST: The Safe', 'test' => true];
        $events = [
            Omnisend::SIGNED_UP => ['username' => $u->username, 'clearance_tier' => 'Bronze', 'free_draw_url' => $front.'/competitions?type=free'],
            Omnisend::FREE_TICKET => ['access_code' => $code, 'ticket_number' => 1, 'competition' => 'TEST: Free draw', 'valid_entry' => true, 'clearance_tier' => 'Bronze', 'scratch_url' => $front.'/breach'],
            Omnisend::CREDIT_ADDED => ['amount' => 2.0, 'credit_type' => 'promo', 'expires_at' => now()->addDays(28)->toIso8601String(), 'reason' => 'TEST: Instant win', 'wallet_credit_balance' => 2.0, 'credit_needs_paid_ticket' => true],
            Omnisend::CREDIT_EXPIRING => ['amount_expiring' => 2.0, 'expires_at' => now()->addDays(2)->toIso8601String(), 'credit_type' => 'promo', 'wallet_credit_balance' => 2.0, 'credit_needs_paid_ticket' => true, 'spend_url' => $front.'/competitions'],
            Omnisend::CHECKOUT_STARTED => ['order_reference' => 'CTV-TEST', 'order_url' => $front.'/basket', 'basket_url' => $front.'/basket', 'total_paid' => 5.69, 'tickets' => 3, 'currency' => 'GBP', 'items' => []],
            Omnisend::CHECKOUT_ABANDONED => ['order_reference' => 'CTV-TEST', 'order_url' => $front.'/basket', 'basket_url' => $front.'/basket', 'total_paid' => 5.69, 'tickets' => 3, 'currency' => 'GBP', 'items' => []],
            Omnisend::ORDER_PAID => ['order_reference' => 'CTV-TEST', 'order_url' => $front.'/account/entries', 'total_paid' => 5.69, 'tickets' => 3, 'currency' => 'GBP', 'items' => [], 'ticket_codes' => [$code], 'scratch_url' => $front.'/breach'],
            Omnisend::INSTANT_WIN => $win('£2 site credit', 'credit', 200) + ['credit_type' => 'promo', 'credit_expires_at' => now()->addDays(7)->toIso8601String()],
            Omnisend::MAIN_DRAW_WIN => $win('TEST: Gaming PC', 'physical', null) + ['winning_ticket_number' => 1, 'results_url' => $front.'/results'],
            Omnisend::TIER_UNLOCKED => ['new_tier' => 'Silver', 'previous_tier' => 'Bronze', 'points' => 500, 'bonus_credit' => 2.0, 'perks' => []],
            Omnisend::DROP_CLOSING => ['hours_left' => 24, 'competition' => 'TEST: Vault Drop', 'url' => $front.'/competitions', 'closes_at' => now()->addDay()->toIso8601String(), 'price' => 3.49, 'percent_sold' => 80],
        ];
        $omnisend->syncContact($u);
        foreach ($events as $name => $props) $omnisend->event($u, $name, $props + ['test' => true], force: true);
        [$sent, $failed] = $omnisend->flush(50);
        $this->info("Sent {$sent}, failed {$failed} for {$u->email}.");
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
