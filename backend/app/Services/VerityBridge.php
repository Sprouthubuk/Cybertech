<?php

namespace App\Services;

use App\Models\Competition;
use App\Models\Draw;
use App\Models\InstantWin;
use App\Models\PrizeClaim;
use App\Models\Ticket;
use App\Notifications\PrizeWon;
use App\Support\Mail;
use Illuminate\Support\Facades\DB;
use RaffleLabs\Verity\Engine\VerityException;
use RaffleLabs\Verity\Facades\Verity;
use RaffleLabs\Verity\Models\Competition as VerityCompetition;
use RaffleLabs\Verity\Models\Winner;
use RuntimeException;

/**
 * The one place the site talks to RaffleLabs Verity, the verifiable draw engine.
 *
 * Verity decides everything that affects who wins: ticket numbers, the instant-win table (fixed from a
 * committed seed when the drop is published), closing, the draw on a public drand round, and redraws.
 * The site keeps its own copies (tickets, instant_wins, draws) only to show pages, pay credit and send emails.
 */
class VerityBridge
{
    /** How many numbers an uncapped drop with instant wins spreads its prizes over, if not set. */
    public const DEFAULT_UNCAPPED_RANGE = 100000;

    public function ref(Competition $c): ?string
    {
        return $c->verity_ref;
    }

    public function engine(Competition $c): VerityCompetition
    {
        return Verity::competition($this->ensurePublished($c));
    }

    /** The number range the engine uses: the ticket cap, or the instant-win range for an uncapped drop. */
    public static function capacity(Competition $c): int
    {
        return (int) ($c->max_tickets ?? $c->instant_win_range ?? self::DEFAULT_UNCAPPED_RANGE);
    }

    /**
     * Publish a drop to Verity: from this moment its terms, its seed commitment and its instant-win table are
     * fixed and public. Safe to call again (returns the existing reference).
     */
    public function ensurePublished(Competition $c): string
    {
        if ($c->verity_ref) {
            return $c->verity_ref;
        }

        return DB::transaction(function () use ($c) {
            $c = Competition::query()->lockForUpdate()->findOrFail($c->id);
            if ($c->verity_ref) {
                return $c->verity_ref;
            }
            if (! $c->closes_at) {
                throw new RuntimeException('Set a closing time before this drop goes live: the draw is fixed to it.');
            }
            if ($c->closes_at->isPast()) {
                throw new RuntimeException('The closing time has passed. Set a future closing time before this drop goes live.');
            }

            // Unpublished instant-win rows, grouped into prizes (same name, type, value and picture).
            $groups = [];
            foreach (InstantWin::query()->where('competition_id', $c->id)->whereNull('verity_prize_key')->orderBy('id')->get() as $w) {
                $k = implode('|', [$w->prize_name, $w->prize_type, $w->value_pence, $w->image_url]);
                $groups[$k] ??= ['rows' => [], 'w' => $w];
                $groups[$k]['rows'][] = $w->id;
            }
            $instant = array_values(array_map(fn ($g) => [
                'name' => $g['w']->prize_name,
                'quantity' => count($g['rows']),
                'value_pence' => (int) $g['w']->value_pence,
                'meta' => ['type' => $g['w']->prize_type, 'image_url' => $g['w']->image_url],
            ], $groups));

            try {
                $v = Verity::publish(
                    array_filter([
                        'title' => $c->title,
                        'max_tickets' => self::capacity($c),
                        'ticket_price_pence' => (int) $c->price_pence,
                        'closes_at' => $c->closes_at->copy()->utc()->format('Y-m-d H:i:s'),
                        'max_per_person' => $c->max_per_user,
                        'meta' => ['site_id' => $c->id, 'slug' => $c->slug, 'type' => $c->type],
                    ], fn ($v) => $v !== null),
                    endPrizes: [['name' => $c->prize_name ?: $c->title, 'value_pence' => (int) ($c->cash_alternative_pence ?? 0)]],
                    instantPrizes: $instant,
                );
            } catch (VerityException $e) {
                throw new RuntimeException($e->getMessage(), 0, $e);
            }

            // Publisher keys instant prizes p1, p2 … in the order given.
            foreach (array_values($groups) as $i => $g) {
                InstantWin::query()->whereIn('id', $g['rows'])->update(['verity_prize_key' => 'p'.($i + 1)]);
            }
            $c->forceFill(['verity_ref' => $v->ref])->save();
            Draw::query()->updateOrCreate(['competition_id' => $c->id], ['seed_hash' => $v->commitment]);

            return $v->ref;
        });
    }

