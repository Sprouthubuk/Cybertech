<?php

namespace App\Providers;

use App\Models\Competition;
use App\Services\Payments\CashflowsGateway;
use App\Services\Payments\FakeGateway;
use App\Services\Payments\PaymentGateway;
use App\Services\VerityBridge;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use RaffleLabs\Verity\Events\AlertRaised;
use RaffleLabs\Verity\Events\CompetitionClosed;
use RaffleLabs\Verity\Events\CompetitionDrawn;
use RaffleLabs\Verity\Events\WinnerDrawn;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PaymentGateway::class, function ($app) {
            // The fake gateway is never allowed in production, whatever the env says.
            if (config('services.payment_gateway') === 'fake' && ! $app->environment('production')) {
                return new FakeGateway;
            }

            return new CashflowsGateway;
        });
    }

    public function boot(): void
    {
        if (! $this->app->runningInConsole() && function_exists('header_remove')) {
            header_remove('X-Powered-By');
        }

        // Separate limits per action (the shorthand throttle:N,1 shares one counter across routes).
        RateLimiter::for('login', fn (Request $r) => [
            Limit::perMinute(10)->by('login|'.$r->ip().'|'.strtolower((string) $r->input('email'))),
            Limit::perMinute(30)->by('login-ip|'.$r->ip()),
        ]);
        RateLimiter::for('register', fn (Request $r) => Limit::perMinute(10)->by('register|'.$r->ip()));
        RateLimiter::for('password', fn (Request $r) => Limit::perMinute(5)->by('password|'.$r->ip()));
        RateLimiter::for('profile', fn (Request $r) => Limit::perMinute(10)->by('profile|'.($r->user()?->id ?? $r->ip())));
        RateLimiter::for('contact', fn (Request $r) => Limit::perMinute(5)->by('contact|'.$r->ip()));
        RateLimiter::for('waitlist', fn (Request $r) => [Limit::perMinute(6)->by('waitlist|'.$r->ip()), Limit::perHour(30)->by('waitlist-h|'.$r->ip())]);
        RateLimiter::for('verify', fn (Request $r) => Limit::perMinute(30)->by('verify|'.$r->ip()));
        // RaffleLabs Verity: copy closes, draws and redraws onto the site (status, results, winner's claim and emails).
        $sync = function ($vc) {
            $c = Competition::query()->where('verity_ref', $vc->ref)->first();
            if ($c) {
                app(VerityBridge::class)->sync($c);
            }
        };
        Event::listen(CompetitionClosed::class, fn ($e) => $sync($e->competition));
        Event::listen(CompetitionDrawn::class, fn ($e) => $sync($e->competition));
        Event::listen(WinnerDrawn::class, function ($e) use ($sync) {
            if ($e->redraw) {
                app(VerityBridge::class)->recordRedraw($e->winner);
            } else {
                $sync($e->winner->competition);
            }
        });
        // No redraw possible (VERITY_MAX_REDRAWS reached, or every entry has won): the prize is left unawarded.
        Event::listen(\RaffleLabs\Verity\Events\PrizeForfeited::class, function ($e) {
            $c = \App\Models\Competition::query()->where('verity_ref', $e->winner->competition->ref)->first();
            if ($c) \App\Models\Draw::query()->where('competition_id', $c->id)->update(['unawarded' => true, 'redraw_round' => null]);
        });
        Event::listen(AlertRaised::class, fn ($e) => Log::critical('Verity alert: '.$e->alert.' ('.$e->kind.') '.$e->subject, $e->failing));

        RateLimiter::for('verity-record', fn (Request $r) => Limit::perMinute(300)->by('verity|'.$r->ip()));
        RateLimiter::for('checkout', fn (Request $r) => Limit::perMinute(20)->by('checkout|'.($r->user()?->id ?? $r->ip())));
    }
}
