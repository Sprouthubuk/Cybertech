<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\InstantWin;
use App\Models\OmnisendOutbox;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Omnisend;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CreditAndOmnisendTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.payment_gateway' => 'fake', 'services.omnisend.key' => 'test-key', 'services.omnisend.base_url' => 'https://api.omnisend.com/api', 'services.frontend_url' => 'https://site.test']);
    }

    private function player(array $o = []): User
    {
        $u = User::create(['name' => 'P', 'first_name' => 'Pat', 'last_name' => 'Lee', 'email' => uniqid().'@mail.co.uk', 'password' => 'password', 'date_of_birth' => '1990-01-01', 'marketing_opt_in' => true]);
        $u->forceFill($o + ['email_consent_at' => now()])->save();
        return $u->refresh();
    }

    private function comp(array $o = []): Competition
    {
        return Competition::create($o + [
            'type' => 'rapid', 'slug' => 'c-'.uniqid(), 'title' => 'Rapid', 'price_pence' => 149, 'max_tickets' => 100, 'bundles' => [],
            'status' => 'live', 'opens_at' => now()->subDay(), 'closes_at' => now()->addDays(3),
            'skill_question' => 'Q?', 'skill_options' => ['A', 'B'], 'skill_answer' => 0,
        ]);
    }

    public function test_all_prize_credit_expires_after_28_days_and_spends_soonest_first(): void
    {
        $u = $this->player();
        $w = app(WalletService::class);
        $safe = $w->adjust($u, 500, 'instant_win', 'Safe win', null, WalletService::SAFE);
        $this->travel(1)->hours();
        $promo = $w->adjust($u, 200, 'instant_win', 'Free draw win', null, WalletService::PROMO);
        $this->travel(-1)->hours();
        $bonus = $w->adjust($u, 200, 'tier_bonus', 'Silver');
        $this->assertTrue($promo->expires_at->between(now()->addDays(28)->addHour()->subMinute(), now()->addDays(28)->addHour()->addMinute()));
        $this->assertTrue($safe->expires_at->between(now()->addDays(28)->subMinute(), now()->addDays(28)->addMinute()));
        // Terms 9.2(b) and 10.3: tier credit expires after 28 days too.
        $this->assertTrue($bonus->expires_at->between(now()->addDays(28)->subMinute(), now()->addDays(28)->addMinute()));

        // £3 spend: the Safe credit expires first (issued an hour earlier), so £3 of it; the rest untouched.
        $w->adjust($u, -300, 'purchase', 'Order');
        $this->assertSame(200, $promo->fresh()->remaining_pence);
        $this->assertSame(200, $safe->fresh()->remaining_pence);
        $this->assertSame(200, $bonus->fresh()->remaining_pence);
    }

    public function test_credit_expires_and_reminder_is_sent_48h_before(): void
    {
        $u = $this->player();
        $w = app(WalletService::class);
        $promo = $w->adjust($u, 200, 'instant_win', 'Free draw win', null, WalletService::PROMO);
        $w->adjust($u, 300, 'refund', 'Card refund to wallet'); // refunded money never expires

        $this->travel(27)->days(); // 24h left: reminder due
        $this->artisan('ctv:credit-expiry')->assertSuccessful();
        $this->assertNotNull($promo->fresh()->expiry_reminded_at);
        $this->assertSame(1, OmnisendOutbox::query()->where('event_name', Omnisend::CREDIT_EXPIRING)->count());
        $this->artisan('ctv:credit-expiry'); // not twice
        $this->assertSame(1, OmnisendOutbox::query()->where('event_name', Omnisend::CREDIT_EXPIRING)->count());

        $this->travel(2)->days();
        $this->artisan('ctv:credit-expiry')->assertSuccessful();
        $this->assertSame(300, $u->fresh()->wallet_pence); // only the promo credit went
        $this->assertSame(-200, (int) WalletTransaction::query()->where('user_id', $u->id)->where('type', 'expired')->sum('amount_pence'));
    }

    public function test_refund_restores_credit_to_the_lots_it_came_from(): void
    {
        $u = $this->player();
        $w = app(WalletService::class);
        $promo = $w->adjust($u, 300, 'instant_win', 'Free draw win', null, WalletService::PROMO);
        $order = \App\Models\Order::create(['user_id' => $u->id, 'reference' => 'CTV-TEST1', 'subtotal_pence' => 300, 'discount_pence' => 0, 'wallet_pence' => 300, 'total_pence' => 0, 'status' => 'pending', 'gateway' => 'wallet']);
        $w->adjust($u, -300, 'purchase', 'Order', $order);
        $w->adjust($u, 300, 'refund', 'Credit returned', $order);
        $this->assertSame(300, $promo->fresh()->remaining_pence); // keeps its 28-day expiry
        $this->assertSame(0, WalletTransaction::query()->where('type', 'refund')->value('remaining_pence'));
        $this->assertSame(300, $u->fresh()->wallet_pence);
    }

    public function test_free_draw_instant_credit_is_promo_typed(): void
    {
        $u = $this->player();
        $c = $this->comp(['type' => 'free', 'price_pence' => 0, 'max_tickets' => null, 'instant_win_range' => 1]);
        InstantWin::create(['competition_id' => $c->id, 'prize_name' => '£2 site credit', 'prize_type' => 'credit', 'value_pence' => 200, 'ticket_number' => 1]);
        $this->actingAs($u)->postJson('/api/free-entry', ['competition_id' => $c->id, 'skill_answer' => 0, 'agree' => true])->assertCreated();
        $lot = WalletTransaction::query()->where('user_id', $u->id)->where('type', 'instant_win')->first();
        $this->assertSame(WalletService::PROMO, $lot->credit_type);
        $this->assertSame(1, OmnisendOutbox::query()->where('event_name', Omnisend::FREE_TICKET)->count());
        $this->assertSame(0, OmnisendOutbox::query()->where('event_name', Omnisend::INSTANT_WIN)->count()); // not before scratching
        $code = $lot->source_id ? \App\Models\Ticket::find($lot->source_id)->code : null;
        $this->actingAs($u)->postJson("/api/tickets/{$code}/reveal")->assertOk();
        $ev = OmnisendOutbox::query()->where('event_name', Omnisend::INSTANT_WIN)->first();
        $this->assertSame('promo', $ev->payload['properties']['credit_type']);
    }

    public function test_contact_payload_has_consent_and_credit_properties(): void
    {
        $u = $this->player(['phone' => '07700 900123', 'sms_opt_in' => true, 'sms_consent_at' => now()]);
        app(WalletService::class)->adjust($u, 200, 'instant_win', 'Free draw win', null, WalletService::PROMO);
        $p = Omnisend::contactPayload($u->fresh());
        $this->assertSame('subscribed', $p['identifiers'][0]['channels']['email']['status']);
        $this->assertSame('+447700900123', $p['identifiers'][1]['id']);
        $this->assertSame('subscribed', $p['identifiers'][1]['channels']['sms']['status']);
        $this->assertSame(2.0, $p['customProperties']['wallet_credit_balance']);
        $this->assertSame('promo', $p['customProperties']['credit_type']);
        $this->assertNotSame('', $p['customProperties']['credit_expiry_date']);
    }

    public function test_marketing_events_skip_opted_out_and_self_excluded_players(): void
    {
        $out = $this->player(['marketing_opt_in' => false]);
        $excluded = $this->player(['self_excluded_until' => now()->addMonths(6)]);
        $ok = $this->player();
        foreach ([$out, $excluded, $ok] as $u) app(Omnisend::class)->event($u, Omnisend::DROP_CLOSING, []);
        $this->assertSame([$ok->id], OmnisendOutbox::query()->where('event_name', Omnisend::DROP_CLOSING)->pluck('user_id')->all());
        // Transactional events still go to everyone.
        app(Omnisend::class)->event($out, Omnisend::ORDER_PAID, []);
        $this->assertSame(1, OmnisendOutbox::query()->where('event_name', Omnisend::ORDER_PAID)->count());
        $this->assertTrue(Omnisend::contactPayload($excluded)['customProperties']['marketing_suppressed']);
    }

    public function test_flush_sends_with_headers_and_retries_on_rate_limit(): void
    {
        $u = $this->player();
        app(Omnisend::class)->event($u, Omnisend::ORDER_PAID, ['order_reference' => 'X']);
        Http::fake(['api.omnisend.com/api/contacts' => Http::response(['ok' => true]), 'api.omnisend.com/api/events' => Http::response([], 429)]);
        $this->artisan('omnisend:flush')->assertSuccessful();
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Omnisend-API-Key test-key') && $r->hasHeader('Omnisend-Version', '2026-03-15'));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/events') && $r['eventName'] === 'order paid' && $r['contact']['email'] === $u->email);
        $this->assertNotNull(OmnisendOutbox::query()->where('kind', 'contact')->value('sent_at'));
        $ev = OmnisendOutbox::query()->where('kind', 'event')->first();
        $this->assertNull($ev->sent_at);
        $this->assertSame(1, $ev->attempts); // will retry later
    }

    public function test_nothing_is_recorded_without_an_api_key(): void
    {
        config(['services.omnisend.key' => null]);
        app(Omnisend::class)->event($this->player(), Omnisend::SIGNED_UP);
        $this->assertSame(0, OmnisendOutbox::query()->count());
    }

    public function test_closing_alerts_at_48_and_24_hours_once_each(): void
    {
        $this->player();
        $c = $this->comp(['closes_at' => now()->addHours(47)]);
        $this->artisan('ctv:closing-alerts');
        $this->artisan('ctv:closing-alerts');
        $this->assertSame(1, OmnisendOutbox::query()->where('event_name', Omnisend::DROP_CLOSING)->count());
        $this->travel(24)->hours();
        $this->artisan('ctv:closing-alerts');
        $hours = OmnisendOutbox::query()->where('event_name', Omnisend::DROP_CLOSING)->get()->map(fn ($r) => $r->payload['properties']['hours_left'])->all();
        $this->assertSame([48, 24], $hours);
    }

    public function test_sms_opt_in_needs_a_valid_mobile(): void
    {
        $u = $this->player();
        $this->actingAs($u)->putJson('/api/account/profile', ['sms_opt_in' => true])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->actingAs($u)->putJson('/api/account/profile', ['sms_opt_in' => true, 'phone' => '07700 900123'])->assertOk();
        $this->assertNotNull($u->fresh()->sms_consent_at);
    }

    public function test_demo_accounts_never_reach_omnisend(): void
    {
        $demo = $this->player(['email' => 'player@example.com']);
        app(Omnisend::class)->event($demo, Omnisend::ORDER_PAID, []);
        app(Omnisend::class)->syncContact($demo);
        $this->assertSame(0, OmnisendOutbox::query()->count());
    }

    public function test_test_command_sends_every_event(): void
    {
        Http::fake(['api.omnisend.com/*' => Http::response([])]);
        $u = $this->player(['marketing_opt_in' => false]);
        $this->artisan('omnisend:test', ['email' => $u->email])->assertSuccessful();
        Http::assertSentCount(12); // 1 contact + 11 events
    }
}