    /**
     * Instant wins added to a drop already on sale (spec §17): added to the engine's table without changing
     * any existing number. Rows must already exist in instant_wins with no prize key.
     */
    public function addInstantPrizes(Competition $c, string $by): void
    {
        if (! $c->verity_ref) {
            return; // published later with everything in it
        }
        $groups = [];
        foreach (InstantWin::query()->where('competition_id', $c->id)->whereNull('verity_prize_key')->orderBy('id')->get() as $w) {
            $k = implode('|', [$w->prize_name, $w->prize_type, $w->value_pence, $w->image_url]);
            $groups[$k] ??= ['rows' => [], 'w' => $w];
            $groups[$k]['rows'][] = $w->id;
        }
        if (! $groups) {
            return;
        }
        $groups = array_values($groups);
        try {
            $addition = Verity::addInstantPrizes($c->verity_ref, array_map(fn ($g) => [
                'name' => $g['w']->prize_name, 'quantity' => count($g['rows']), 'value_pence' => (int) $g['w']->value_pence,
                'meta' => ['type' => $g['w']->prize_type, 'image_url' => $g['w']->image_url],
            ], $groups), 'Instant wins added on '.now()->format('j M Y H:i'), $by);
        } catch (VerityException $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        }
        foreach ($addition->prizes as $i => $p) {
            InstantWin::query()->whereIn('id', $groups[$i]['rows'])->update(['verity_prize_key' => $p['key']]);
        }
    }

    /**
     * Enter a player (after payment is confirmed, inside the order's transaction). Returns one array per entry:
     * ['entry' => id, 'ticket' => number, 'prize' => ?['key','name','value_pence']]. Instant-win entries are
     * played straight away so their prize can be paid; the keycard on /breach then reveals that result.
     *
     * @return list<array{entry:int, ticket:int, prize:?array}>
     */
    public function enter(Competition $c, int $userId, int $qty, string $hostRef, string $source = 'paid', ?int $totalPence = null, ?\DateTimeInterface $orderedAt = null): array
    {
        $ref = $this->ensurePublished($c);
        // ordered_at: an order placed before the closing time still counts if its payment confirmation lands a
        // moment after it (as long as the engine hasn't closed the drop yet).
        $options = ['host_ref' => $hostRef, 'source' => $source]
            + ($totalPence !== null ? ['total_pence' => $totalPence] : [])
            + ($orderedAt !== null ? ['ordered_at' => $orderedAt] : []);
        try {
            $group = Verity::addEntries($ref, 'user:'.$userId, $qty, $options);
            $entries = $group->entries()->orderBy('id')->get(['id', 'number'])->keyBy('id');
            $played = [];
            if (Verity::competition($ref)->instant_table_hash) {
                do {
                    $r = Verity::playGroup($group);
                    foreach ($r['entries'] as $e) {
                        $played[$e['entry']] = $e['prize'];
                    }
                } while ($r['remaining'] > 0);
            }
        } catch (VerityException $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        }

        return $entries->map(fn ($e) => ['entry' => (int) $e->id, 'ticket' => (int) $e->number, 'prize' => $played[$e->id] ?? null])->values()->all();
    }

    /** Take a refunded order's entries out while the drop is still open. */
    public function withdraw(string $hostRef, string $reason): void
    {
        try {
            Verity::withdrawEntries($hostRef, $reason);
        } catch (VerityException $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        }
    }

