<?php

namespace App\Services;

use App\Models\Competition;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\OrderConfirmed;
use App\Services\Payments\PaymentGateway;
use App\Support\Mail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RaffleLabs\Verity\Facades\Verity;

class CheckoutService
{
    public function __construct(
        private EntryService $entries,
        private WalletService $wallet,
        private TierService $tiers,
        private PaymentGateway $gateway,
    ) {}

    /**
     * Price a basket. $items: [{competition_id, quantity, skill_answer?}]
     * Returns lines, subtotal, discount, wallet use and card total.
     */
    public function quote(array $items, ?User $user, ?string $code = null, bool $useWallet = false): array
    {
        $lines = [];
        $subtotal = 0;
        // Merge duplicate drops so per-player caps can't be bypassed with repeated lines.
        $merged = [];
        foreach (array_values($items) as $item) {
            $id = (int) ($item['competition_id'] ?? 0);
            if (isset($merged[$id])) {
                $merged[$id]['quantity'] = (int) $merged[$id]['quantity'] + (int) ($item['quantity'] ?? 1);
                $merged[$id]['skill_answer'] = $merged[$id]['skill_answer'] ?? ($item['skill_answer'] ?? null);
            } else {
                $merged[$id] = $item + ['skill_answer' => null];
            }
        }
        $items = array_values($merged);
        foreach ($items as $i => $item) {
            $comp = Competition::query()->withCount('tickets')->find($item['competition_id'] ?? 0);
            if (! $comp || ! $comp->isPaid()) {
                throw ValidationException::withMessages(["items.$i" => 'That drop is not available.']);
            }
            $qty = min(500, max(1, (int) ($item['quantity'] ?? 1)));
            $line = $comp->priceFor($qty);
            $full = $qty * $comp->price_pence;
            $lines[] = [
                'competition' => $comp,
                'quantity' => $qty,
                'line_pence' => $line,
                'saving_pence' => max(0, $full - $line),
                'skill_answer' => isset($item['skill_answer']) && $item['skill_answer'] !== '' ? (int) $item['skill_answer'] : null,
                'block' => $comp->entryBlockReason($user),
                'available' => $comp->max_tickets === null ? null : max(0, $comp->max_tickets - $comp->tickets_count - $this->reserved($comp)),
            ];
            $subtotal += $line;
        }

        $discount = 0;
        $discountCode = null;
        if ($code) {
            $discountCode = DiscountCode::query()->where('code', strtoupper(trim($code)))->first();
            if (! $discountCode || ! $discountCode->isUsable($subtotal)) {
                throw ValidationException::withMessages(['discount_code' => 'That discount code is not valid.']);
            }
            $discount = $discountCode->discountFor($subtotal);
        }

        $afterDiscount = $subtotal - $discount;
        // Site credit must be paired with a paid (card) purchase: it can cover everything except the price of
        // one ticket (the cheapest single entry in the basket), so there are no credit-only orders.
        $minCash = $lines ? min(array_map(fn ($l) => (int) $l['competition']->price_pence, $lines)) : 0;
        $minCash = max(1, min($minCash, $afterDiscount));
        $walletUse = 0;
        if ($useWallet && $user && $user->wallet_pence > 0) {
            $walletUse = max(0, min($user->wallet_pence, $afterDiscount - $minCash));
        }

        return [
            'lines' => $lines,
            'subtotal_pence' => $subtotal,
            'discount_pence' => $discount,
            'discount_code' => $discountCode,
            'wallet_pence' => $walletUse,
            'total_pence' => $afterDiscount - $walletUse,
            ...$this->cardRoute($lines, $user, $afterDiscount - $walletUse),
            // The least that must be paid by card when site credit is used (one ticket).
            'min_cash_with_credit_pence' => $minCash,
            'wallet_capped' => $useWallet && $user && $user->wallet_pence > $walletUse,
        ];
    }

    /** Create the order and start payment. Returns [order, redirect_url|null]. */
    /**
     * Which card page the order goes to. Safe (instant-win) drops are debit card only. Everything else accepts
     * credit cards until the player's credit card payments this month would pass the monthly cap; after that it
     * is debit only too.
     */
    public function cardRoute(array $lines, ?User $user, int $cardPence): array
    {
        if (collect($lines)->contains(fn ($l) => $l['competition']->type === 'safe')) {
            return ['card_route' => 'debit', 'card_reason' => 'safe'];
        }
        $cap = (int) Setting::get('credit_card_monthly_cap_pence', 25000);
        $used = $user ? $user->creditCardSpendThisMonthPence() : 0;
        if ($used + $cardPence > $cap) {
            return ['card_route' => 'debit', 'card_reason' => 'credit_cap', 'credit_cap_pence' => $cap, 'credit_left_pence' => max(0, $cap - $used)];
        }
        return ['card_route' => 'any', 'card_reason' => null, 'credit_cap_pence' => $cap, 'credit_left_pence' => max(0, $cap - $used)];
    }

