<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\DiscountCode;
use App\Models\InstantWin;
use App\Models\Order;
use App\Models\PrizeClaim;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\OrderConfirmed;
use App\Notifications\ResetPassword;
use App\Services\CheckoutService;
use App\Services\DrawService;
use App\Services\EntryService;
use App\Services\VerityBridge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use RaffleLabs\Verity\Facades\Verity;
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
            // Published over 3 days ago, so the no-early-close rule (terms 7.2) doesn't block test draws.
            'status' => 'live', 'published_at' => now()->subDays(4), 'opens_at' => now()->subDays(4), 'closes_at' => now()->addDays(3),
            'skill_question' => 'Q?', 'skill_options' => ['A', 'B', 'C'], 'skill_answer' => 0,
        ]);
    }

    private function player(array $o = []): User
    {
        $u = User::create(['name' => 'P', 'email' => uniqid().'@x.com', 'password' => 'password', 'date_of_birth' => '1990-01-01']);
        $u->forceFill($o)->save();

        return $u->refresh();
    }

    private function buy(User $u, Competition $c, int $qty, int $answer = 0, bool $wallet = false)
    {
        return $this->actingAs($u)->postJson('/api/checkout', ['items' => [['competition_id' => $c->id, 'quantity' => $qty, 'skill_answer' => $answer]], 'agree' => true, 'allocate_now' => true, 'use_wallet' => $wallet]);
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
        $this->actingAs($u)->postJson('/api/checkout', ['items' => [['competition_id' => $c->id, 'quantity' => 1]], 'agree' => true, 'allocate_now' => true])->assertStatus(422)->assertJsonValidationErrors('items.0.skill_answer');
        $this->actingAs($u)->postJson('/api/checkout', ['items' => [['competition_id' => $c->id, 'quantity' => 1, 'skill_answer' => 0]], 'agree' => false, 'allocate_now' => true])->assertStatus(422)->assertJsonValidationErrors('agree');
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

        $c->update(['status' => 'closed']);
        app(DrawService::class)->prepare($c);
        $draw = app(DrawService::class)->run($c);
        $this->assertSame(1, $draw->entries_count);
        $this->assertSame($right->id, $draw->winningTicket->user_id);
        $this->assertSame(hash('sha256', $draw->seed), $draw->seed_hash);
    }

    public function test_site_credit_must_be_paired_with_a_paid_ticket(): void
    {
        $c = $this->comp(['type' => 'rapid', 'price_pence' => 149, 'bundles' => []]);
        $u = $this->player(['wallet_pence' => 1000]);
        // One ticket: credit can't pay for it on its own, so it all goes to card and no credit is used.
        $one = $this->buy($u, $c, 1, 0, true)->assertOk();
        $this->assertSame(0, $one->json('order.wallet_pence'));
        $this->assertSame(149, $one->json('order.total_pence'));
        $this->assertSame(1000, $u->fresh()->wallet_pence);
        // Three tickets (£4.47): credit covers two, one ticket (£1.49) is paid by card. Never a £0.00 order.
        $three = $this->buy($u, $c, 3, 0, true)->assertOk();
        $this->assertSame(298, $three->json('order.wallet_pence'));
        $this->assertSame(149, $three->json('order.total_pence'));
        $this->assertSame('pending', $three->json('order.status'));
        $this->assertSame(1000 - 298, $u->fresh()->wallet_pence);
        $this->postJson('/api/basket/quote', ['items' => [['competition_id' => $c->id, 'quantity' => 3]], 'use_wallet' => true], ['Authorization' => 'Bearer '.$u->createToken('t')->plainTextToken])
            ->assertOk()->assertJsonPath('min_cash_with_credit_pence', 149);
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
        Storage::fake('local');
        $c = $this->comp();
        $u = $this->player();
        $this->pay($u, $this->buy($u, $c, 1)->json('order.reference'));
        $claim = PrizeClaim::create(['user_id' => $u->id, 'competition_id' => $c->id, 'ticket_id' => Ticket::first()->id, 'source' => 'main', 'prize_name' => 'PC']);

        $this->actingAs($u)->post("/api/account/claims/{$claim->id}/photo", ['photo' => UploadedFile::fake()->image('win.jpg', 800, 600)], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('claim.photo_status', 'pending');

        $admin = $this->player(['is_admin' => true]);
        $before = $u->fresh()->wallet_pence;
        $this->actingAs($admin)->postJson("/api/admin/claims/{$claim->id}/photo", ['decision' => 'approve'])->assertOk()->assertJsonPath('claim.photo_status', 'approved');
        $this->assertSame($before + 150, $u->fresh()->wallet_pence);
        // A second click (or second admin) can't pay the reward again.
        $this->actingAs($admin)->postJson("/api/admin/claims/{$claim->id}/photo", ['decision' => 'approve'])->assertStatus(422);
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

    public function test_tickets_are_held_while_another_player_pays(): void
    {
        config(['services.payment_gateway' => 'fake']);
        $c = $this->comp(['max_tickets' => 5, 'bundles' => []]);
        $a = $this->player();
        $b = $this->player();
        $this->buy($a, $c, 4)->assertOk(); // pending, holds 4
        $this->buy($b, $c, 2)->assertStatus(422)->assertJsonValidationErrors('items.0');
        $this->buy($b, $c, 1)->assertOk();
    }

    public function test_wallet_credit_is_reserved_at_checkout_and_returned_on_cancel(): void
    {
        $c = $this->comp();
        $u = $this->player(['wallet_pence' => 500]);
        $ref = $this->buy($u, $c, 3, 0, true)->assertOk()->json('order.reference'); // £9.99, £5 credit
        $this->assertSame(0, $u->fresh()->wallet_pence);
        $this->actingAs($u)->postJson("/api/orders/$ref/confirm", ['status' => 'cancelled'])->assertJsonPath('order.status', 'cancelled');
        $this->assertSame(500, $u->fresh()->wallet_pence);
    }

    public function test_late_payment_for_sold_out_drop_is_flagged_for_refund(): void
    {
        $c = $this->comp(['max_tickets' => 2, 'bundles' => []]);
        $a = $this->player();
        $b = $this->player();
        $refA = $this->buy($a, $c, 2)->json('order.reference');
        $this->artisan('ctv:expire-orders', ['--minutes' => 0]); // A abandons, hold released
        $this->assertSame('expired', Order::query()->where('reference', $refA)->value('status'));
        $this->pay($b, $this->buy($b, $c, 2)->json('order.reference'))->assertJsonPath('order.status', 'paid');
        // A's payment lands late: no tickets left.
        $this->pay($a, $refA)->assertJsonPath('order.status', 'refund_due');
        app(CheckoutService::class)->fulfil(Order::query()->where('reference', $refA)->first(), 'LATE'); // repeat webhook is a no-op
        $this->assertSame('refund_due', Order::query()->where('reference', $refA)->value('status'));
        $this->assertSame(2, Ticket::query()->count());
    }

    public function test_duplicate_basket_lines_cannot_bypass_per_player_cap(): void
    {
        $c = $this->comp(['max_per_user' => 5, 'bundles' => []]);
        $u = $this->player();
        $this->actingAs($u)->postJson('/api/checkout', ['items' => [['competition_id' => $c->id, 'quantity' => 4, 'skill_answer' => 0], ['competition_id' => $c->id, 'quantity' => 4, 'skill_answer' => 0]], 'agree' => true, 'allocate_now' => true])->assertStatus(422);
    }

    public function test_draw_runs_on_verity_and_is_publicly_verifiable(): void
    {
        $c = $this->comp();
        $u = $this->player();
        $this->pay($u, $this->buy($u, $c, 2)->json('order.reference'));
        $c->refresh();
        $this->assertNotNull($c->verity_ref, 'published to Verity at first sale');
        $this->assertSame(64, strlen($c->draw->seed_hash), 'seed commitment published before the draw');
        $this->assertNull($c->draw->seed);

        $admin = $this->player(['is_admin' => true]);
        $draft = $this->comp(['status' => 'draft']);
        $this->actingAs($admin)->postJson("/api/admin/competitions/{$draft->id}/draw/run")->assertStatus(422);

        // "Run draw" closes the live drop now and draws on the committed round (local beacon in tests).
        $r = $this->actingAs($admin)->postJson("/api/admin/competitions/{$c->id}/draw/run")->assertOk();
        $r->assertJsonPath('draw.entries', 2)->assertJsonPath('draw.verity_ref', $c->verity_ref);
        $c->refresh();
        $this->assertSame('drawn', $c->status);
        $this->assertSame(hash('sha256', hex2bin($c->draw->seed)) === $c->draw->seed_hash || hash('sha256', $c->draw->seed) === $c->draw->seed_hash, true, 'revealed seed matches the commitment');
        $this->assertSame($u->id, $c->draw->winningTicket->user_id);
        // The winner's claim opens when the win is announced, not at the draw.
        $this->assertSame(0, PrizeClaim::query()->where('competition_id', $c->id)->where('source', 'main')->count());
        $this->actingAs($admin)->postJson("/api/admin/competitions/{$c->id}/draw/announce")->assertOk();
        $this->assertSame(1, PrizeClaim::query()->where('competition_id', $c->id)->where('source', 'main')->count());
        $this->actingAs($admin)->postJson("/api/admin/competitions/{$c->id}/draw/run")->assertStatus(422); // only once

        // The public verification record.
        $this->getJson('/api/verity/'.$c->verity_ref)->assertOk()->assertJsonPath('data.competition.ref', $c->verity_ref)->assertJsonPath('data.competition.status', 'drawn');
        $this->getJson('/api/verity/NOPE-123')->assertNotFound();
    }

    public function test_wrong_skill_answers_get_no_ticket_number_and_cannot_win(): void
    {
        $c = $this->comp(['type' => 'safe', 'max_tickets' => 10, 'bundles' => []]);
        app(EntryService::class)->seedInstantWins($c, [['name' => 'Mouse', 'count' => 1]]);
        app(VerityBridge::class)->ensurePublished($c);
        $u = $this->player();
        $this->pay($u, $this->buy($u, $c, 9, 2)->json('order.reference')); // 9 invalid entries
        $this->assertSame(9, Ticket::query()->where('competition_id', $c->id)->whereNull('number')->where('is_valid', false)->count());
        $this->assertNull(InstantWin::first()->ticket_id);
        $this->assertSame(0, Verity::competition($c->fresh()->verity_ref)->tickets_sold, 'never entered into the engine');
    }

    public function test_points_ignore_site_credit_spend(): void
    {
        $c = $this->comp();
        $u = $this->player(['wallet_pence' => 1000]);
        $this->pay($u, $this->buy($u, $c, 10, 0, true)->json('order.reference')); // £31.99 = £10 credit + £21.99 card
        $this->assertSame(2199, $u->fresh()->points);
    }

    public function test_close_command_and_password_reset(): void
    {
        Notification::fake();
        $c = $this->comp(['closes_at' => now()->subMinute()]);
        $this->artisan('ctv:close-competitions')->assertSuccessful();
        $this->assertSame('closed', $c->fresh()->status);

        $u = $this->player();
        $this->postJson('/api/auth/forgot-password', ['email' => $u->email])->assertOk();
        $this->postJson('/api/auth/forgot-password', ['email' => 'nobody@example.com'])->assertOk(); // no account probing
        Notification::assertSentTo($u, ResetPassword::class, function ($n) use ($u) {
            $this->postJson('/api/auth/reset-password', ['email' => $u->email, 'token' => $n->token, 'password' => 'newpass123', 'password_confirmation' => 'newpass123'])->assertOk();

            return true;
        });
        $this->postJson('/api/auth/login', ['email' => $u->email, 'password' => 'newpass123'])->assertOk();
    }

    public function test_order_confirmation_email_is_sent(): void
    {
        Notification::fake();
        $c = $this->comp();
        $u = $this->player();
        $this->pay($u, $this->buy($u, $c, 1)->json('order.reference'));
        Notification::assertSentTo($u, OrderConfirmed::class);
    }

    public function test_admin_settings_round_trip_keeps_every_field(): void
    {
        $admin = $this->player(['is_admin' => true]);
        $s = $this->actingAs($admin)->getJson('/api/admin/settings')->json('settings');
        $s['support_email'] = 'help@cybertechvaults.co.uk';
        $s['tiers'][1]['points'] = 3000;
        $s['winner_photo_credit_pence'] = 100;
        $this->actingAs($admin)->putJson('/api/admin/settings', ['settings' => $s])->assertOk();
        $after = $this->getJson('/api/settings')->json('settings');
        $this->assertSame('help@cybertechvaults.co.uk', $after['support_email']);
        $this->assertSame('Silver', $after['tiers'][1]['name']);
        $this->assertSame(3000, $after['tiers'][1]['points']);
        $this->assertCount(3, $after['tiers'][1]['perks']);
        $this->assertSame(100, $after['winner_photo_credit_pence']);
        $this->assertSame($s['stream_schedule'], $after['stream_schedule']);
    }

    public function test_admin_competition_round_trip_keeps_specs_and_options(): void
    {
        $admin = $this->player(['is_admin' => true]);
        $payload = ['type' => 'vault', 'title' => 'RT', 'status' => 'draft', 'price_pence' => 349, 'skill_question' => 'Q', 'skill_options' => ['A', 'B'], 'skill_answer' => 1,
            'specs' => [['k' => 'GPU', 'v' => 'TBC']], 'gallery' => ['/images/x.webp'], 'bundles' => [['qty' => 3, 'price_pence' => 999]]];
        $id = $this->actingAs($admin)->postJson('/api/admin/competitions', $payload)->assertCreated()->json('competition.id');
        $c = Competition::find($id);
        $this->assertSame([['k' => 'GPU', 'v' => 'TBC']], $c->specs);
        $this->assertSame(['A', 'B'], $c->skill_options);
        $this->assertSame(['/images/x.webp'], $c->gallery);
        $this->assertSame(999, $c->priceFor(3));
    }

    public function test_mail_outage_does_not_break_a_paid_order(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        $c = $this->comp();
        $u = $this->player();
        $this->pay($u, $this->buy($u, $c, 1)->json('order.reference'))->assertOk()->assertJsonPath('order.status', 'paid');
    }

    public function test_players_cannot_touch_other_players_data(): void
    {
        Storage::fake('local');
        $c = $this->comp();
        $owner = $this->player();
        $other = $this->player();
        $ref = $this->buy($owner, $c, 1)->json('order.reference');
        $this->pay($owner, $ref);
        $code = Ticket::query()->value('code');
        $claim = PrizeClaim::create(['user_id' => $owner->id, 'competition_id' => $c->id, 'ticket_id' => Ticket::first()->id, 'source' => 'main', 'prize_name' => 'PC']);

        $this->actingAs($other)->getJson("/api/orders/$ref")->assertNotFound();
        $this->actingAs($other)->postJson("/api/orders/$ref/confirm")->assertNotFound();
        $this->actingAs($other)->postJson("/api/tickets/$code/reveal")->assertNotFound();
        $this->actingAs($other)->postJson("/api/account/claims/{$claim->id}", ['delivery_address' => ['line1' => 'x', 'city' => 'x', 'postcode' => 'x']])->assertNotFound();
        $this->actingAs($other)->post("/api/account/claims/{$claim->id}/photo", ['photo' => UploadedFile::fake()->image('a.jpg', 800, 600)], ['Accept' => 'application/json'])->assertNotFound();
        $this->actingAs($other)->getJson("/api/admin/claims/{$claim->id}/id-document")->assertForbidden();
    }

    public function test_profile_cannot_escalate_privileges_or_balance(): void
    {
        $u = $this->player();
        $this->actingAs($u)->putJson('/api/account/profile', ['is_admin' => true, 'wallet_pence' => 99999, 'points' => 99999, 'tier' => 'gold', 'first_name' => 'Ok'])->assertOk();
        $u->refresh();
        $this->assertFalse($u->is_admin);
        $this->assertSame(0, $u->wallet_pence);
        $this->assertSame('bronze', $u->tier);
        $this->assertSame('Ok', $u->first_name);
    }

    public function test_photo_upload_rejects_non_images(): void
    {
        Storage::fake('local');
        $c = $this->comp();
        $u = $this->player();
        $this->pay($u, $this->buy($u, $c, 1)->json('order.reference'));
        $claim = PrizeClaim::create(['user_id' => $u->id, 'competition_id' => $c->id, 'ticket_id' => Ticket::first()->id, 'source' => 'main', 'prize_name' => 'PC']);
        $fake = UploadedFile::fake()->createWithContent('win.jpg', '<?php echo "pwned";');
        $this->actingAs($u)->post("/api/account/claims/{$claim->id}/photo", ['photo' => $fake], ['Accept' => 'application/json'])->assertStatus(422);
        $this->actingAs($u)->post("/api/account/claims/{$claim->id}/photo", ['photo' => UploadedFile::fake()->image('big.jpg', 800, 600)->size(11000)], ['Accept' => 'application/json'])->assertStatus(422);
        $this->actingAs($u)->post("/api/account/claims/{$claim->id}/photo", ['photo' => UploadedFile::fake()->create('shell.php', 1, 'application/x-php')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->actingAs($u)->post("/api/account/claims/{$claim->id}/photo", ['photo' => UploadedFile::fake()->image('ok.jpg', 800, 600)], ['Accept' => 'application/json'])->assertOk();
        Storage::disk('local')->assertExists($claim->fresh()->photo_path);
    }

    public function test_limited_discount_code_counts_unpaid_holds(): void
    {
        $c = $this->comp();
        DiscountCode::create(['code' => 'ONCE', 'type' => 'percent', 'value' => 10, 'max_uses' => 1, 'used' => 0, 'active' => true, 'min_basket_pence' => 0]);
        $send = fn ($u) => $this->actingAs($u)->postJson('/api/checkout', ['items' => [['competition_id' => $c->id, 'quantity' => 3, 'skill_answer' => 0]], 'discount_code' => 'once', 'agree' => true, 'allocate_now' => true]);
        $first = $send($this->player())->assertOk();
        $this->assertSame(99, $first->json('order.discount_pence')); // 10% of 999, rounded down
        $send($this->player())->assertStatus(422)->assertJsonValidationErrors('discount_code');
    }

    public function test_basket_size_and_merged_quantity_are_capped(): void
    {
        $c = $this->comp(['max_tickets' => null]);
        $u = $this->player();
        $this->actingAs($u)->postJson('/api/checkout', ['items' => array_fill(0, 51, ['competition_id' => $c->id, 'quantity' => 1, 'skill_answer' => 0]), 'agree' => true, 'allocate_now' => true])
            ->assertStatus(422)->assertJsonValidationErrors('items');
        $r = $this->actingAs($u)->postJson('/api/checkout', ['items' => array_fill(0, 3, ['competition_id' => $c->id, 'quantity' => 500, 'skill_answer' => 0]), 'agree' => true, 'allocate_now' => true])->assertOk();
        $this->assertSame(500 * 349, $r->json('order.subtotal_pence'));
    }

    public function test_draw_waits_for_players_still_paying_and_drawn_drops_take_no_late_entries(): void
    {
        $c = $this->comp();
        $paid = $this->buy($this->player(), $c, 3)->json('order.reference');
        $this->pay(Order::where('reference', $paid)->first()->user, $paid)->assertOk();
        $late = $this->player();
        $ref = $this->buy($late, $c, 1)->json('order.reference');

        $c->forceFill(['status' => 'closed'])->save();
        $draws = app(DrawService::class);
        $draws->prepare($c);
        try {
            $draws->run($c);
            $this->fail('Draw ran while a player was paying.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('still paying', $e->getMessage());
        }

        $this->travel((int) Setting::get('basket_hold_minutes') + 1)->minutes();
        $draws->run($c->fresh());
        $this->assertSame(3, $c->draw()->first()->entries_count);

        $this->pay($late, $ref)->assertOk()->assertJsonPath('order.status', 'refund_due');
        $this->assertSame(3, $c->tickets()->count());
    }

    public function test_card_payment_landing_after_hold_expired_is_still_recorded(): void
    {
        $c = $this->comp(['max_tickets' => 3]);
        $slow = $this->player(['wallet_pence' => 0]);
        $ref = $this->buy($slow, $c, 3)->json('order.reference');
        $this->artisan('ctv:expire-orders', ['--minutes' => 0])->assertSuccessful();
        $this->assertSame('expired', Order::where('reference', $ref)->value('status'));

        // Tickets still free: the late payment becomes a normal paid order.
        $this->pay($slow, $ref)->assertOk()->assertJsonPath('order.status', 'paid');
        $this->assertSame(3, $c->tickets()->count());

        // Drop now sold out: a second late payment is flagged for a card refund instead of vanishing.
        $other = $this->comp(['max_tickets' => 3]);
        $late = $this->player();
        $ref2 = $this->buy($late, $other, 3)->json('order.reference');
        $this->artisan('ctv:expire-orders', ['--minutes' => 0])->assertSuccessful();
        $this->pay($this->player(), $ref2)->assertNotFound(); // other players can't touch it
        $winner = $this->player();
        $this->pay($winner, $this->buy($winner, $other, 3)->json('order.reference'))->assertJsonPath('order.status', 'paid');
        $this->pay($late, $ref2)->assertOk()->assertJsonPath('order.status', 'refund_due');
    }

    public function test_instant_wins_are_unique_in_range_and_every_prize_is_reachable(): void
    {
        $c = $this->comp(['type' => 'safe', 'max_tickets' => 60, 'max_per_user' => null, 'bundles' => []]);
        app(EntryService::class)->seedInstantWins($c, [
            ['name' => '£5 credit', 'type' => 'credit', 'value_pence' => 500, 'count' => 20],
            ['name' => 'Headset', 'type' => 'physical', 'count' => 10],
        ]);
        $this->assertSame(30, InstantWin::where('competition_id', $c->id)->whereNull('ticket_number')->count(), 'winning numbers live only in the engine');

        // Sell the whole drop across several players: each prize lands on exactly one ticket.
        foreach (range(1, 6) as $_) {
            $u = $this->player();
            $this->pay($u, $this->buy($u, $c, 10)->json('order.reference'))->assertJsonPath('order.status', 'paid');
        }
        $wins = InstantWin::where('competition_id', $c->id)->get();
        $this->assertTrue($wins->every(fn ($w) => $w->ticket_id !== null), 'every prize was reachable');
        $this->assertCount(30, $wins->pluck('ticket_id')->unique());
        $this->assertTrue($wins->every(fn ($w) => $w->ticket_number >= 1 && $w->ticket_number <= 60));
        foreach ($wins as $w) {
            $this->assertSame($w->ticket_number, Ticket::find($w->ticket_id)->number);
        }
        $this->assertSame(60, $c->tickets()->count());
    }

    public function test_admin_can_add_an_https_replay_link_only_after_the_draw(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $c = $this->comp(['max_tickets' => 3]);
        $u = $this->player();
        $this->pay($u, $this->buy($u, $c, 3)->json('order.reference'));
        $url = "/api/admin/competitions/{$c->id}/draw/replay";
        $this->actingAs($admin)->postJson($url, ['replay_url' => 'https://youtu.be/x'])->assertStatus(422);
        $c->forceFill(['status' => 'closed'])->save();
        app(DrawService::class)->prepare($c);
        app(DrawService::class)->run($c->fresh());
        $this->actingAs($admin)->postJson($url, ['replay_url' => 'javascript:alert(1)'])->assertStatus(422);
        $this->actingAs($admin)->postJson($url, ['replay_url' => 'https://youtu.be/x'])->assertOk()->assertJsonPath('draw.replay_url', 'https://youtu.be/x');
        $this->actingAs($u)->postJson($url, ['replay_url' => null])->assertForbidden();
    }
}