    /**
     * "Close & draw now" for the live stream: closes the drop and commits the draw to the next drand round,
     * about a minute away. The winner is drawn as soon as that round is public (scheduler or the next poll).
     */
    public function liveDraw(Competition $c, string $reason): array
    {
        $ref = $this->ensurePublished($c);
        // Drawn by hand during the stream: the winner goes on screen as soon as the round is out.
        Draw::query()->where('competition_id', $c->id)->whereNull('drawn_at')->update(['reveal_on_draw' => true]);
        $v = Verity::competition($ref);
        try {
            if (in_array($v->status, ['live', 'scheduled'], true)) {
                Verity::liveDraw($ref, $reason);
            }
            $status = Verity::liveDrawStatus($ref);
        } catch (VerityException $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        }
        $this->sync($c);

        return $status;
    }

    public function status(Competition $c): ?array
    {
        if (! $c->verity_ref) {
            return null;
        }
        $s = Verity::liveDrawStatus($c->verity_ref);
        $this->sync($c);

        return $s;
    }

    /**
     * Copy the engine's state onto the site: closed/drawn status, the revealed seed, the drand round and the
     * main winner (opening their prize claim and emails once). Safe to call any number of times.
     */
    public function sync(Competition $c): void
    {
        if (! $c->verity_ref) {
            return;
        }
        $v = VerityCompetition::query()->where('ref', $c->verity_ref)->first();
        if (! $v) {
            return;
        }

        DB::transaction(function () use ($c, $v) {
            $c = Competition::query()->lockForUpdate()->findOrFail($c->id);
            $draw = Draw::query()->firstOrCreate(['competition_id' => $c->id], ['seed_hash' => $v->commitment]);

            if (in_array($v->status, ['closed', 'drawing'], true) && $c->status === 'live') {
                $c->forceFill(['status' => 'closed'])->save();
            }
            if (! in_array($v->status, ['drawn', 'finished', 'void'], true)) {
                if ($v->beacon_round && ! $draw->beacon_round) {
                    $draw->forceFill(['beacon_round' => $v->beacon_round])->save();
                }

                return;
            }
            if ($draw->drawn_at) {
                return;
            } // already copied

            $win = Winner::query()->with('entry')->where('competition_id', $v->id)->where('type', 'main')->orderBy('position')->first();
            $ticket = $win ? Ticket::query()->where('verity_entry_id', $win->entry_id)->first() : null;

            $draw->forceFill([
                'seed_hash' => $v->commitment,
                'seed' => $v->revealed_seed,
                'beacon_round' => $v->beacon_round,
                'entries_count' => (int) ($v->entries_count ?? 0),
                'winning_ticket_id' => $ticket?->id,
                'drawn_at' => $v->drawn_at ?? now(),
            ])->save();
            $c->forceFill(['status' => 'drawn'])->save();

            // The win is held until it has been revealed on the live draw (see reveal(), announce(), announceDue()).
            if (! $ticket) {
                $draw->forceFill(['revealed_at' => now(), 'announced_at' => now()])->save(); // no winner to hold back
            } elseif ($draw->reveal_on_draw) {
                $draw->forceFill(['revealed_at' => now(), 'announce_after' => now()->addSeconds(self::REVEAL_DELAY_SECONDS)])->save();
            } else {
                $from = $c->draw_at && $c->draw_at->gt($draw->drawn_at) ? $c->draw_at : $draw->drawn_at;
                $draw->forceFill(['announce_after' => $from->copy()->addHours(self::FALLBACK_HOURS)])->save();
            }
        });
    }

    /** After the reveal on the stream, the email, claim and site pages follow this much later (stream delay). */
    public const REVEAL_DELAY_SECONDS = 120;

    /** If nobody reveals a draw, it is announced this long after its scheduled draw time. */
    public const FALLBACK_HOURS = 3;

    /**
     * "Reveal winner" during the live draw: the stream screen shows the winner now; the email, the claim and the
     * site's pages follow shortly after (announceDue). Returns false when there is nothing sealed to reveal.
     */
    public function reveal(Competition $c): bool
    {
        return DB::transaction(function () use ($c) {
            $draw = Draw::query()->where('competition_id', $c->id)->lockForUpdate()->first();
            if (! $draw || ! $draw->drawn_at || $draw->redraw_round) {
                return false;
            }
            if ($draw->isAnnounced() || $draw->revealed_at) {
                return true;
            }
            $draw->forceFill(['revealed_at' => now(), 'announce_after' => now()->addSeconds(self::REVEAL_DELAY_SECONDS)])->save();

            return true;
        });
    }