    public function checkout(User $user, array $items, ?string $code, bool $useWallet, bool $agreed, array $attribution = []): array
    {
        if (Setting::get('maintenance_mode')) {
            throw ValidationException::withMessages(['payment' => 'Checkout is closed while we make some upgrades. Please try again shortly.']);
        }
        if (! $agreed) {
            throw ValidationException::withMessages(['agree' => 'Please confirm you are 18+, live in Great Britain and accept the terms.']);
        }
        if ($reason = $user->isBlockedFromPlay()) {
            throw ValidationException::withMessages(['account' => $reason]);
        }
        if (empty($items)) {
            throw ValidationException::withMessages(['items' => 'Your basket is empty.']);
        }

        // Everything from the availability check to the order insert runs under a row lock on each
        // competition, so parallel checkouts can't both claim the last tickets (holds count as sold).
        $order = DB::transaction(function () use ($user, $items, $code, $useWallet, $attribution) {
            $ids = collect($items)->pluck('competition_id')->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values();
            Competition::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            // Lock and re-read the player so caps, spend limits and credit use their latest values.
            $user->setRawAttributes(User::query()->lockForUpdate()->findOrFail($user->id)->getAttributes(), true);

            $q = $this->quote($items, $user, $code, $useWallet);

            foreach ($q['lines'] as $i => $l) {
                $c = $l['competition'];
                if ($l['block']) {
                    throw ValidationException::withMessages(["items.$i" => $this->blockMessage($l['block'], $c, $user)]);
                }
                if ($l['skill_answer'] === null) {
                    throw ValidationException::withMessages(["items.$i.skill_answer" => "Answer the skill question for {$c->title}."]);
                }
                if ($l['available'] !== null && $l['quantity'] > $l['available']) {
                    throw ValidationException::withMessages(["items.$i" => $l['available'] > 0 ? "Only {$l['available']} tickets left for {$c->title}." : "{$c->title} is sold out."]);
                }
                if ($c->max_per_user) {
                    $owned = $c->tickets()->where('user_id', $user->id)->count() + $this->reserved($c, $user);
                    if ($owned + $l['quantity'] > $c->max_per_user) {
                        throw ValidationException::withMessages(["items.$i" => "Max {$c->max_per_user} entries per player on {$c->title}."]);
                    }
                }
            }

            // Limited-use codes: count unpaid orders still holding the code so the limit can't be overshot.
            if ($q['discount_code'] && $q['discount_code']->max_uses !== null) {
                $dc = DiscountCode::query()->lockForUpdate()->find($q['discount_code']->id);
                $holding = Order::query()->where('discount_code_id', $dc->id)->where('status', 'pending')
                    ->where('created_at', '>=', now()->subMinutes((int) Setting::get('basket_hold_minutes')))->count();
                if ($dc->used + $holding >= $dc->max_uses) {
                    throw ValidationException::withMessages(['discount_code' => 'That discount code has been fully used.']);
                }
            }

            if ($q['wallet_pence'] > 0 && $q['total_pence'] < 1) {
                // Belt and braces: quote() never lets credit cover the whole order.
                throw ValidationException::withMessages(['use_wallet' => 'Site credit has to be used with a card payment for at least one ticket.']);
            }

            if ($q['total_pence'] > 0 && $q['card_route'] === 'debit' && $this->gateway->name() === 'cashflows' && ! config('services.cashflows.debit_configuration_id')) {
                // Never fall back to the any-card page when debit-only is required.
                report(new \RuntimeException('CASHFLOWS_DEBIT_CONFIGURATION_ID is not set; a debit-only order was refused.'));
                throw ValidationException::withMessages(['payment' => 'Debit card payments are unavailable right now, so this order can\'t be taken. Please try again later.']);
            }

            $user->applyPendingLimit();
            if ($user->monthly_limit_pence !== null && $user->spentThisMonthPence() + $q['subtotal_pence'] > $user->monthly_limit_pence) {
                throw ValidationException::withMessages(['limit' => 'This order would take you over your monthly spend limit.']);
            }

            // Credit is taken now (not after payment) so it can't be spent twice while the player is on the card page.
            $order = Order::create([
                'user_id' => $user->id,
                'reference' => 'CTV-'.strtoupper(Str::random(8)),
                'subtotal_pence' => $q['subtotal_pence'],
                'discount_pence' => $q['discount_pence'],
                'wallet_pence' => $q['wallet_pence'],
                'total_pence' => $q['total_pence'],
                'status' => 'pending',
                'gateway' => $q['total_pence'] > 0 ? $this->gateway->name() : 'wallet',
                'card_route' => $q['total_pence'] > 0 ? $q['card_route'] : null,
                'discount_code_id' => $q['discount_code']?->id,
                // Where this order came from: the tagged link on this visit, else the one they first signed up from.
                'source' => $attribution['source'] ?? $user->source,
                'campaign' => isset($attribution['source']) ? ($attribution['campaign'] ?? null) : $user->campaign,
            ]);
            if ($q['wallet_pence'] > 0) {
                try {
                    $this->wallet->adjust($user, -$q['wallet_pence'], 'purchase', 'Order '.$order->reference, $order);
                } catch (\RuntimeException) {
                    throw ValidationException::withMessages(['use_wallet' => 'Your wallet balance has changed. Please try again.']);
                }
            }
            foreach ($q['lines'] as $l) {
                $order->items()->create([
                    'competition_id' => $l['competition']->id,
                    'quantity' => $l['quantity'],
                    'line_pence' => $l['line_pence'],
                    'skill_answer' => $l['skill_answer'],
                    'skill_correct' => $l['skill_answer'] === $l['competition']->skill_answer,
                ]);
            }

            return $order;
        }, 3);

        if ($order->total_pence === 0) {
            $this->fulfil($order);

            return [$order->fresh(), null];
        }
        app(Omnisend::class)->event($user, Omnisend::CHECKOUT_STARTED, self::orderEventProps($order));

        try {
            $redirect = $this->gateway->start($order);
        } catch (\Throwable $e) {
            report($e);
            $this->cancel($order, 'failed');
            throw ValidationException::withMessages(['payment' => 'We couldn\'t reach the payment provider. No money has been taken, please try again.']);
        }

        return [$order->fresh(), $redirect];
    }

