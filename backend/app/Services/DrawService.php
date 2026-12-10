<?php

namespace App\Services;

use App\Models\Competition;
use App\Models\Draw;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Main draws, run by RaffleLabs Verity (see VerityBridge and vendor/rafflelabs/verity/INTEGRATION.md).
 *
 * 1. Publish: the drop's secret seed is committed (its SHA-256 published) and the instant-win table fixed.
 * 2. Close: the valid entries are frozen and hashed, and the draw is tied to a future drand round
 *    (public randomness nobody knows in advance). At the closing time this happens on its own
 *    (verity:process-due, every minute); "Run draw" in admin does it now for the live stream.
 * 3. Draw: once that round is public it is BLS-checked, combined with the seed, and the winner picked
 *    with an unbiased sampler. The seed is revealed and anyone can re-check it on /verify/{ref}.
 */
class DrawService
{
    public function __construct(private VerityBridge $verity) {}

    /** Make sure the drop is published to the engine (its commitment is the published fingerprint). */
    public function prepare(Competition $comp): Draw
    {
        $this->verity->ensurePublished($comp);

        return Draw::query()->where('competition_id', $comp->id)->firstOrFail();
    }

    /**
     * Close now and draw on the next drand round (about a minute). Returns the draw as it stands: if the round
     * isn't out yet the winner arrives shortly (scheduler, or the admin page polling status()).
     */
    public function run(Competition $comp, string $reason = 'Closed for the live draw on the CyberTech Vaults stream'): Draw
    {
        if ($comp->status === 'draft') {
            throw new RuntimeException('Publish this drop before drawing it.');
        }
        if ($comp->draw?->drawn_at) {
            throw new RuntimeException('This competition has already been drawn.');
        }
        // Terms 7.2: a drop can't close early within 3 days of first being published, even if it sells out.
        $earliest = $comp->earliestCloseAt();
        if ($earliest && $earliest->isFuture() && (! $comp->closes_at || $comp->closes_at->gt(now()))) {
            $from = $comp->closes_at && $comp->closes_at->lt($earliest) ? $comp->closes_at : $earliest;
            throw new RuntimeException('Drops can\'t close early within 3 days of first being published, so this one can\'t be drawn until '.$from->copy()->timezone('Europe/London')->format('D j M Y, g:ia').'.');
        }
        // Don't close on someone who is on the payment page right now: their entries would be refused.
        $paying = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('order_items.competition_id', $comp->id)->where('orders.status', 'pending')
            ->where('orders.created_at', '>=', now()->subMinutes((int) Setting::get('basket_hold_minutes')))
            ->distinct()->count('orders.id');
        if ($paying > 0 && ! $comp->draw?->beacon_round) {
            throw new RuntimeException("$paying ".($paying === 1 ? 'player is' : 'players are').' still paying for entries in this drop. Try again in a few minutes so their entries are included.');
        }
        $this->verity->liveDraw($comp, $reason);

        return Draw::query()->where('competition_id', $comp->id)->firstOrFail();
    }

    /** Where the draw is (countdown to the drand round, then the winner). */
    public function status(Competition $comp): ?array
    {
        return $this->verity->status($comp);
    }
}
