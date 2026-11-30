<?php

namespace App\Console\Commands;

use App\Models\Competition;
use App\Models\User;
use App\Services\Omnisend;
use Illuminate\Console\Command;

/**
 * "Drop closing soon" at 48 and 24 hours before close. Goes to every player who can receive
 * marketing (opted in to email or SMS, not self-excluded / cooling off / suspended).
 */
class ClosingAlerts extends Command
{
    protected $signature = 'ctv:closing-alerts';
    protected $description = 'Send Omnisend "drop closing soon" events 48h and 24h before a drop closes';

    public function handle(Omnisend $omnisend): int
    {
        if (! $omnisend->enabled()) return self::SUCCESS;
        $front = rtrim(config('services.frontend_url'), '/');
        $sent = 0;
        foreach ([48 => 'closing_48h_sent_at', 24 => 'closing_24h_sent_at'] as $hours => $flag) {
            $comps = Competition::query()->withCount('tickets')->where('status', 'live')->whereNull($flag)
                ->whereNotNull('closes_at')->where('closes_at', '>', now())->where('closes_at', '<=', now()->addHours($hours))->get();
            foreach ($comps as $c) {
                // A drop that opened inside the window skips the 48h alert straight to the 24h one.
                $c->forceFill([$flag => now()] + ($hours === 24 ? ['closing_48h_sent_at' => $c->closing_48h_sent_at ?? now()] : []))->save();
                if ($hours === 48 && $c->closes_at->lte(now()->addHours(24))) continue;
                $props = [
                    'hours_left' => $hours, 'competition' => $c->title, 'competition_type' => $c->type,
                    'url' => $front.'/competitions/'.$c->slug, 'image_url' => str_starts_with((string) $c->image_url, 'http') ? $c->image_url : $front.$c->image_url,
                    'closes_at' => $c->closes_at->toIso8601String(), 'price' => $c->price_pence / 100,
                    'percent_sold' => $c->max_tickets ? (int) floor($c->tickets_count / $c->max_tickets * 100) : null,
                ];
                User::query()->where(fn ($q) => $q->where('marketing_opt_in', true)->orWhere('sms_opt_in', true))
                    ->lazyById(500)->each(function (User $u) use ($omnisend, $props, &$sent) {
                        $omnisend->event($u, Omnisend::DROP_CLOSING, $props); // skips suppressed players
                        $sent++;
                    });
            }
        }
        $this->info("Queued {$sent} closing alerts.");
        return self::SUCCESS;
    }
}
