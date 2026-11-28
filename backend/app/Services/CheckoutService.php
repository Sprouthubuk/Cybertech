<?php

namespace App\Services;

use App\Models\Competition;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Services\Payments\PaymentGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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
        foreach ($items as $i => $item) {
            $comp = Competition::query()->withCount('tickets')->find($item['competition_id'] ?? 0);
            if (! $comp || ! $comp->isPaid()) throw ValidationException::withMessages(["items.$i" => 'That drop is not available.']);
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $line = $comp->priceFor($qty);
            $full = $qty * $comp->price_pence;
            $lines[] = [
                'competition' => $comp,
                'quantity' => $qty,
                'line_pence' => $line,
                'saving_pence' => max(0, $full - $line),
                'skill_answer' => isset($item['skill_answer']) && $item['skill_answer'] !== '' ? (int) $item['skill_answer'] : null,
                'block' => $comp->entryBlockReason($user),
            ];
            $subtotal += $line;
        }

        $discount = 0;
        $discountCode = null;
        if ($code) {
            $discountCode = DiscountCode::query()->where('code', strtoupper(trim($code)))->first();
            if (! $discountCode || ! $discountCode->isUsable($subtotal)) throw ValidationException::withMessages(['discount_code' => 'That discount code is not valid.']);
            $discount = $discountCode->discountFor($subtotal);
        }

        $afterDiscount = $subtotal - $discount;
        $walletUse = 0;
        if ($useWallet && $user && $user->wallet_pence > 0) {
            $walletUse = min($user->wallet_pence, $afterDiscount);
        }

        return [
            'lines' => $lines,
            'subtotal_pence' => $subtotal,
            'discount_pence' => $discount,
            'discount_code' => $discountCode,
            'wallet_pence' => $walletUse,
            'total_pence' => $afterDiscount - $walletUse,
            'min_basket_with_credit_pence' => (int) Setting::get('min_basket_with_credit_pence'),
        ];
    }

    /** Create the order and start payment. Returns [order, redirect_url|null]. */
    public function checkout(User $user, array $items, ?string $code, bool $useWallet, bool $agreed): array
    {
        if (! $agreed) throw ValidationException::withMessages(['agree' => 'Please confirm you are 18+ and accept the terms.']);
        if ($reason = $user->isBlockedFromPlay()) throw ValidationException::withMessages(['account' => $reason]);
        if (empty($items)) throw ValidationException::withMessages(['items' => 'Your basket is empty.']);

        $q = $this->quote($items, $user, $code, $useWallet);

        foreach ($q['lines'] as $i => $l) {
            $c = $l['competition'];
            if ($l['block']) throw ValidationException::withMessages(["items.$i" => $this->blockMessage($l['block'], $c, $user)]);
            if ($l['skill_answer'] === null) throw ValidationException::withMessages(["items.$i.skill_answer" => "Answer the skill question for {$c->title}."]);
            if ($c->max_per_user) {
                $owned = $c->tickets()->where('user_id', $user->id)->count();
                if ($owned + $l['quantity'] > $c->max_per_user) throw ValidationException::withMessages(["items.$i" => "Max {$c->max_per_user} entries per player on {$c->title}."]);
            }
        }

        if ($q['wallet_pence'] > 0 && $q['subtotal_pence'] < $q['min_basket_with_credit_pence']) {
            throw ValidationException::withMessages(['use_wallet' => 'A minimum basket of £'.number_format($q['min_basket_with_credit_pence'] / 100, 2).' applies when paying with site credit.']);
        }

        if ($user->monthly_limit_pence !== null && $user->spentThisMonthPence() + $q['subtotal_pence'] > $user->monthly_limit_pence) {
            throw ValidationException::withMessages(['limit' => 'This order would take you over your monthly spend limit.']);
        }

        $order = DB::transaction(function () use ($user, $q) {
            $order = Order::create([
                'user_id' => $user->id,
                'reference' => 'CTV-'.strtoupper(Str::random(8)),
                'subtotal_pence' => $q['subtotal_pence'],
                'discount_pence' => $q['discount_pence'],
                'wallet_pence' => $q['wallet_pence'],
                'total_pence' => $q['total_pence'],
                'status' => 'pending',
                'gateway' => $q['total_pence'] > 0 ? $this->gateway->name() : 'wallet',
                'discount_code_id' => $q['discount_code']?->id,
            ]);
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
        });

        if ($order->total_pence === 0) {
            $this->fulfil($order);
            return [$order->fresh(), null];
        }

        $redirect = $this->gateway->start($order);
        return [$order->fresh(), $redirect];
    }

    /** Mark an order paid and issue tickets. Safe to call more than once. */
    public function fulfil(Order $order, ?string $paymentRef = null): Order
    {
        return DB::transaction(function () use ($order, $paymentRef) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($order->status === 'paid') return $order;

            $user = $order->user;
            if ($order->wallet_pence > 0) {
                $this->wallet->adjust($user, -$order->wallet_pence, 'purchase', 'Order '.$order->reference, $order);
            }

            foreach ($order->items()->with('competition')->get() as $item) {
                // Wrong skill answers are still recorded, but those entries are invalid and
                // excluded from instant wins and the draw (Gambling Act 2005 s.14(3)).
                $this->entries->issue($item->competition, $user, $item->quantity, $order, $item->skill_correct);
            }

            if ($order->discount_code_id) {
                \App\Models\DiscountCode::query()->whereKey($order->discount_code_id)->increment('used');
            }

            $order->forceFill(['status' => 'paid', 'paid_at' => now(), 'gateway_payment_ref' => $paymentRef ?? $order->gateway_payment_ref])->save();
            $this->tiers->awardForSpend($user->fresh(), $order->subtotal_pence - $order->discount_pence);

            return $order;
        });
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
