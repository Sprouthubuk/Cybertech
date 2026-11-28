<?php

namespace App\Services\Payments;

use App\Models\Order;

/**
 * Local development only: skips the card page and treats every order as paid.
 * Never enabled in production (see AppServiceProvider).
 */
class FakeGateway implements PaymentGateway
{
    public function name(): string { return 'fake'; }

    public function start(Order $order): string
    {
        return rtrim(config('services.frontend_url'), '/').'/checkout/return?order='.$order->reference.'&status=success';
    }

    public function confirm(Order $order, array $returnParams = []): ?string
    {
        return ($returnParams['status'] ?? null) === 'success' ? 'FAKE-'.$order->reference : null;
    }
}
