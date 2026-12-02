<?php

namespace App\Services;

use App\Models\Competition;
use App\Models\Draw;
use App\Models\PrizeClaim;
use App\Models\Ticket;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Verifiable draws (commit-reveal).
 * 1. prepare(): a random seed is generated and only its SHA-256 hash is published.
 * 2. run(): the seed is revealed and the winner is valid ticket #(HMAC(seed, competition) mod entries),
 *    counting valid tickets in ticket-number order. Anyone can re-run the maths.
 */
class DrawService
{
    public function prepare(Competition $comp): Draw
    {
        return Draw::query()->firstOrCreate(['competition_id' => $comp->id], function () {
            $seed = bin2hex(random_bytes(32));
            return ['seed' => $seed, 'seed_hash' => hash('sha256', $seed)];
        });
    }

    public static function pickIndex(string $seed, int $competitionId, int $entries): int
    {
        $h = hash_hmac('sha256', (string) $competitionId, $seed);
        return (int) (hexdec(substr($h, 0, 12)) % $entries);
    }

    public function run(Competition $comp): Draw
    {
        return DB::transaction(function () use ($comp) {
            $comp = Competition::query()->lockForUpdate()->findOrFail($comp->id);
            $draw = $this->prepare($comp);
            if ($draw->drawn_at) throw new RuntimeException('This competition has already been drawn.');
            $soldOut = $comp->max_tickets !== null && $comp->tickets()->count() >= $comp->max_tickets;
            if ($comp->status === 'live' && ! $soldOut && $comp->closes_at && $comp->closes_at->isFuture()) {
                throw new RuntimeException('This drop is still open. Close it (or wait for the timer / sell-out) before drawing.');
            }
            $paying = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->where('order_items.competition_id', $comp->id)->where('orders.status', 'pending')
                ->where('orders.created_at', '>=', now()->subMinutes((int) \App\Models\Setting::get('basket_hold_minutes')))
                ->distinct()->count('orders.id');
            if ($paying > 0) {
                throw new RuntimeException("$paying ".($paying === 1 ? 'player is' : 'players are').' still paying for entries in this drop. Try again in a few minutes so their entries are included.');
            }
            if ($draw->wasRecentlyCreated) {
                throw new RuntimeException('Commit the seed and publish its fingerprint before running the draw.');
            }

            $valid = Ticket::query()->where('competition_id', $comp->id)->where('is_valid', true)->orderBy('number');
            $count = (clone $valid)->count();
            if ($count === 0) throw new RuntimeException('No valid entries to draw.');

            $winner = (clone $valid)->skip(self::pickIndex($draw->seed, $comp->id, $count))->first();

            $draw->forceFill(['winning_ticket_id' => $winner->id, 'entries_count' => $count, 'drawn_at' => now()])->save();
            $comp->forceFill(['status' => 'drawn'])->save();

            $claim = PrizeClaim::create([
                'user_id' => $winner->user_id,
                'competition_id' => $comp->id,
                'ticket_id' => $winner->id,
                'source' => 'main',
                'prize_name' => $comp->title,
                'image_url' => $comp->image_url,
            ]);
            DB::afterCommit(fn () => \App\Support\Mail::safely(fn () => $winner->user->notify(new \App\Notifications\PrizeWon($claim))));
            app(Omnisend::class)->event($winner->user, Omnisend::MAIN_DRAW_WIN, Omnisend::winProps($comp->prize_name ?? $comp->title, 'physical', $comp->cash_alternative_pence, $winner->code, $comp) + [
                'winning_ticket_number' => $winner->number, 'valid_entries' => $count, 'results_url' => rtrim(config('services.frontend_url'), '/').'/results',
            ]);

            return $draw->fresh(['winningTicket.user']);
        });
    }
}
