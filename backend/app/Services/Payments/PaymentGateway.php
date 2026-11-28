<?php

namespace App\Services\Payments;

use App\Models\Order;

interface PaymentGateway
{
    public function name(): string;

    /** Create the payment and return the URL to send the player to. */
    public function start(Order $order): string;

    /** Ask the gateway whether the order has been paid. Returns the payment reference when paid, null otherwise. */
    public function confirm(Order $order, array $returnParams = []): ?string;
}
