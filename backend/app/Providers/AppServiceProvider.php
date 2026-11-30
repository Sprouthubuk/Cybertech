<?php

namespace App\Providers;

use App\Services\Payments\CashflowsGateway;
use App\Services\Payments\FakeGateway;
use App\Services\Payments\PaymentGateway;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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
        if (! $this->app->runningInConsole() && function_exists('header_remove')) header_remove('X-Powered-By');

        // Separate limits per action (the shorthand throttle:N,1 shares one counter across routes).
        RateLimiter::for('login', fn (Request $r) => [
            Limit::perMinute(10)->by('login|'.$r->ip().'|'.strtolower((string) $r->input('email'))),
            Limit::perMinute(30)->by('login-ip|'.$r->ip()),
        ]);
        RateLimiter::for('register', fn (Request $r) => Limit::perMinute(10)->by('register|'.$r->ip()));
        RateLimiter::for('password', fn (Request $r) => Limit::perMinute(5)->by('password|'.$r->ip()));
        RateLimiter::for('profile', fn (Request $r) => Limit::perMinute(10)->by('profile|'.($r->user()?->id ?? $r->ip())));
        RateLimiter::for('contact', fn (Request $r) => Limit::perMinute(5)->by('contact|'.$r->ip()));
        RateLimiter::for('verify', fn (Request $r) => Limit::perMinute(30)->by('verify|'.$r->ip()));
        RateLimiter::for('checkout', fn (Request $r) => Limit::perMinute(20)->by('checkout|'.($r->user()?->id ?? $r->ip())));
    }
}
