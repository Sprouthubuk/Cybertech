<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\CheckoutService;
use App\Services\Payments\PaymentGateway;
use Illuminate\Http\Request;

/**
 * Cashflows PaymentStatusChange notification. The body only carries references, so we
 * always re-read the status from the gateway before fulfilling.
 */
class CashflowsWebhookController extends Controller
{
    public function __invoke(Request $r, PaymentGateway $gateway, CheckoutService $checkout)
    {
        $job = (string) $r->input('paymentJobReference');
        $pay = (string) $r->input('paymentReference');
        $order = Order::query()->where('gateway_job_ref', $job)->first();

        if ($order && in_array($order->status, Order::AWAITING_PAYMENT, true) && ($ref = $gateway->confirm($order, ['paymentjobref' => $job, 'paymentref' => $pay]))) {
            $checkout->fulfil($order, $ref);
        }

        return response()->json(['paymentJobReference' => $job, 'paymentReference' => $pay]);
    }
}
