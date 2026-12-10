<?php

namespace App\Services;

use App\Models\Competition;
use App\Models\InstantWin;
use App\Models\Order;
use App\Models\PrizeClaim;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\PrizeWon;
use App\Support\Mail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Issues tickets through RaffleLabs Verity (see VerityBridge). The engine picks every ticket number and fixed
 * every instant-win outcome when the drop was published; this class mirrors the result as site tickets and pays
 * any instant win (credit to the wallet, or a prize claim). The keycard reveal on /breach only shows it.
 *
 * Entries with a wrong skill answer are recorded on the site but never entered into the engine, so they have
 * no ticket number and can't win anything.
 */
class EntryService
{
    public function __construct(private WalletService $wallet, private VerityBridge $verity) {}

    /** @return Collection<int, Ticket> */
    public function issue(Competition $comp, User $user, int $qty, ?Order $order = null, bool $valid = true, bool $postal = false): Collection
    {
        return DB::transaction(function () use ($comp, $user, $qty, $order, $valid, $postal) {
            $comp = Competition::query()->lockForUpdate()->findOrFail($comp->id);
            $tickets = collect();

            if (! $valid) {
                for ($i = 0; $i < $qty; $i++) {
                    $tickets->push(Ticket::create([
                        'competition_id' => $comp->id, 'user_id' => $user->id, 'order_id' => $order?->id,
                        'number' => null, 'code' => TicketCodes::make($comp->id, 'void-'.Str::uuid()),
                        'is_valid' => false, 'is_postal' => $postal,
                    ]));
                }

                return $tickets;
            }

            $source = $postal ? 'postal' : ($comp->isPaid() ? 'paid' : 'free');
            $hostRef = match (true) {
                $order !== null => "order:{$order->id}:comp:{$comp->id}",
                $postal => 'postal:'.Str::uuid(),
                default => "{$source}:user:{$user->id}:comp:{$comp->id}:".Str::uuid(),
            };
            $entries = $this->verity->enter($comp, $user->id, $qty, $hostRef, $source, $order ? null : 0, $order?->created_at);

            foreach ($entries as $e) {
                $ticket = Ticket::create([
                    'competition_id' => $comp->id, 'user_id' => $user->id, 'order_id' => $order?->id,
                    'verity_entry_id' => $e['entry'], 'number' => $e['ticket'],
                    'code' => TicketCodes::make($comp->id, $e['ticket']),
                    'is_valid' => true, 'is_postal' => $postal,
                ]);
                if ($e['prize']) {
                    $this->payInstantWin($comp, $ticket, $user, $e['prize']);
                }
                $tickets->push($ticket);
            }

            return $tickets;
        });
    }

    /** Pay an instant win the engine revealed: claim one of the site's rows for that prize, then credit or claim. */
    private function payInstantWin(Competition $comp, Ticket $ticket, User $user, array $prize): void
    {
        $win = InstantWin::query()->where('competition_id', $comp->id)->where('verity_prize_key', $prize['key'])
            ->whereNull('ticket_id')->orderBy('id')->lockForUpdate()->first();
        if (! $win) {
            // Should never happen (one site row per engine prize); record it rather than lose the win.
            $win = InstantWin::create(['competition_id' => $comp->id, 'verity_prize_key' => $prize['key'], 'prize_name' => $prize['name'],
                'prize_type' => 'physical', 'value_pence' => (int) $prize['value_pence']]);
            report(new RuntimeException("No site row for instant prize {$prize['key']} in competition {$comp->id}."));
        }
        $win->forceFill(['ticket_id' => $ticket->id, 'ticket_number' => $ticket->number, 'won_at' => now()])->save();
        $ticket->forceFill(['instant_win_id' => $win->id])->save();

        if ($win->prize_type === 'credit') {
            // All prize credit (free draw = promo, Safe = safe) expires after credit_expiry_days (28).
            $this->wallet->adjust($user, (int) $prize['value_pence'], 'instant_win', 'Instant win: '.$win->prize_name, $ticket, $comp->type === 'free' ? WalletService::PROMO : WalletService::SAFE);
            // Paid entries hear about it in their order email; postal and free entries have no order, so email now.
            if ($ticket->is_postal || $comp->type === 'free') {
                DB::afterCommit(fn () => Mail::safely(fn () => $user->notify(new \App\Notifications\PostalInstantWin($ticket, $win->prize_name))));
            }
        } else {
            $claim = PrizeClaim::create([
                'user_id' => $user->id, 'competition_id' => $comp->id, 'ticket_id' => $ticket->id,
                'source' => 'instant', 'prize_name' => $win->prize_name, 'image_url' => $win->image_url,
            ]);
            DB::afterCommit(fn () => Mail::safely(fn () => $user->notify(new PrizeWon($claim))));
        }
    }

    /**
     * Add instant-win prizes to a drop. Before it is published they are part of the table fixed at publish;
     * after, they are added to the engine's table (existing numbers never change).
     */
    public function seedInstantWins(Competition $comp, array $prizes, string $by = 'admin'): void
    {
        $total = array_sum(array_map(fn ($p) => (int) ($p['count'] ?? 1), $prizes))
            + InstantWin::query()->where('competition_id', $comp->id)->count();
        if ($total > VerityBridge::capacity($comp)) {
            throw new RuntimeException('Not enough ticket numbers for instant wins.');
        }

        DB::transaction(function () use ($comp, $prizes, $by) {
            foreach ($prizes as $p) {
                for ($i = 0; $i < ($p['count'] ?? 1); $i++) {
                    InstantWin::create([
                        'competition_id' => $comp->id,
                        'prize_name' => $p['name'],
                        'prize_type' => $p['type'] ?? 'physical',
                        'value_pence' => $p['value_pence'] ?? 0,
                        'image_url' => $p['image_url'] ?? null,
                    ]);
                }
            }
            $this->verity->addInstantPrizes($comp->fresh(), $by);
        });
    }
}
