<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\CheckoutService;
use App\Services\Payments\PaymentGateway;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cashflows PaymentStatusChange notification. The body only carries references, so we
 * always re-read the status from the gateway before fulfilling.
 *
 * Cashflows only counts the notification as delivered when we reply HTTP 200 with a JSON body echoing the two
 * references it sent. Anything else is retried for up to a month and emailed to the owner each time, so this
 * always acknowledges: unknown jobs, malformed input, and a failure while confirming (the order is still
 * confirmed when the player returns to the site, by the next notification, or by the expiry check).
 */
class CashflowsWebhookController extends Controller
{
    public function __invoke(Request $r, PaymentGateway $gateway, CheckoutService $checkout)
    {
        $job = self::reference($r->input('paymentJobReference'));
        $pay = self::reference($r->input('paymentReference'));

        try {
            $order = $job !== '' ? Order::query()->where('gateway_job_ref', $job)->first() : null;
            if ($order && in_array($order->status, Order::AWAITING_PAYMENT, true)
                && ($ref = $gateway->confirm($order, ['paymentjobref' => $job, 'paymentref' => $pay !== '' ? $pay : null]))) {
                $checkout->fulfil($order, $ref);
            }
        } catch (Throwable $e) {
            Log::warning('Cashflows notification acknowledged but not processed', ['job' => $job, 'error' => $e->getMessage()]);
        }

        return response()->json(['paymentJobReference' => $job, 'paymentReference' => $pay]);
    }

    /** Only well-formed references are used or echoed back; anything else becomes an empty string. */
    private static function reference(mixed $v): string
    {
        return is_string($v) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $v) === 1 ? $v : (is_int($v) && $v >= 0 ? (string) $v : '');
    }
}
