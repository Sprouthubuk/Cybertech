<?php

namespace App\Services\Payments;

use App\Models\Order;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Cashflows Gateway API, Hosted Payment Page.
 * Docs: https://developer.cashflows.com/integration_guides/hosted_payment_page.html
 *
 * Every request is signed with Hash = SHA-512(api_key . body), sent with the ConfigurationId header.
 * Payment status is always re-read from the gateway (never trusted from the return URL).
 */
class CashflowsGateway implements PaymentGateway
{
    public function name(): string { return 'cashflows'; }

    private function base(): string
    {
        return config('services.cashflows.live')
            ? 'https://gateway.cashflows.com/api/gateway'
            : 'https://gateway-int.cashflows.com/api/gateway';
    }

    /** Debit-only orders use Cashflows' debit-only configuration; everything else the standard one. */
    private function headers(string $body, Order $order): array
    {
        $debit = $order->card_route === 'debit';
        $key = (string) ($debit ? (config('services.cashflows.debit_api_key') ?: config('services.cashflows.api_key')) : config('services.cashflows.api_key'));
        $cfg = (string) ($debit ? config('services.cashflows.debit_configuration_id') : config('services.cashflows.configuration_id'));
        if ($key === '' || $cfg === '') throw new RuntimeException('Cashflows credentials are not configured.');
        return [
            'ConfigurationId' => $cfg,
            'Hash' => strtoupper(hash('sha512', $key.$body)),
            'Content-Type' => 'application/json',
        ];
    }

    public function start(Order $order): string
    {
        $front = rtrim(config('services.frontend_url'), '/').'/checkout/return?order='.$order->reference;
        $user = $order->user;
        $body = json_encode([
            'amountToCollect' => number_format($order->total_pence / 100, 2, '.', ''),
            'currency' => 'GBP',
            'locale' => 'en_GB',
            'order' => [
                'orderNumber' => $order->reference,
                'billingAddress' => ['firstName' => $user->first_name ?: $user->name, 'lastName' => $user->last_name ?: ''],
                'billingIdentity' => ['emailAddress' => $user->email],
            ],
            'parameters' => [
                'returnUrlSuccess' => $front.'&status=success',
                'returnUrlCancelled' => $front.'&status=cancelled',
                'returnUrlFailed' => $front.'&status=failed',
            ],
        ], JSON_UNESCAPED_SLASHES);

        $res = Http::withHeaders($this->headers($body, $order))->withBody($body, 'application/json')->post($this->base().'/payment-jobs');
        if (! $res->successful()) throw new RuntimeException('Cashflows payment job failed: '.$res->status());

        $job = (string) $res->json('data.reference');
        $url = (string) $res->json('links.action.url');
        if ($job === '' || $url === '') throw new RuntimeException('Cashflows payment job response was missing its reference or URL.');
        $order->forceFill(['gateway_job_ref' => $job])->save();
        return $url;
    }

    public function confirm(Order $order, array $returnParams = []): ?string
    {
        // Only ever trust the job we created for this order; return-URL values are hints, never authority.
        $job = $order->gateway_job_ref;
        if (! $job) return null;
        $pay = $returnParams['paymentref'] ?? $order->gateway_payment_ref;
        // The payment reference can come from a return URL or a notification: only a well-formed one goes into a request.
        if (! is_string($pay) || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $pay) !== 1) $pay = null;

        // With a payment reference, read that payment; otherwise read the job and look for a paid payment.
        $res = $pay
            ? Http::withHeaders($this->headers('', $order))->get($this->base()."/payment-jobs/{$job}/payments/{$pay}")
            : Http::withHeaders($this->headers('', $order))->get($this->base()."/payment-jobs/{$job}");
        if (! $res->successful()) return null;

        if ($pay) {
            $status = $res->json('data.status') ?? $res->json('status');
            return strcasecmp((string) $status, 'Paid') === 0 ? $pay : null;
        }
        foreach ((array) ($res->json('data.payments') ?? []) as $p) {
            if (strcasecmp((string) ($p['status'] ?? ''), 'Paid') === 0) return (string) ($p['reference'] ?? $job);
        }
        return strcasecmp((string) $res->json('data.status'), 'Paid') === 0 ? (string) $job : null;
    }
}
