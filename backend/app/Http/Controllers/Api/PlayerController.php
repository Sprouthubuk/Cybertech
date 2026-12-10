<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Competition;
use App\Models\Order;
use App\Models\PrizeClaim;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\CheckoutService;
use App\Services\EntryService;
use App\Services\Omnisend;
use App\Services\Payments\PaymentGateway;
use App\Services\TierService;
use App\Support\Present;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class PlayerController extends Controller
{
    public function overview(Request $r)
    {
        $u = $r->user();
        $active = Ticket::query()->where('user_id', $u->id)->with('competition')
            ->whereHas('competition', fn ($q) => $q->where('status', 'live'))
            ->get()->groupBy('competition_id')
            ->map(fn ($g) => ['competition' => Present::competition($g->first()->competition->loadCount('tickets'), $u), 'tickets' => $g->count()])->values();

        return [
            'user' => Present::user($u),
            'active_drops' => $active,
            'unrevealed' => Ticket::query()->where('user_id', $u->id)->whereNull('revealed_at')->where('is_valid', true)
                ->whereHas('competition', fn ($q) => $q->whereIn('type', ['safe', 'free']))->count(),
            'wins' => PrizeClaim::query()->where('user_id', $u->id)->count(),
            'recent_activity' => $u->walletTransactions()->latest()->limit(5)->get(['amount_pence', 'type', 'description', 'created_at']),
        ];
    }

    public function tickets(Request $r)
    {
        $q = Ticket::query()->where('user_id', $r->user()->id)->with(['competition', 'instantWin'])->latest();
        if ($s = $r->query('search')) {
            $q->where('code', 'like', '%'.strtoupper($s).'%');
        }
        if ($c = $r->query('competition')) {
            $q->whereHas('competition', fn ($x) => $x->where('slug', $c));
        }

        return ['tickets' => $q->limit(500)->get()->map(fn ($t) => Present::ticket($t))];
    }

    public function wallet(Request $r)
    {
        $u = $r->user();
        $tx = $u->walletTransactions()->latest()->limit(100)->get();

        return [
            'balance_pence' => $u->wallet_pence,
            'won_pence' => (int) $u->walletTransactions()->whereIn('type', ['instant_win', 'photo_reward', 'tier_bonus'])->sum('amount_pence'),
            'spent_pence' => (int) -$u->walletTransactions()->where('type', 'purchase')->sum('amount_pence'),
            'transactions' => $tx->map(fn ($t) => ['amount_pence' => $t->amount_pence, 'balance_after_pence' => $t->balance_after_pence, 'type' => $t->type, 'description' => $t->description, 'credit_type' => $t->credit_type, 'expires_at' => $t->expires_at?->toIso8601String(), 'created_at' => $t->created_at->toIso8601String()]),
            // Credit that will expire, soonest first.
            'expiring' => WalletTransaction::query()->where('user_id', $u->id)->openLots()->whereNotNull('expires_at')->orderBy('expires_at')->get()
                ->map(fn ($l) => ['remaining_pence' => $l->remaining_pence, 'credit_type' => $l->credit_type, 'expires_at' => $l->expires_at->toIso8601String(), 'description' => $l->description]),
        ];
    }

    public function claims(Request $r)
    {
        return ['claims' => PrizeClaim::query()->where('user_id', $r->user()->id)->with(['ticket', 'competition', 'user'])->latest()->get()->map(fn ($c) => Present::claim($c))];
    }

    public function updateClaim(Request $r, PrizeClaim $claim)
    {
        abort_unless($claim->user_id === $r->user()->id, 404);
        if ($claim->status !== 'pending') {
            throw ValidationException::withMessages(['claim' => 'This prize has already been verified. Contact support to change delivery details.']);
        }
        $data = $r->validate([
            'delivery_address' => 'sometimes|array',
            'delivery_address.line1' => 'required_with:delivery_address|string|max:120',
            'delivery_address.line2' => 'nullable|string|max:120',
            'delivery_address.city' => 'required_with:delivery_address|string|max:80',
            'delivery_address.postcode' => 'required_with:delivery_address|string|max:12',
            'id_document' => 'sometimes|file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
        ]);
        if (isset($data['delivery_address'])) {
            $claim->delivery_address = $data['delivery_address'];
        }
        if ($r->hasFile('id_document')) {
            $claim->id_document_path = $r->file('id_document')->store('id-documents', 'local');
        }
        $claim->save();

        return ['claim' => Present::claim($claim->fresh(['ticket', 'competition', 'user']))];
    }

    public function uploadPhoto(Request $r, PrizeClaim $claim)
    {
        abort_unless($claim->user_id === $r->user()->id, 404);
        if ($claim->photo_status === 'approved') {
            throw ValidationException::withMessages(['photo' => 'You have already earned credit for this prize.']);
        }
        // Must decode as a real image (dimensions are read from the pixels), and is stored on the
        // private disk: photos are only ever streamed through the app, never served from the web root.
        $r->validate(['photo' => 'required|file|mimes:jpg,jpeg,png,webp|dimensions:min_width=100,min_height=100|max:10240']);
        $claim->forceFill(['photo_path' => $r->file('photo')->store('winner-photos', 'local'), 'photo_status' => 'pending'])->save();

        return ['claim' => Present::claim($claim->fresh(['ticket', 'competition', 'user']))];
    }

    public function updateProfile(Request $r)
    {
        $u = $r->user();
        $data = $r->validate([
            'first_name' => 'sometimes|string|max:60',
            'last_name' => 'sometimes|string|max:60',
            'email' => 'sometimes|email|unique:users,email,'.$u->id,
            'phone' => 'nullable|string|max:30',
            'discord_handle' => 'nullable|string|max:60',
            'marketing_opt_in' => 'sometimes|boolean',
            'sms_opt_in' => 'sometimes|boolean',
            'delivery_address' => 'nullable|array',
            'delivery_address.line1' => 'nullable|string|max:120',
            'delivery_address.line2' => 'nullable|string|max:120',
            'delivery_address.city' => 'nullable|string|max:80',
            'delivery_address.postcode' => 'nullable|string|max:12',
            'current_password' => 'nullable|string',
        ]);
        // Logins match lower-case emails, and changing the sign-in email needs the current password.
        if (isset($data['email'])) {
            $data['email'] = strtolower($data['email']);
            if ($data['email'] !== $u->email && ! Hash::check((string) ($data['current_password'] ?? ''), $u->password)) {
                throw ValidationException::withMessages(['current_password' => 'Enter your current password to change your email.']);
            }
        }
        unset($data['current_password']);
        if (($data['sms_opt_in'] ?? false) && ! Omnisend::phone($data['phone'] ?? $u->phone)) {
            throw ValidationException::withMessages(['phone' => 'Add a valid mobile number to get SMS alerts.']);
        }
        // A consent change (on or off) is timestamped so Omnisend keeps the newest choice.
        foreach (['marketing_opt_in' => 'email_consent_at', 'sms_opt_in' => 'sms_consent_at'] as $flag => $at) {
            if (array_key_exists($flag, $data) && (bool) $data[$flag] !== (bool) $u->{$flag}) {
                $u->{$at} = now();
            }
        }
        $u->fill($data);
        if (isset($data['first_name']) || isset($data['last_name'])) {
            $u->name = trim(($u->first_name ?? '').' '.($u->last_name ?? ''));
        }
        $u->save();
        app(Omnisend::class)->syncContact($u);

        return ['user' => Present::user($u)];
    }

    public function updatePassword(Request $r)
    {
        $data = $r->validate(['current_password' => 'required', 'password' => 'required|string|min:8|confirmed']);
        if (! Hash::check($data['current_password'], $r->user()->password)) {
            throw ValidationException::withMessages(['current_password' => 'Current password is incorrect.']);
        }
        $r->user()->update(['password' => $data['password']]);
        // Sign out every other device that was using the old password.
        $current = $r->user()->currentAccessToken()?->id;
        $r->user()->tokens()->when($current, fn ($q) => $q->where('id', '!=', $current))->delete();

        return ['ok' => true];
    }

    /** Responsible play: a lower limit applies at once; raising or removing one waits 24 hours. */
    public function playLimits(Request $r)
    {
        $u = $r->user();
        $data = $r->validate([
            'monthly_limit_pence' => 'nullable|integer|min:0|max:100000000',
            'remove_limit' => 'sometimes|boolean',
            'cancel_pending_limit' => 'sometimes|boolean',
            'cooling_off_hours' => 'nullable|integer|in:24,72,168,720',
            'self_exclude_months' => 'nullable|integer|in:6,12,60',
        ]);
        $u->applyPendingLimit();
        if ($r->boolean('cancel_pending_limit')) {
            $u->pending_limit_pence = null;
            $u->pending_limit_at = null;
        } elseif ($r->boolean('remove_limit') || array_key_exists('monthly_limit_pence', $data)) {
            $new = $r->boolean('remove_limit') ? null : $data['monthly_limit_pence'];
            $current = $u->monthly_limit_pence;
            $isLower = $current === null ? $new !== null : ($new !== null && $new <= $current);
            if ($isLower) {
                // Tighter (or first) limit: applies straight away and cancels any increase still waiting.
                $u->monthly_limit_pence = $new;
                $u->pending_limit_pence = null;
                $u->pending_limit_at = null;
            } elseif ($current !== null) {
                // Raising or removing: waits 24 hours, and the old limit keeps applying until then.
                $u->pending_limit_pence = $new;
                $u->pending_limit_at = now()->addHours(\App\Models\User::LIMIT_INCREASE_DELAY_HOURS);
            }
        }
        if (! empty($data['cooling_off_hours'])) {
            $u->cooling_off_until = now()->addHours($data['cooling_off_hours']);
        }
        if (! empty($data['self_exclude_months'])) {
            $u->self_excluded_until = now()->addMonths($data['self_exclude_months']);
        }
        $u->save();
        app(Omnisend::class)->syncContact($u); // marks the player as suppressed from marketing

        return ['user' => Present::user($u)];
    }

    /**
     * The player closes their own account (terms 3.5 and 13.5). Entries already made stay in their draws; site credit
     * is lost; marketing stops; they're signed out everywhere and can't sign back in. Staff accounts can't do this.
     */
    public function closeAccount(Request $r)
    {
        $u = $r->user();
        $r->validate(['password' => 'required|string', 'confirm' => 'required|in:CLOSE'], ['confirm.in' => 'Type CLOSE to confirm.']);
        if (! \Illuminate\Support\Facades\Hash::check($r->input('password'), $u->password)) {
            throw ValidationException::withMessages(['password' => 'That password isn\'t right.']);
        }
        if ($u->is_admin) {
            throw ValidationException::withMessages(['password' => 'Staff accounts are removed by an owner from Staff & roles.']);
        }
        $u->forceFill([
            'closed_at' => now(),
            'marketing_opt_in' => false, 'sms_opt_in' => false,
            'email_consent_at' => now(), 'sms_consent_at' => now(),
        ])->save();
        app(Omnisend::class)->syncContact($u);
        $u->tokens()->delete();

        return ['ok' => true];
    }

    public function checkout(Request $r, CheckoutService $checkout)
    {
        $data = $r->validate([
            'items' => 'required|array|min:1|max:50',
            'items.*.competition_id' => 'required|integer',
            'items.*.quantity' => 'required|integer|min:1|max:500',
            'items.*.skill_answer' => 'nullable|integer|min:0|max:9',
            'discount_code' => 'nullable|string',
            'use_wallet' => 'boolean',
            'agree' => 'boolean',
            'allocate_now' => 'accepted',
        ], ['allocate_now.accepted' => 'Please confirm you want your tickets allocated straight away.']);
        [$order, $redirect] = $checkout->checkout($r->user(), $data['items'], $data['discount_code'] ?? null, (bool) ($data['use_wallet'] ?? false), (bool) ($data['agree'] ?? false), \App\Support\Attribution::from($r));

        return ['order' => $this->order($order), 'redirect_url' => $redirect];
    }

    /** Called when the player returns from the hosted payment page. */
    public function confirmPayment(Request $r, string $reference, CheckoutService $checkout, PaymentGateway $gateway)
    {
        $order = Order::query()->where('reference', $reference)->where('user_id', $r->user()->id)->firstOrFail();
        // Unpaid orders (including ones whose hold expired or was cancelled) are re-checked with the gateway:
        // a card payment that lands late must still be recorded, as entries or as refund_due.
        if (in_array($order->status, Order::AWAITING_PAYMENT, true)) {
            if ($ref = $gateway->confirm($order, $r->only(['status', 'paymentjobref', 'paymentref']))) {
                $order = $checkout->fulfil($order, $ref);
            } elseif ($order->status === 'pending' && in_array($r->input('status'), ['failed', 'cancelled'], true)) {
                // The return URL is only a hint; double-check nothing was taken before releasing the order.
                $order = $checkout->cancel($order, $r->input('status') === 'failed' ? 'failed' : 'cancelled');
            }
        }

        return ['order' => $this->order($order->fresh())];
    }

    public function showOrder(Request $r, string $reference)
    {
        $order = Order::query()->where('reference', $reference)->where('user_id', $r->user()->id)->firstOrFail();

        return ['order' => $this->order($order)];
    }

    private function order(Order $o): array
    {
        $o->loadMissing(['items.competition', 'tickets.competition', 'tickets.instantWin']);

        return [
            'reference' => $o->reference,
            'status' => $o->status,
            'subtotal_pence' => $o->subtotal_pence,
            'discount_pence' => $o->discount_pence,
            'wallet_pence' => $o->wallet_pence,
            'total_pence' => $o->total_pence,
            'paid_at' => $o->paid_at?->toIso8601String(),
            'items' => $o->items->map(fn ($i) => ['title' => $i->competition->title, 'type' => $i->competition->type, 'slug' => $i->competition->slug, 'quantity' => $i->quantity, 'line_pence' => $i->line_pence, 'skill_correct' => $i->skill_correct]),
            'tickets' => $o->tickets->map(fn ($t) => Present::ticket($t)),
        ];
    }

    /** Scratch the Security Keycard: reveals whether a ticket holds an instant win. */
    public function reveal(Request $r, string $code)
    {
        $t = Ticket::query()->where('code', $code)->where('user_id', $r->user()->id)->with(['competition', 'instantWin'])->firstOrFail();
        if (! $t->revealed_at) {
            $t->forceFill(['revealed_at' => now()])->save();
            // Announce instant wins once the keycard is scratched (so emails never spoil the reveal).
            if ($w = $t->instantWin) {
                $lot = $w->prize_type === 'credit' ? WalletTransaction::query()->where('source_type', Ticket::class)->where('source_id', $t->id)->where('amount_pence', '>', 0)->first() : null;
                app(Omnisend::class)->event($r->user(), Omnisend::INSTANT_WIN, Omnisend::winProps($w->prize_name, $w->prize_type, $w->value_pence, $t->code, $t->competition) + [
                    'credit_type' => $lot?->credit_type, 'credit_expires_at' => $lot?->expires_at?->toIso8601String(),
                    'wallet_credit_balance' => $r->user()->fresh()->wallet_pence / 100,
                ]);
            }
        }

        return ['ticket' => Present::ticket($t->fresh(['competition', 'instantWin'])), 'next' => Ticket::query()->where('user_id', $r->user()->id)->whereNull('revealed_at')->where('is_valid', true)->where('competition_id', $t->competition_id)->value('code')];
    }

    public function freeEntry(Request $r, EntryService $entries)
    {
        $data = $r->validate(['competition_id' => 'required|integer', 'skill_answer' => 'required|integer', 'agree' => 'accepted'], ['agree.accepted' => 'Please confirm you are 18+, live in Great Britain and accept the terms.', 'skill_answer.required' => 'Answer the skill question to claim your ticket.']);
        $u = $r->user();
        if ($reason = $u->isBlockedFromPlay()) {
            throw ValidationException::withMessages(['account' => $reason]);
        }
        $c = Competition::query()->withCount('tickets')->where('type', 'free')->findOrFail($data['competition_id']);
        if ($c->entryBlockReason($u)) {
            throw ValidationException::withMessages(['competition_id' => 'This free draw is closed.']);
        }
        $ticket = DB::transaction(function () use ($u, $c, $entries, $data) {
            User::query()->lockForUpdate()->find($u->id); // one claim at a time per player
            if ($c->tickets()->where('user_id', $u->id)->exists()) {
                throw ValidationException::withMessages(['competition_id' => 'You have already claimed your free ticket.']);
            }
            try {
                return $entries->issue($c, $u, 1, null, (int) $data['skill_answer'] === $c->skill_answer)->first();
            } catch (\RuntimeException $e) {
                throw ValidationException::withMessages(['competition_id' => $e->getMessage()]);
            }
        });
        app(Omnisend::class)->event($u, Omnisend::FREE_TICKET, [
            'access_code' => $ticket->code, 'ticket_number' => $ticket->number, 'competition' => $c->title,
            'valid_entry' => (bool) $ticket->is_valid, 'clearance_tier' => TierService::progress($u)['tier_name'],
            'draw_at' => $c->draw_at?->toIso8601String() ?? $c->closes_at?->toIso8601String(),
            'scratch_url' => rtrim(config('services.frontend_url'), '/').'/breach?code='.$ticket->code,
        ]);

        return response()->json(['ticket' => Present::ticket($ticket->load(['competition', 'instantWin']))], 201);
    }
}
