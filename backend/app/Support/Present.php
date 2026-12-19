<?php

namespace App\Support;

use App\Models\Competition;
use App\Models\PrizeClaim;
use App\Models\Ticket;
use App\Models\User;
use App\Services\TierService;
use App\Services\VerityBridge;

/** Turns models into the JSON shapes the Astro front end expects. */
class Present
{
    public static function competition(Competition $c, ?User $user = null, bool $full = false): array
    {
        $sold = $c->tickets_count ?? $c->tickets()->count();
        $opensFor = $c->opensFor($user);
        $out = [
            'id' => $c->id,
            'type' => $c->type,
            'category' => $c->relationLoaded('category') && $c->category ? ['name' => $c->category->name, 'slug' => $c->category->slug] : null,
            'category_id' => $c->category_id,
            'slug' => $c->slug,
            'title' => $c->title,
            'subtitle' => $c->subtitle,
            'prize_name' => $c->prize_name,
            'image_url' => $c->image_url,
            'price_pence' => $c->price_pence,
            'max_tickets' => $c->max_tickets,
            // The most entries the draw engine will take: the cap, or for an uncapped drop its instant-win range.
            'entry_limit' => \App\Services\VerityBridge::capacity($c),
            'sold' => $sold,
            'percent' => $c->max_tickets ? (int) floor($sold / $c->max_tickets * 100) : null,
            'bundles' => self::bundles($c),
            // A drawn drop reads as closed until its winner has been announced.
            'status' => $c->status === 'drawn' && $c->draw && ! $c->draw->isAnnounced() ? 'closed' : $c->status,
            'opens_at' => $c->opens_at?->toIso8601String(),
            'earliest_close_at' => $c->earliestCloseAt()?->toIso8601String(),
            'opens_for_you_at' => $opensFor?->toIso8601String(),
            'early_access_hours' => $c->early_access_hours,
            'gold_only' => $c->gold_only,
            'closes_at' => $c->closes_at?->toIso8601String(),
            'draw_at' => $c->draw_at?->toIso8601String(),
            'postal_cutoff_at' => $c->type === 'free' ? null : $c->postalCutoffAt()?->toIso8601String(),
            'postal_cutoff_custom_at' => null,
            'block' => $c->entryBlockReason($user),
            'featured' => $c->featured,
            'instant_wins_total' => $c->instant_wins_count ?? null,
            'instant_wins_left' => $c->instant_wins_left_count ?? null,
        ];
        if ($full) {
            $out += [
                'description' => $c->description,
                'gallery' => $c->gallery ?? [],
                'specs' => $c->specs ?? [],
                'max_per_user' => $c->max_per_user,
                'skill_question' => $c->skill_question,
                'skill_options' => $c->skill_options ?? [],
                // Terms 6.4: the correct answer is published once the drop has closed, never before.
                'skill_correct_answer' => in_array($c->status, ['closed', 'drawn'], true) || ($c->closes_at && $c->closes_at->isPast())
                    ? (($c->skill_options ?? [])[$c->skill_answer] ?? null) : null,
                'cash_alternative_pence' => $c->cash_alternative_pence,
                'draw_method' => $c->draw_method,
                'stream_url' => $c->stream_url,
                'instant_wins' => $c->instantWins()->with('ticket.user:id,username,name')->get()->map(fn ($w) => [
                    'prize_name' => $w->prize_name,
                    'prize_type' => $w->prize_type,
                    'value_pence' => $w->value_pence,
                    'image_url' => $w->image_url,
                    'won' => (bool) $w->ticket_id,
                    'winner' => $w->ticket ? self::handle($w->ticket->user) : null,
                    'code' => $w->ticket?->code,
                ])->values(),
                'my_tickets' => $user ? $c->tickets()->where('user_id', $user->id)->count() : 0,
                'draw' => $c->draw ? self::draw($c->draw) : null,
            ];
        }

        return $out;
    }

    public static function bundles(Competition $c): array
    {
        $list = collect($c->bundles ?? [])->sortBy('qty')->values();
        if (! $list->contains(fn ($b) => (int) $b['qty'] === 1)) {
            $list->prepend(['qty' => 1, 'price_pence' => $c->price_pence]);
        }

        return $list->map(function ($b) use ($c) {
            $full = $b['qty'] * $c->price_pence;

            return [
                'qty' => (int) $b['qty'],
                'price_pence' => (int) $b['price_pence'],
                'save_percent' => $full > 0 ? (int) round(($full - $b['price_pence']) / $full * 100) : 0,
            ];
        })->values()->all();
    }

