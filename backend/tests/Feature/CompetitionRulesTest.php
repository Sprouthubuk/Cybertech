<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Order;
use App\Models\PrizeClaim;
use App\Models\Ticket;
use App\Models\User;
use App\Services\CheckoutService;
use App\Services\DrawService;
use App\Services\EntryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CompetitionRulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.payment_gateway' => 'fake']);
    }

    private function comp(array $o = []): Competition
    {
        return Competition::create($o + [
            'type' => 'vault', 'slug' => 'c-'.uniqid(), 'title' => 'Test Vault', 'price_pence' => 349, 'max_tickets' => 2000,
            'bundles' => [['qty' => 3, 'price_pence' => 999], ['qty' => 5, 'price_pence' => 1649], ['qty' => 10, 'price_pence' => 3199]],
            'status' => 'live', 'opens_at' => now()->subDay(), 'closes_at' => now()->addDays(3),
            'skill_question' => 'Q?', 'skill_options' => ['A', 'B', 'C'], 'skill_answer' => 0,
        ]);
    }

    private function player(array $o = []): User
    {
        $u = User::create(['name' => 'P', 'email' => uniqid().'@x.com', 'password' => 'password', 'date_of_birth' => '1990-01-01']);
        $u->forceFill($o)->save();
        return $u;
    }

    private function buy(User $u, Competition $c, int $qty, int $answer = 0, bool $wallet = false)
    {
        return $this->actingAs($u)->postJson('/api/checkout', ['items' => [['competition_id' => $c->id, 'quantity' => $qty, 'skill_answer' => $answer]], 'agree' => true, 'use_wallet' => $wallet]);
    }

    private function pay(User $u, string $ref)
    {
        return $this->actingAs($u)->postJson("/api/orders/$ref/confirm", ['status' => 'success']);
    }

    public function test_bundle_prices_match_the_agreed_table(): void
    {
        $c = $this->comp();
        $this->assertSame(349, $c->priceFor(1));
        $this->assertSame(999, $c->priceFor(3));
        $this->assertSame(1649, $c->priceFor(5));
        $this->assertSame(3199, $c->priceFor(10));
        $this->assertSame(7 * 349, $c->priceFor(7));
    }

    public function test_checkout_needs_skill_answer_and_terms(): void
    {
        $c = $this->comp();
        $u = $this->player();
        $this->actingAs($u)->postJson('/api/checkout', ['items' => [['competition_id' => $c->id, 'quantity' => 1]], 'agree' => true])->assertStatus(422)->assertJsonValidationErrors('items.0.skill_answer');
        $this->actingAs($u)->postJson('/api/checkout', ['items' => [['competition_id' => $c->id, 'quantity' => 1, 'skill_answer' => 0]], 'agree' => false])->assertStatus(422)->assertJsonValidationErrors('agree');
    }

    public function test_paid_order_issues_random_unique_encrypted_tickets(): void
    {
        $c = $this->comp();
        $u = $this->player();
        $ref = $this->buy($u, $c, 10)->assertOk()->json('order.reference');
        $this->pay($u, $ref)->assertOk()->assertJsonPath('order.status', 'paid')->assertJsonCount(10, 'order.tickets');
        $codes = Ticket::query()->pluck('code');
        $this->assertCount(10, $codes->unique());
        $this->assertMatchesRegularExpression('/^CTV-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}$/', $codes->first());
        // Paying twice must not issue tickets twice.
        $this->pay($u, $ref);
        $this->assertSame(10, Ticket::query()->count());
    }

    public function test_wrong_skill_answer_entries_are_invalid_and_excluded_from_draw(): void
    {
        $c = $this->comp();
        $wrong = $this->player();
        $right = $this->player();
        $this->pay($wrong, $this->buy($wrong, $c, 5, 2)->json('order.reference'));
        $this->pay($right, $this->buy($right, $c, 1, 0)->json('order.reference'));
        $this->assertSame(5, Ticket::query()->where('user_id', $wrong->id)->where('is_valid', false)->count());

        $draw = app(DrawService::class)->run($c);
        $this->assertSame(1, $draw->entries_count);
        $this->assertSame($right->id, $draw->winningTicket->user_id);
        $this->assertSame(hash('sha256', $draw->seed), $draw->seed_hash);
    }

    public function test_minimum_basket_of_2_99_when_using_site_credit(): void
    {
        $c = $this->comp(['type' => 'rapid', 'price_pence' => 149, 'bundles' => []]);
        $u = $this->player(['wallet_pence' => 1000]);
        $this->buy($u, $c, 1, 0, true)->assertStatus(422)->assertJsonValidationErrors('use_wallet');
        $this->buy($u, $c, 2, 0, true)->assertStatus(422); // £2.98 is under £2.99
        $this->buy($u, $c, 3, 0, true)->assertOk()->assertJsonPath('order.status', 'paid'); // £4.47 fully covered by credit
        $this->assertSame(1000 - 447, $u->fresh()->wallet_pence);
    }

    public function test_early_access_for_silver_and_gold_only(): void
    {
        $c = $this->comp(['opens_at' => now()->addHours(10), 'early_access_hours' => 24]);
        $bronze = $this->player();
        $silver = $this->player(['tier' => 'silver', 'points' => 3000]);
        $this->buy($bronze, $c, 1)->assertStatus(422);
        $this->buy($silver, $c, 1)->assertOk();
        $this->actingAs($bronze)->getJson("/api/competitions/{$c->slug}")->assertJsonPath('competition.block', 'locked');
    }

    public function test_gold_only_drop(): void
    {
        $c = $this->comp(['gold_only' => true]);
        $this->buy($this->player(['tier' => 'silver']), $c, 1)->assertStatus(422);
        $this->buy($this->player(['tier' => 'gold', 'points' => 10000]), $c, 1)->assertOk();
    }

    public function test_points_and_tier_bonuses(): void
    {
        $c = $this->comp(['max_per_user' => null]);
        $u = $this->player();
        $this->pay($u, $this->buy($u, $c, 10)->json('order.reference')); // £31.99 -> 3199 points
        $u->refresh();
        $this->assertSame(3199, $u->points);
        $this->assertSame('silver', $u->tier);
        $this->assertSame(200, $u->wallet_pence); // +£2 Silver bonus
    }

    public function test_instant_win_is_hidden_until_keycard_is_scratched(): void
    {
        $c = $this->comp(['type' => 'safe', 'max_tickets' => 3, 'bundles' => []]);
        app(EntryService::class)->seedInstantWins($c, [['name' => '£10 site credit', 'type' => 'credit', 'value_pence' => 1000, 'count' => 1], ['name' => 'Xbox Controller', 'count' => 1]]);
        $u = $this->player();
        $order = $this->pay($u, $this->buy($u, $c, 3)->json('order.reference'))->json('order');
        $this->assertNull(collect($order['tickets'])->firstWhere('instant_win', '!=', null));
        $this->assertSame(1000, $u->fresh()->wallet_pence); // credit prize paid on issue (no tier bonus at £5.97)
        $this->assertSame(1, PrizeClaim::query()->where('source', 'instant')->count());

        $won = Ticket::query()->whereNotNull('instant_win_id')->first();
        $this->actingAs($u)->postJson("/api/tickets/{$won->code}/reveal")->assertOk()->assertJsonPath('ticket.revealed', true)->assertJsonStructure(['ticket' => ['instant_win' => ['prize_name']]]);
    }

    public function test_winner_photo_approval_pays_credit(): void
    {
        Storage::fake('public');
        $c = $this->comp();
        $u = $this->player();
        $this->pay($u, $this->buy($u, $c, 1)->json('order.reference'));
        $claim = PrizeClaim::create(['user_id' => $u->id, 'competition_id' => $c->id, 'ticket_id' => Ticket::first()->id, 'source' => 'main', 'prize_name' => 'PC']);

        $this->actingAs($u)->post("/api/account/claims/{$claim->id}/photo", ['photo' => UploadedFile::fake()->image('win.jpg')], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('claim.photo_status', 'pending');

        $admin = $this->player(['is_admin' => true]);
        $before = $u->fresh()->wallet_pence;
        $this->actingAs($admin)->postJson("/api/admin/claims/{$claim->id}/photo", ['decision' => 'approve'])->assertOk()->assertJsonPath('claim.photo_status', 'approved');
        $this->assertSame($before + 150, $u->fresh()->wallet_pence);
    }

    public function test_free_draw_is_uncapped_and_one_per_account(): void
    {
        $c = $this->comp(['type' => 'free', 'price_pence' => 0, 'max_tickets' => null, 'bundles' => []]);
        $u = $this->player();
        $this->actingAs($u)->postJson('/api/free-entry', ['competition_id' => $c->id, 'skill_answer' => 0, 'agree' => true])->assertCreated();
        $this->actingAs($u)->postJson('/api/free-entry', ['competition_id' => $c->id, 'skill_answer' => 0, 'agree' => true])->assertStatus(422);
        $this->actingAs($this->player())->postJson('/api/free-entry', ['competition_id' => $c->id, 'agree' => true])->assertStatus(422)->assertJsonValidationErrors('skill_answer');
    }

    public function test_monthly_spend_limit_and_self_exclusion(): void
    {
        $c = $this->comp();
        $this->buy($this->player(['monthly_limit_pence' => 500]), $c, 3)->assertStatus(422)->assertJsonValidationErrors('limit');
        $this->buy($this->player(['self_excluded_until' => now()->addMonth()]), $c, 1)->assertStatus(422)->assertJsonValidationErrors('account');
    }

    public function test_registration_requires_uk_dob_and_18_plus(): void
    {
        $base = ['first_name' => 'A', 'last_name' => 'B', 'username' => 'abc', 'email' => 'a@b.com', 'password' => 'password1', 'agree' => true];
        $this->postJson('/api/auth/register', $base + ['date_of_birth' => '2001-01-01'])->assertStatus(422)->assertJsonValidationErrors('date_of_birth');
        $this->postJson('/api/auth/register', $base + ['date_of_birth' => now()->subYears(17)->format('d/m/Y')])->assertStatus(422);
        $this->postJson('/api/auth/register', $base + ['date_of_birth' => '14/03/1994'])->assertCreated()->assertJsonStructure(['token']);
    }

    public function test_admin_routes_are_protected(): void
    {
        $this->actingAs($this->player())->getJson('/api/admin/dashboard')->assertForbidden();
        $this->actingAs($this->player(['is_admin' => true]))->getJson('/api/admin/dashboard')->assertOk();
    }
}
