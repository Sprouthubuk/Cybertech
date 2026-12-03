<?php

namespace App\Services;

use App\Models\Competition;
use App\Models\InstantWin;
use App\Models\Order;
use App\Models\PrizeClaim;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Issues tickets. Numbers are allocated at random from the unused pool (capped drops)
 * or sequentially (uncapped drops). Instant-win numbers are fixed when the drop is
 * created, so a ticket either is or isn't a winner the moment it's issued; the
 * keycard reveal only shows the result.
 */
class EntryService
{
    public function __construct(private WalletService $wallet) {}

    /** @return Collection<int, Ticket> */
    public function issue(Competition $comp, User $user, int $qty, ?Order $order = null, bool $valid = true, bool $postal = false): Collection
    {
        return DB::transaction(function () use ($comp, $user, $qty, $order, $valid, $postal) {
            $comp = Competition::query()->lockForUpdate()->findOrFail($comp->id);
            $numbers = $this->allocateNumbers($comp, $qty);
            $tickets = collect();

            foreach ($numbers as $n) {
                $ticket = Ticket::create([
                    'competition_id' => $comp->id,
                    'user_id' => $user->id,
                    'order_id' => $order?->id,
                    'number' => $n,
                    'code' => TicketCodes::make($comp->id, $n),
                    'is_valid' => $valid,
                    'is_postal' => $postal,
                ]);

                if ($valid) {
                    $this->checkInstantWin($ticket, $user);
                } else {
                    $this->relocateInstantWin($comp, $n);
                }
                $tickets->push($ticket);
            }

            return $tickets;
        });
    }

    private function allocateNumbers(Competition $comp, int $qty): array
    {
        $used = Ticket::query()->where('competition_id', $comp->id)->pluck('number')->all();

        if ($comp->max_tickets === null) {
            $start = (empty($used) ? 0 : max($used)) + 1;
            return range($start, $start + $qty - 1);
        }

        $free = array_values(array_diff(range(1, $comp->max_tickets), $used));
        if (count($free) < $qty) throw new RuntimeException("Only ".count($free)." tickets left for {$comp->title}.");
        $picked = [];
        for ($i = 0; $i < $qty; $i++) {
            $j = random_int($i, count($free) - 1);
            [$free[$i], $free[$j]] = [$free[$j], $free[$i]];
            $picked[] = $free[$i];
        }
        return $picked;
    }

    /**
     * An invalid entry (wrong skill answer) landed on an instant-win number. Move that prize
     * to another unsold number so it stays winnable instead of being lost.
     */
    private function relocateInstantWin(Competition $comp, int $number): void
    {
        $win = InstantWin::query()->where('competition_id', $comp->id)->where('ticket_number', $number)->whereNull('ticket_id')->lockForUpdate()->first();
        if (! $win) return;
        $range = $comp->max_tickets ?? $comp->instant_win_range ?? 1000;
        $taken = array_flip(array_merge(
            Ticket::query()->where('competition_id', $comp->id)->pluck('number')->all(),
            InstantWin::query()->where('competition_id', $comp->id)->pluck('ticket_number')->all(),
        ));
        $free = array_values(array_filter(range(1, $range), fn ($n) => ! isset($taken[$n])));
        if ($free) $win->forceFill(['ticket_number' => $free[random_int(0, count($free) - 1)]])->save();
    }

    private function checkInstantWin(Ticket $ticket, User $user): void
    {
        $win = InstantWin::query()
            ->where('competition_id', $ticket->competition_id)
            ->where('ticket_number', $ticket->number)
            ->whereNull('ticket_id')
            ->lockForUpdate()->first();
        if (! $win) return;

        $win->forceFill(['ticket_id' => $ticket->id, 'won_at' => now()])->save();
        $ticket->forceFill(['instant_win_id' => $win->id])->save();

        if ($win->prize_type === 'credit') {
            // All prize credit (free draw = promo, Safe = safe) expires after credit_expiry_days (28).
            $type = $ticket->competition?->type ?? Competition::query()->whereKey($ticket->competition_id)->value('type');
            $this->wallet->adjust($user, $win->value_pence, 'instant_win', 'Instant win: '.$win->prize_name, $ticket, $type === 'free' ? WalletService::PROMO : WalletService::SAFE);
        } else {
            $claim = PrizeClaim::create([
                'user_id' => $user->id,
                'competition_id' => $ticket->competition_id,
                'ticket_id' => $ticket->id,
                'source' => 'instant',
                'prize_name' => $win->prize_name,
                'image_url' => $win->image_url,
            ]);
            DB::afterCommit(fn () => \App\Support\Mail::safely(fn () => $user->notify(new \App\Notifications\PrizeWon($claim))));
        }
    }

    /** Spread instant-win prizes over random ticket numbers when a drop is set up. */
    public function seedInstantWins(Competition $comp, array $prizes): void
    {
        $range = $comp->max_tickets ?? $comp->instant_win_range ?? 1000;
        $taken = InstantWin::query()->where('competition_id', $comp->id)->pluck('ticket_number')->all();
        $pool = array_values(array_diff(range(1, $range), $taken));
        // Cryptographically secure shuffle: instant-win positions must not be predictable.
        $pool = (new \Random\Randomizer())->shuffleArray($pool);

        foreach ($prizes as $p) {
            for ($i = 0; $i < ($p['count'] ?? 1); $i++) {
                $n = array_pop($pool);
                if ($n === null) throw new RuntimeException('Not enough ticket numbers for instant wins.');
                InstantWin::create([
                    'competition_id' => $comp->id,
                    'prize_name' => $p['name'],
                    'prize_type' => $p['type'] ?? 'physical',
                    'value_pence' => $p['value_pence'] ?? 0,
                    'image_url' => $p['image_url'] ?? null,
                    'ticket_number' => $n,
                ]);
            }
        }
    }
}