    public static function handle(?User $u): ?string
    {
        if (! $u) {
            return null;
        }

        return $u->username ?: (explode(' ', $u->name)[0].' '.mb_substr(explode(' ', $u->name)[1] ?? '', 0, 1));
    }

    /** A draw as the public sees it: nothing of the result until the winner has been announced. $staff sees it all. */
    public static function draw($d, bool $staff = false): array
    {
        $shown = $d->drawn_at && ($staff || $d->isAnnounced());

        return [
            'competition_id' => $d->competition_id,
            'seed_hash' => $d->seed_hash,
            'seed' => $shown ? $d->seed : null,
            'entries' => $d->entries_count,
            'drawn_at' => $shown ? $d->drawn_at->toIso8601String() : null,
            'winning_code' => $shown ? $d->winningTicket?->code : null,
            'winning_number' => $shown ? $d->winningTicket?->number : null,
            'winner' => $shown ? self::handle($d->winningTicket?->user) : null,
            'replay_url' => $d->replay_url,
            // RaffleLabs Verity: the drop's reference, its drand round and the public verification page.
            'verity_ref' => $d->competition?->verity_ref,
            'beacon_round' => $d->beacon_round,
            'verify_url' => VerityBridge::verifyUrl($d->competition?->verity_ref),
        ];
    }

    public static function ticket(Ticket $t): array
    {
        $w = $t->instantWin;

        return [
            'code' => $t->code,
            'number' => $t->number,
            'competition' => ['id' => $t->competition->id, 'title' => $t->competition->title, 'slug' => $t->competition->slug, 'type' => $t->competition->type, 'image_url' => $t->competition->image_url, 'status' => $t->competition->status, 'draw_at' => $t->competition->draw_at?->toIso8601String()],
            'is_valid' => $t->is_valid,
            'revealed' => (bool) $t->revealed_at,
            // The instant-win result is only shown once the keycard has been scratched.
            'instant_win' => $t->revealed_at && $w ? ['prize_name' => $w->prize_name, 'prize_type' => $w->prize_type, 'value_pence' => $w->value_pence, 'image_url' => $w->image_url] : null,
            'created_at' => $t->created_at->toIso8601String(),
        ];
    }

    public static function claim(PrizeClaim $c): array
    {
        return [
            'id' => $c->id,
            'prize_name' => $c->prize_name,
            'image_url' => $c->image_url,
            'source' => $c->source,
            'status' => $c->status,
            'code' => $c->ticket?->code,
            'competition' => $c->competition?->title,
            'delivery_address' => $c->delivery_address,
            'has_id_document' => (bool) $c->id_document_path,
            'tracking_ref' => $c->tracking_ref,
            'photo_status' => $c->photo_status,
            // Served through Astro's /media proxy so the API never needs a public domain.
            'photo_url' => $c->photo_path ? '/media/'.$c->photo_path : null,
            'photo_featured' => $c->photo_featured,
            'winner' => self::handle($c->user),
            'created_at' => $c->created_at->toIso8601String(),
        ];
    }

    public static function user(User $u): array
    {
        $u->applyPendingLimit();
        return [
            'id' => $u->id,
            'name' => $u->name,
            'first_name' => $u->first_name,
            'last_name' => $u->last_name,
            'username' => $u->username,
            'email' => $u->email,
            'phone' => $u->phone,
            'date_of_birth' => $u->date_of_birth?->format('d/m/Y'),
            'is_admin' => $u->is_admin,
            'admin_role' => \App\Support\AdminPermissions::role($u),
            'two_factor_enabled' => \App\Support\TwoFactor::enabled($u),
            'permissions' => \App\Support\AdminPermissions::abilities($u),
            'marketing_opt_in' => $u->marketing_opt_in,
            'sms_opt_in' => (bool) $u->sms_opt_in,
            'wallet_pence' => $u->wallet_pence,
            'tier' => TierService::progress($u),
            'monthly_limit_pence' => $u->monthly_limit_pence,
            'pending_limit_pence' => $u->pending_limit_at ? $u->pending_limit_pence : null,
            'pending_limit_at' => $u->pending_limit_at?->toIso8601String(),
            'spent_this_month_pence' => $u->spentThisMonthPence(),
            'cooling_off_until' => $u->cooling_off_until?->toIso8601String(),
            'self_excluded_until' => $u->self_excluded_until?->toIso8601String(),
            'discord_handle' => $u->discord_handle,
            'delivery_address' => $u->delivery_address,
        ];
    }
}
