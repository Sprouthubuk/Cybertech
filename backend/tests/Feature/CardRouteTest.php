<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Services\CheckoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CardRouteTest extends TestCase
{
    use RefreshDatabase;

    private function player(): User
    {
        return User::create(['name' => 'P', 'first_name' => 'P', 'last_name' => 'L', 'email' => 'p@mail.co.uk', 'password' => 'password', 'date_of_birth' => '1990-01-01'])->fresh();
    }

    private function line(string $type): array
    {
        $c = new Competition(['type' => $type, 'price_pence' => 100]);
        return ['competition' => $c];
    }

    private function paidOrder(User $u, int $pence, ?string $route, string $when = 'now'): void
    {
        Order::create(['user_id' => $u->id, 'reference' => 'CTV-'.uniqid(), 'subtotal_pence' => $pence, 'discount_pence' => 0, 'wallet_pence' => 0,
            'total_pence' => $pence, 'status' => 'paid', 'gateway' => 'cashflows', 'card_route' => $route])->forceFill(['paid_at' => now()->modify($when)])->save();
    }

    public function test_safe_drops_are_always_debit_only(): void
    {
        $r = app(CheckoutService::class)->cardRoute([$this->line('vault'), $this->line('safe')], $this->player(), 500);
        $this->assertSame('debit', $r['card_route']);
        $this->assertSame('safe', $r['card_reason']);
    }

    public function test_credit_cards_allowed_until_the_monthly_cap(): void
    {
        $u = $this->player();
        $svc = app(CheckoutService::class);
        $this->assertSame('any', $svc->cardRoute([$this->line('vault')], $u, 25000)['card_route']); // exactly £250 is fine

        $this->paidOrder($u, 20000, 'any');
        $this->paidOrder($u, 50000, 'debit');          // debit-only payments don't count
        $this->paidOrder($u, 90000, 'any', '-40 days'); // last month doesn't count
        $r = $svc->cardRoute([$this->line('vault')], $u, 5000);
        $this->assertSame('any', $r['card_route']);
        $this->assertSame(5000, $r['credit_left_pence']);

        $r = $svc->cardRoute([$this->line('vault')], $u, 5001);
        $this->assertSame('debit', $r['card_route']);
        $this->assertSame('credit_cap', $r['card_reason']);
    }

    public function test_cap_is_editable_in_settings(): void
    {
        Setting::put('credit_card_monthly_cap_pence', 1000);
        $this->assertSame('debit', app(CheckoutService::class)->cardRoute([$this->line('rapid')], $this->player(), 1500)['card_route']);
    }

    public function test_debit_only_order_is_refused_if_the_debit_configuration_is_missing(): void
    {
        config(['services.payment_gateway' => 'cashflows', 'services.cashflows.configuration_id' => 'cfg', 'services.cashflows.api_key' => 'key', 'services.cashflows.debit_configuration_id' => null]);
        $this->app->forgetInstance(CheckoutService::class);
        $this->app->forgetInstance(\App\Services\Payments\PaymentGateway::class);
        $c = Competition::create([
            'type' => 'safe', 'slug' => 'safe-'.uniqid(), 'title' => 'Test Safe', 'price_pence' => 99, 'max_tickets' => 2000,
            'status' => 'live', 'opens_at' => now()->subDay(), 'closes_at' => now()->addDays(3),
            'skill_question' => 'Q?', 'skill_options' => ['A', 'B', 'C'], 'skill_answer' => 0,
        ]);
        $u = $this->player();
        $this->actingAs($u)->postJson('/api/checkout', ['items' => [['competition_id' => $c->id, 'quantity' => 1, 'skill_answer' => $c->skill_answer]], 'agree' => true, 'allocate_now' => true])
            ->assertStatus(422)->assertJsonValidationErrors('payment');
        $this->assertSame(0, Order::query()->where('user_id', $u->id)->count());
    }
}
