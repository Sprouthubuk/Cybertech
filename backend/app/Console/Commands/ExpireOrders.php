<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\Setting;
use App\Notifications\StaffAlert;
use App\Services\CheckoutService;
use App\Services\Payments\PaymentGateway;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/** Releases unpaid orders (and their reserved credit) after the player abandons the payment page. */
class ExpireOrders extends Command
{
    protected $signature = 'ctv:expire-orders {--minutes=60 : Age after which a pending order is expired}';
    protected $description = 'Expire abandoned pending orders, checking the gateway first';

    public function handle(CheckoutService $checkout, PaymentGateway $gateway): int
    {
        $orders = Order::query()->where('status', 'pending')->where('created_at', '<=', now()->subMinutes((int) $this->option('minutes')))->get();
        foreach ($orders as $order) {
            // Last check with the gateway in case the webhook was missed.
            $ref = null;
            try { $ref = $order->gateway_job_ref ? $gateway->confirm($order) : null; } catch (\Throwable $e) { report($e); }
            $order = $ref ? $checkout->fulfil($order, $ref) : $checkout->cancel($order, 'expired');
            $this->line($order->reference.' -> '.$order->status);
        }

        $due = Order::query()->where('status', 'refund_due')->where('updated_at', '>=', now()->subMinutes(10))->get();
        if ($due->isNotEmpty()) {
            \App\Support\Mail::safely(fn () => Notification::route('mail', Setting::get('support_email'))->notify(new StaffAlert(
                'Card refund needed for '.$due->count().' order(s)',
                $due->map(fn ($o) => $o->reference.': £'.number_format($o->total_pence / 100, 2).' paid after the tickets sold out. Refund in the Cashflows portal, then mark it refunded.')->all(),
            )));
        }
        return self::SUCCESS;
    }
}
