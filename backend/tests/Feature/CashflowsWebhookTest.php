<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Services\Payments\PaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cashflows only counts a "payment status changed" notification as delivered when we reply 200 with a JSON body
 * echoing the two references it sent. Anything else is retried for a month and emailed to the owner each time.
 */
class CashflowsWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/payments/cashflows/webhook';

    private function pendingOrder(string $job): Order
    {
        $u = User::create(['name' => 'W', 'first_name' => 'W', 'last_name' => 'H', 'email' => 'w@mail.co.uk', 'password' => 'Secret!2345', 'date_of_birth' => '1990-01-01']);

        return Order::create(['user_id' => $u->id, 'reference' => 'CTV-WEBHOOK1', 'subtotal_pence' => 99, 'discount_pence' => 0, 'wallet_pence' => 0,
            'total_pence' => 99, 'status' => 'pending', 'gateway' => 'cashflows', 'gateway_job_ref' => $job]);
    }

    public function test_an_unknown_job_is_acknowledged_with_both_references_and_nothing_else(): void
    {
        // Server to server: no cookies, no Origin, no Referer, no auth.
        $r = $this->postJson(self::URL, ['paymentJobReference' => '241200001111', 'paymentReference' => '241200002222']);
        $r->assertStatus(200)->assertExactJson(['paymentJobReference' => '241200001111', 'paymentReference' => '241200002222']);

        // Cashflows may also post it as a form.
        $this->post(self::URL, ['paymentJobReference' => '241200001111', 'paymentReference' => '241200002222'])
            ->assertStatus(200)->assertExactJson(['paymentJobReference' => '241200001111', 'paymentReference' => '241200002222']);
    }

    public function test_a_known_job_is_acknowledged_the_same_way_and_never_fulfilled_on_the_notification_alone(): void
    {
        $order = $this->pendingOrder('241200003333');
        // The gateway is asked directly; here it says the payment is not paid.
        $this->mock(PaymentGateway::class, fn ($m) => $m->shouldReceive('confirm')->once()->andReturn(null));

        $this->postJson(self::URL, ['paymentJobReference' => '241200003333', 'paymentReference' => '241200004444', 'status' => 'Paid'])
            ->assertStatus(200)->assertExactJson(['paymentJobReference' => '241200003333', 'paymentReference' => '241200004444']);
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_it_still_acknowledges_when_cashflows_cannot_be_reached_to_confirm(): void
    {
        $order = $this->pendingOrder('241200005555');
        $this->mock(PaymentGateway::class, fn ($m) => $m->shouldReceive('confirm')->once()->andThrow(new \Illuminate\Http\Client\ConnectionException('timed out')));

        $this->postJson(self::URL, ['paymentJobReference' => '241200005555', 'paymentReference' => '241200006666'])
            ->assertStatus(200)->assertExactJson(['paymentJobReference' => '241200005555', 'paymentReference' => '241200006666']);
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_malformed_references_are_acknowledged_but_never_echoed_or_looked_up(): void
    {
        $this->pendingOrder('241200007777');
        $this->mock(PaymentGateway::class, fn ($m) => $m->shouldNotReceive('confirm'));
        $blank = ['paymentJobReference' => '', 'paymentReference' => ''];

        $this->postJson(self::URL, ['paymentJobReference' => ['a' => 'b'], 'paymentReference' => ['x']])->assertStatus(200)->assertExactJson($blank);
        $this->postJson(self::URL, ['paymentJobReference' => '../../payment-jobs', 'paymentReference' => '<script>alert(1)</script>'])->assertStatus(200)->assertExactJson($blank);
        $this->postJson(self::URL, ['paymentJobReference' => str_repeat('9', 200), 'paymentReference' => 'ok ok'])->assertStatus(200)->assertExactJson($blank);
        $this->postJson(self::URL, [])->assertStatus(200)->assertExactJson($blank);
        $this->call('POST', self::URL, [], [], [], ['CONTENT_TYPE' => 'application/json'], '{not json')->assertStatus(200)->assertExactJson($blank);

        // A well-formed job with a malformed payment reference: the job is still echoed, the payment reference is not used.
        $this->mock(PaymentGateway::class, fn ($m) => $m->shouldReceive('confirm')->once()->withArgs(fn ($o, $p) => ($p['paymentref'] ?? null) === null)->andReturn(null));
        $this->postJson(self::URL, ['paymentJobReference' => '241200007777', 'paymentReference' => '../etc'])
            ->assertStatus(200)->assertExactJson(['paymentJobReference' => '241200007777', 'paymentReference' => '']);
    }
}