    /**
     * Mark an order paid and issue tickets. Safe to call more than once.
     * If payment lands after the order expired and the tickets or credit are no longer
     * available, the order becomes "refund_due" for the team to refund the card.
     */
    public function fulfil(Order $order, ?string $paymentRef = null): Order
    {
        $result = DB::transaction(function () use ($order, $paymentRef) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (in_array($order->status, ['paid', 'refund_due', 'refunded'], true)) {
                return $order;
            }

            $user = $order->user;
            $items = $order->items()->with('competition')->get();
            $late = $order->status !== 'pending'; // expired / cancelled / failed: reservations were released

            $fits = $items->every(function ($item) use ($order) {
                $c = Competition::query()->lockForUpdate()->find($item->competition_id);
                // Never add entries to a drop that has been drawn or unpublished, or from an order placed after it closed.
                if (in_array($c->status, ['drawn', 'draft'], true)) {
                    return false;
                }
                if ($c->closes_at && $order->created_at->gt($c->closes_at)) {
                    return false;
                }
                // Valid entries take engine ticket numbers (VerityBridge::capacity: the cap, or the instant-win range).
                if (! $item->skill_correct) {
                    return true;
                }
                // The engine has closed the drop (closing time passed, sold out or drawn live): no late entries.
                if ($c->verity_ref && Verity::competition($c->verity_ref)->status !== 'live') {
                    return false;
                }

                return $c->tickets()->where('is_valid', true)->count() + $item->quantity <= VerityBridge::capacity($c);
            });
            $walletOk = ! $late || $order->wallet_pence === 0 || $user->fresh()->wallet_pence >= $order->wallet_pence;

            if (! $fits || ! $walletOk) {
                $order->forceFill(['status' => 'refund_due', 'gateway_payment_ref' => $paymentRef ?? $order->gateway_payment_ref])->save();
                if (! $late && $order->wallet_pence > 0) {
                    $this->wallet->adjust($user, $order->wallet_pence, 'refund', 'Refund: order '.$order->reference, $order);
                }

                return $order;
            }

            if ($late && $order->wallet_pence > 0) {
                $this->wallet->adjust($user, -$order->wallet_pence, 'purchase', 'Order '.$order->reference, $order);
            }

            foreach ($items as $item) {
                // Wrong skill answers are still recorded, but those entries are invalid and
                // excluded from instant wins and the draw (Gambling Act 2005 s.14(3)).
                $this->entries->issue($item->competition, $user, $item->quantity, $order, $item->skill_correct);
            }

            if ($order->discount_code_id) {
                DiscountCode::query()->whereKey($order->discount_code_id)->increment('used');
            }

            $order->forceFill(['status' => 'paid', 'paid_at' => now(), 'gateway_payment_ref' => $paymentRef ?? $order->gateway_payment_ref])->save();
            // Points are earned on money actually spent (site credit doesn't earn points).
            $this->tiers->awardForSpend($user->fresh(), $order->subtotal_pence - $order->discount_pence - $order->wallet_pence);

            return $order;
        }, 3);

