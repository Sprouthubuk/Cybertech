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
            $draw = $this->prepare($comp);
            if ($draw->drawn_at) throw new RuntimeException('This competition has already been drawn.');

            $valid = Ticket::query()->where('competition_id', $comp->id)->where('is_valid', true)->orderBy('number');
            $count = (clone $valid)->count();
            if ($count === 0) throw new RuntimeException('No valid entries to draw.');

            $winner = (clone $valid)->skip(self::pickIndex($draw->seed, $comp->id, $count))->first();

            $draw->forceFill(['winning_ticket_id' => $winner->id, 'entries_count' => $count, 'drawn_at' => now()])->save();
            $comp->forceFill(['status' => 'drawn'])->save();

            PrizeClaim::create([
                'user_id' => $winner->user_id,
                'competition_id' => $comp->id,
                'ticket_id' => $winner->id,
                'source' => 'main',
                'prize_name' => $comp->title,
                'image_url' => $comp->image_url,
            ]);

            return $draw->fresh(['winningTicket.user']);
        });
    }
}
