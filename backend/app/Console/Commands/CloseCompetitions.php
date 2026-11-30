<?php

namespace App\Console\Commands;

use App\Models\Competition;
use Illuminate\Console\Command;

/** Moves live drops to "closed" once their timer ends or they sell out. */
class CloseCompetitions extends Command
{
    protected $signature = 'ctv:close-competitions';
    protected $description = 'Close drops whose timer has ended or that have sold out';

    public function handle(): int
    {
        $closed = 0;
        Competition::query()->where('status', 'live')->withCount('tickets')->get()->each(function (Competition $c) use (&$closed) {
            $timeUp = $c->closes_at && $c->closes_at->isPast();
            $soldOut = $c->max_tickets !== null && $c->tickets_count >= $c->max_tickets;
            if ($timeUp || $soldOut) {
                $c->forceFill(['status' => 'closed'])->save();
                $closed++;
            }
        });
        $this->info("Closed {$closed} drop(s).");
        return self::SUCCESS;
    }
}