        if ($result->status === 'paid' && $result->wasChanged('status')) {
            Mail::safely(fn () => $result->user->notify(new OrderConfirmed($result)));
            app(Omnisend::class)->event($result->user, Omnisend::ORDER_PAID, self::orderEventProps($result, true));
        }

        return $result;
    }

    /** Cancel / fail / expire a pending order and give back any reserved credit. */
    public function cancel(Order $order, string $status = 'cancelled'): Order
    {
        return DB::transaction(function () use ($order, $status) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($order->status !== 'pending') {
                return $order;
            }
            $order->forceFill(['status' => $status])->save();
            // Timed out on the payment page: the abandoned-checkout flow picks this up.
            if ($status === 'expired') {
                app(Omnisend::class)->event($order->user, Omnisend::CHECKOUT_ABANDONED, self::orderEventProps($order));
            }
            if ($order->wallet_pence > 0) {
                $this->wallet->adjust($order->user, $order->wallet_pence, 'refund', 'Credit returned: order '.$order->reference.' '.$status, $order);
            }

            return $order;
        });
    }

    /** Order details for Omnisend flows (order confirmation, abandoned checkout). */
    public static function orderEventProps(Order $order, bool $withCodes = false): array
    {
        $front = rtrim(config('services.frontend_url'), '/');
        $order->loadMissing('items.competition');
        $props = [
            'order_reference' => $order->reference,
            'order_url' => $front.'/orders/'.$order->reference,
            'basket_url' => $front.'/competitions/'.($order->items->first()?->competition?->slug ?? ''),
            'subtotal' => $order->subtotal_pence / 100,
            'discount' => $order->discount_pence / 100,
            'credit_used' => $order->wallet_pence / 100,
            'total_paid' => $order->total_pence / 100,
            'currency' => 'GBP',
            'tickets' => (int) $order->items->sum('quantity'),
            'items' => $order->items->map(fn ($i) => ['title' => $i->competition->title, 'type' => $i->competition->type, 'quantity' => $i->quantity, 'price' => $i->line_pence / 100, 'url' => $front.'/competitions/'.$i->competition->slug, 'image_url' => str_starts_with((string) $i->competition->image_url, 'http') ? $i->competition->image_url : $front.$i->competition->image_url])->values()->all(),
        ];
        if ($withCodes) {
            $props['ticket_codes'] = Ticket::query()->where('order_id', $order->id)->orderBy('id')->limit(100)->pluck('code')->all();
            $props['has_keycards'] = $order->items->contains(fn ($i) => $i->competition->type === 'safe');
            $props['scratch_url'] = $front.'/breach';
        }

        return $props;
    }

    /** Tickets held by other players' unpaid orders (inside the basket hold window). */
    public function reserved(Competition $c, ?User $only = null): int
    {
        $q = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('order_items.competition_id', $c->id)->where('orders.status', 'pending')
            ->where('orders.created_at', '>=', now()->subMinutes((int) Setting::get('basket_hold_minutes')));
        if ($only) {
            $q->where('orders.user_id', $only->id);
        }

        return (int) $q->sum('order_items.quantity');
    }

    public function blockMessage(string $reason, Competition $c, ?User $user): string
    {
        return match ($reason) {
            'gold_only' => "{$c->title} is a Gold-only drop.",
            'locked' => "{$c->title} opens for you ".$c->opensFor($user)?->diffForHumans().'.',
            'sold_out' => "{$c->title} is sold out.",
            default => "{$c->title} is closed.",
        };
    }
}