    /**
     * Announce a drawn winner: open their claim, email them, tell Omnisend, and show the result on the site.
     * Happens once per winner however often it is called. Returns false when there is nothing drawn to announce.
     */
    public function announce(Competition $c): bool
    {
        return DB::transaction(function () use ($c) {
            $draw = Draw::query()->where('competition_id', $c->id)->lockForUpdate()->first();
            if (! $draw || ! $draw->drawn_at || $draw->redraw_round) {
                return false;
            }
            if ($draw->announced_at) {
                return true;
            }
            $draw->forceFill(['revealed_at' => $draw->revealed_at ?? now(), 'announced_at' => now()])->save();
            $ticket = $draw->winning_ticket_id && ! $draw->unawarded ? Ticket::query()->find($draw->winning_ticket_id) : null;
            if ($ticket) {
                $this->openMainClaim(Competition::query()->findOrFail($c->id), $ticket, (int) $draw->entries_count);
            }

            return true;
        });
    }

    /** Announce every draw whose hold has ended (scheduler, every minute). Returns how many were announced. */
    public function announceDue(): int
    {
        $n = 0;
        Draw::query()->whereNotNull('drawn_at')->whereNull('announced_at')->whereNull('redraw_round')
            ->whereNotNull('announce_after')->where('announce_after', '<=', now())->with('competition')->get()
            ->each(function (Draw $d) use (&$n) {
                if ($d->competition && $this->announce($d->competition)) {
                    $n++;
                }
            });

        return $n;
    }

    /** A redraw (protocol R2) picked a replacement winner: point the site's draw at them and open their claim. */
    public function recordRedraw(Winner $w): void
    {
        $c = Competition::query()->where('verity_ref', $w->competition->ref)->first();
        $ticket = Ticket::query()->where('verity_entry_id', $w->entry_id)->first();
        if (! $c || ! $ticket) {
            return;
        }
        DB::transaction(function () use ($c, $ticket, $w) {
            // The replacement winner is held like any other: revealed by an admin, or announced at the fallback time.
            Draw::query()->where('competition_id', $c->id)->update([
                'winning_ticket_id' => $ticket->id, 'redraw_round' => null, 'reveal_on_draw' => false,
                'revealed_at' => null, 'announced_at' => null, 'announce_after' => now()->addHours(self::FALLBACK_HOURS),
            ]);
        });
    }

    /**
     * Forfeit a main-draw winner (approved by a second admin). With $redraw, protocol R2: the forfeit commits to a
     * future drand round and the replacement is drawn from it (scheduler, about a minute later); without, or when
     * no redraw is possible, the prize is left unawarded. Returns whether a redraw was scheduled and its drand round.
     *
     * @return array{redraw: bool, round: ?int}
     */
    public function forfeitWinner(PrizeClaim $claim, bool $redraw, string $reason, string $by, string $approvedBy): array
    {
        $comp = $claim->competition;
        $ticket = $claim->ticket;
        if (! $comp?->verity_ref || ! $ticket?->verity_entry_id || $claim->source !== 'main') {
            throw new RuntimeException('Only a main-draw winner can be forfeited or redrawn.');
        }
        $vc = Verity::competition($comp->verity_ref);
        $winner = Winner::query()->where('competition_id', $vc->id)->where('type', 'main')->where('entry_id', $ticket->verity_entry_id)
            ->whereNotIn('status', ['forfeited'])->latest('id')->first();
        if (! $winner) throw new RuntimeException('This winner is not on record in the draw engine (already forfeited?).');

        try {
            $round = null;
            if ($redraw) {
                $r = Verity::redraw($winner, $reason, $by, $approvedBy);
                $round = $r?->beacon_round ? (int) $r->beacon_round : null;
                if (! $r) $redraw = false; // no redraw possible: the prize is unawarded
            } else {
                Verity::forfeit($winner, $reason, $by, $approvedBy);
            }
        } catch (VerityException $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        }

        DB::transaction(function () use ($claim, $comp, $redraw, $round) {
            $claim->forceFill(['status' => 'forfeited', 'forfeited_at' => now()])->save();
            Draw::query()->where('competition_id', $comp->id)->update($redraw ? ['redraw_round' => $round] : ['unawarded' => true, 'redraw_round' => null]);
        });

        return ['redraw' => $redraw, 'round' => $round];
    }

