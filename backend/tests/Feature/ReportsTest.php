<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Order;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Reports\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportsTest extends TestCase
{
    use RefreshDatabase;

    private static int $n = 0;
    private User $admin;
    private Competition $comp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::create(['name' => 'A', 'first_name' => 'A', 'last_name' => 'D', 'email' => 'admin@mail.co.uk', 'password' => 'password', 'date_of_birth' => '1990-01-01']);
        $this->admin->forceFill(['is_admin' => true])->save();
        $this->comp = Competition::create([
            'type' => 'vault', 'slug' => 'v1', 'title' => 'PS5 Drop', 'price_pence' => 200, 'max_tickets' => 100, 'status' => 'live',
            'opens_at' => now()->subDays(5), 'closes_at' => now()->addDays(3), 'prize_cost_pence' => 30000,
            'skill_question' => 'Q?', 'skill_options' => ['A', 'B'], 'skill_answer' => 0,
        ]);
    }

    private function buy(string $email, int $qty, ?string $when = null, ?string $source = null, bool $correct = true): Order
    {
        $u = User::query()->firstOrCreate(['email' => $email], ['name' => 'P', 'first_name' => 'P', 'last_name' => 'L', 'username' => 'u'.substr(md5($email), 0, 8), 'password' => 'password', 'date_of_birth' => '1990-01-01']);
        $o = Order::create(['user_id' => $u->id, 'reference' => 'CTV-'.strtoupper(substr(md5(uniqid()), 0, 8)), 'subtotal_pence' => $qty * 200, 'discount_pence' => 0, 'wallet_pence' => 0,
            'total_pence' => $qty * 200, 'status' => 'paid', 'gateway' => 'cashflows', 'card_route' => 'any', 'source' => $source]);
        $o->forceFill(['paid_at' => $when ? now()->modify($when) : now()])->save();
        $o->items()->create(['competition_id' => $this->comp->id, 'quantity' => $qty, 'line_pence' => $qty * 200, 'skill_answer' => $correct ? 0 : 1, 'skill_correct' => $correct]);
        for ($i = 0; $i < $qty; $i++) Ticket::create(['competition_id' => $this->comp->id, 'user_id' => $u->id, 'order_id' => $o->id, 'number' => ++self::$n, 'code' => 'c'.self::$n, 'is_valid' => $correct]);
        return $o;
    }

    public function test_every_report_runs_and_exports(): void
    {
        $this->buy('a@mail.co.uk', 3, null, 'tiktok');
        $this->buy('a@mail.co.uk', 2, '-1 day', 'tiktok');
        $this->buy('b@mail.co.uk', 5, '-40 days', null, false);
        foreach (array_keys(ReportService::TYPES) as $type) {
            $r = $this->actingAs($this->admin)->getJson("/api/admin/reports/{$type}")->assertOk()->json();
            $this->assertNotEmpty($r['summary'], $type);
            foreach ($r['tables'] as $key => $t) {
                $this->actingAs($this->admin)->get("/api/admin/reports/{$type}/export/{$key}")->assertOk();
            }
        }
    }

    public function test_sales_figures_and_previous_period(): void
    {
        $this->buy('a@mail.co.uk', 3);
        $this->buy('b@mail.co.uk', 2, '-2 days');
        $this->buy('c@mail.co.uk', 4, '-35 days'); // previous 30-day period
        $r = $this->actingAs($this->admin)->getJson('/api/admin/reports/sales')->json();
        $k = collect($r['summary'])->keyBy('key');
        $this->assertSame(1000, $k['gross']['value']);
        $this->assertSame(800, $k['gross']['prev']);
        $this->assertSame(2, $k['orders']['value']);
        $this->assertSame(5, $k['tickets']['value']);
        $this->assertSame(500, $k['aov']['value']);
    }

    public function test_drop_profit_uses_prize_cost_and_fees(): void
    {
        \App\Models\Setting::put('card_fee_percent', 2);
        $this->buy('a@mail.co.uk', 100);
        $row = collect($this->actingAs($this->admin)->getJson('/api/admin/reports/drops')->json('tables.drops.rows'))->firstWhere('title', 'PS5 Drop');
        $this->assertSame(20000, $row['revenue_total']);
        $this->assertEquals(100, $row['sell_through']);
        $this->assertSame(20000 - 30000 - 400, $row['profit']); // a loss is shown as a loss
    }

    public function test_sources_and_wrong_answers(): void
    {
        $this->buy('a@mail.co.uk', 2, null, 'tiktok');
        $this->buy('b@mail.co.uk', 1, null, null, false);
        $src = collect($this->actingAs($this->admin)->getJson('/api/admin/reports/marketing')->json('tables.sources.rows'))->keyBy('source');
        $this->assertSame(400, $src['tiktok']['revenue']);
        $wrong = collect($this->actingAs($this->admin)->getJson('/api/admin/reports/compliance')->json('tables.wrong.rows'))->firstWhere('drop', 'PS5 Drop');
        $this->assertSame(1, $wrong['wrong']);
    }

    public function test_players_cannot_see_reports_and_prize_cost_stays_private(): void
    {
        $p = User::create(['name' => 'P', 'first_name' => 'P', 'last_name' => 'L', 'email' => 'p@mail.co.uk', 'password' => 'password', 'date_of_birth' => '1990-01-01']);
        $this->actingAs($p)->getJson('/api/admin/reports/sales')->assertForbidden();
        $this->actingAs($p)->get('/api/admin/reports/sales/export/by_period')->assertForbidden();
        $this->assertStringNotContainsString('prize_cost', $this->getJson('/api/competitions/v1')->getContent());
    }

    public function test_checkout_and_signup_record_their_source(): void
    {
        $this->postJson('/api/auth/register', ['first_name' => 'S', 'last_name' => 'L', 'username' => 'srcuser', 'email' => 's@mail.co.uk', 'password' => 'password123',
            'date_of_birth' => '01/01/1990', 'agree' => true, 'source' => 'TikTok', 'campaign' => 'teaser-1'])->assertCreated();
        $u = User::query()->where('email', 's@mail.co.uk')->sole();
        $this->assertSame('tiktok', $u->source);
        $this->assertSame('teaser-1', $u->campaign);
    }

    public function test_dashboard_periods_and_attention_list(): void
    {
        $this->buy('a@mail.co.uk', 2);
        $o = $this->buy('b@mail.co.uk', 1);
        $o->forceFill(['status' => 'refund_due'])->save();
        foreach (['today', '7d', '30d'] as $p) {
            $d = $this->actingAs($this->admin)->getJson('/api/admin/dashboard?period='.$p)->assertOk()->json();
            $this->assertSame(400, collect($d['kpis'])->firstWhere('key', 'gross')['value']);
        }
        $att = collect($d['attention']);
        $this->assertSame(1, $att->firstWhere('level', 'critical')['count']);
        $this->assertTrue($att->contains(fn ($a) => str_contains($a['label'], 'without a prize cost')) === false); // this drop has one
    }
}
