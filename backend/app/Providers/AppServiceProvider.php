<?php

namespace App\Providers;

use App\Services\Payments\CashflowsGateway;
use App\Services\Payments\FakeGateway;
use App\Services\Payments\PaymentGateway;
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
        //
    }
}