    /** Public state of a drop's draw for the live stream screen (polled every couple of seconds). */
    public function liveState(Competition $c): array
    {
        $status = $c->verity_ref ? $this->status($c) : null; // draws it if its round is out
        $c->refresh()->load('draw.winningTicket.user');
        $d = $c->draw;
        $phase = match (true) {
            (bool) $d?->unawarded => 'unawarded',
            (bool) $d?->redraw_round => 'redraw',
            (bool) $d?->drawn_at && $d->isRevealed() => 'drawn',
            (bool) $d?->drawn_at => 'sealed', // drawn, waiting to be revealed on the live draw
            in_array($status['status'] ?? null, ['closed', 'drawing'], true) => 'drawing',
            $c->status === 'live' && $c->closes_at && $c->closes_at->isFuture() => 'open',
            default => 'closing',
        };
        $roundTime = null;
        if ($phase === 'redraw' && $d->redraw_round) $roundTime = \RaffleLabs\Verity\Engine\Drand::roundTime((int) $d->redraw_round);

        return [
            'phase' => $phase,
            'title' => $c->title,
            'prize_name' => $c->prize_name ?: $c->title,
            'image_url' => $c->image_url,
            'closes_at' => $c->closes_at?->toIso8601String(),
            'valid_entries' => (int) ($d?->entries_count ?: $c->tickets()->where('is_valid', true)->count()),
            'max_tickets' => $c->max_tickets,
            'verity_ref' => $c->verity_ref,
            'seed_hash' => $d?->seed_hash,
            'beacon_round' => $phase === 'redraw' ? (int) $d->redraw_round : ($status['beacon_round'] ?? $d?->beacon_round),
            'seconds_to_round' => $phase === 'redraw' ? max(0, ($roundTime ?? 0) - now()->getTimestamp()) : ($status['seconds_to_round'] ?? null),
            'winner' => $phase === 'drawn' && $d->winningTicket ? [
                'handle' => $d->winningTicket->user?->username ?? 'Winner',
                'ticket' => $d->winningTicket->number,
                'code' => $d->winningTicket->code,
            ] : null,
            'drawn_at' => $d?->drawn_at?->toIso8601String(),
            'verify_url' => self::verifyUrl($c->verity_ref),
            'server_time' => now()->toIso8601String(),
        ];
    }

    private function openMainClaim(Competition $comp, Ticket $winner, int $count): void
    {
        $claim = PrizeClaim::query()->firstOrCreate(
            ['competition_id' => $comp->id, 'ticket_id' => $winner->id, 'source' => 'main'],
            ['user_id' => $winner->user_id, 'prize_name' => $comp->prize_name ?: $comp->title, 'image_url' => $comp->image_url],
        );
        if (! $claim->wasRecentlyCreated) {
            return;
        }
        $user = $winner->user;
        DB::afterCommit(fn () => Mail::safely(fn () => $user->notify(new PrizeWon($claim))));
        app(Omnisend::class)->event($user, Omnisend::MAIN_DRAW_WIN, Omnisend::winProps($comp->prize_name ?? $comp->title, 'physical', $comp->cash_alternative_pence, $winner->code, $comp) + [
            'winning_ticket_number' => $winner->number, 'valid_entries' => $count, 'results_url' => rtrim(config('services.frontend_url'), '/').'/results',
        ]);
    }

    public static function verifyUrl(?string $ref): ?string
    {
        return $ref ? rtrim((string) config('services.frontend_url'), '/').'/verify/'.$ref : null;
    }
}
