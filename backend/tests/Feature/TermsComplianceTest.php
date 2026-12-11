<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\User;
use App\Services\DrawService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\TestCase;

/** Rules from Sprintlaw's competition terms (v1.1) that the site enforces. */
class TermsComplianceTest extends TestCase
{
    use RefreshDatabase;

    private function comp(array $attrs = []): Competition
    {
        return Competition::query()->create($attrs + [
            'type' => 'rapid', 'slug' => 'c-'.uniqid(), 'title' => 'Test drop', 'price_pence' => 100, 'max_tickets' => 10,
            'status' => 'live', 'opens_at' => now()->subDay(), 'closes_at' => now()->addDays(5),
            'skill_question' => 'Q?', 'skill_options' => ['A', 'B', 'C'], 'skill_answer' => 1,
        ]);
    }

    public function test_publishing_records_when_a_drop_first_went_live(): void
    {
        $c = $this->comp(['status' => 'draft', 'opens_at' => null]);
        $this->assertNull($c->published_at);
        $c->update(['status' => 'live']);
        $first = $c->fresh()->published_at;
        $this->assertNotNull($first);
        $this->travel(2)->days();
        $c->update(['status' => 'closed']);
        $c->update(['status' => 'live']);
        $this->assertTrue($c->fresh()->published_at->equalTo($first));
    }

    public function test_a_drop_cannot_be_drawn_early_within_three_days_of_publishing(): void
    {
        $c = $this->comp(['opens_at' => now()->subHours(2)]);
        $this->assertTrue($c->earliestCloseAt()->greaterThan(now()->addDays(2)));
        try {
            app(DrawService::class)->run($c);
            $this->fail('Draw should have been refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('within 3 days', $e->getMessage());
        }
    }

    public function test_early_access_counts_as_first_published(): void
    {
        $c = $this->comp(['opens_at' => now()->addHours(10), 'early_access_hours' => 24]);
        // Published now, early access opened 14 hours ago: the later of the two is now.
        $this->assertEqualsWithDelta(now()->addDays(3)->timestamp, $c->earliestCloseAt()->timestamp, 5);
    }

    public function test_checkout_needs_the_allocate_now_confirmation(): void
    {
        $u = User::factory()->create(['date_of_birth' => '1990-01-01']);
        $c = $this->comp();
        $this->actingAs($u)->postJson('/api/checkout', ['items' => [['competition_id' => $c->id, 'quantity' => 1, 'skill_answer' => 1]], 'agree' => true])
            ->assertStatus(422)->assertJsonValidationErrors('allocate_now');
    }

    public function test_correct_answer_is_published_only_after_closing(): void
    {
        $c = $this->comp();
        $this->getJson("/api/competitions/{$c->slug}")->assertOk()->assertJsonPath('competition.skill_correct_answer', null);
        $c->update(['status' => 'closed']);
        $this->getJson("/api/competitions/{$c->slug}")->assertOk()->assertJsonPath('competition.skill_correct_answer', 'B');
    }

    public function test_a_player_can_close_their_account(): void
    {
        $u = User::factory()->create(['password' => Hash::make('secret123'), 'marketing_opt_in' => true]);
        $token = $u->createToken('web')->plainTextToken;
        $this->withToken($token)->postJson('/api/account/close', ['password' => 'wrong', 'confirm' => 'CLOSE'])->assertStatus(422);
        $this->withToken($token)->postJson('/api/account/close', ['password' => 'secret123', 'confirm' => 'CLOSE'])->assertOk();
        $u->refresh();
        $this->assertNotNull($u->closed_at);
        $this->assertFalse((bool) $u->marketing_opt_in);
        $this->assertSame(0, $u->tokens()->count());
        $this->assertNotNull($u->isBlockedFromPlay());
        $this->postJson('/api/auth/login', ['email' => $u->email, 'password' => 'secret123'])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true, 'admin_role' => 'owner']);
    }

    /** What the admin form sends when saving a drop, with some fields changed. */
    private function form(Competition $c, array $change): array
    {
        return $change + [
            'type' => $c->type, 'title' => $c->title, 'price_pence' => $c->price_pence, 'max_tickets' => $c->max_tickets,
            'status' => $c->status, 'closes_at' => $c->closes_at?->toIso8601String(), 'draw_at' => $c->draw_at?->toIso8601String(),
            'skill_question' => $c->skill_question, 'skill_options' => $c->skill_options, 'skill_answer' => $c->skill_answer,
        ];
    }

    public function test_gold_only_drops_must_be_free_draws(): void
    {
        $c = $this->comp(['status' => 'draft', 'opens_at' => null]);
        $this->actingAs($this->admin())->putJson("/api/admin/competitions/{$c->id}", $this->form($c, ['gold_only' => true]))
            ->assertStatus(422)->assertJsonValidationErrors('gold_only');
    }

    /** Terms v1.1, 5.2(d): every paid drop shows a postal entry cut-off, never more than 24 hours before the close. */
    public function test_postal_cutoff_defaults_to_a_day_before_the_close_and_stays_within_it(): void
    {
        $c = $this->comp(['status' => 'draft', 'opens_at' => null]);
        $this->assertTrue($c->postalCutoffAt()->equalTo($c->closes_at->copy()->subDay()));
        $admin = $this->admin();
        $url = "/api/admin/competitions/{$c->id}";
        $this->actingAs($admin)->putJson($url, $this->form($c, ['postal_cutoff_at' => $c->closes_at->copy()->subHours(48)->toIso8601String()]))
            ->assertStatus(422)->assertJsonValidationErrors('postal_cutoff_at');
        $this->actingAs($admin)->putJson($url, $this->form($c, ['postal_cutoff_at' => $c->closes_at->copy()->addHour()->toIso8601String()]))
            ->assertStatus(422)->assertJsonValidationErrors('postal_cutoff_at');
        $own = $c->closes_at->copy()->subHours(12)->startOfMinute();
        $this->actingAs($admin)->putJson($url, $this->form($c, ['postal_cutoff_at' => $own->toIso8601String()]))->assertOk();
        $this->assertTrue($c->fresh()->postalCutoffAt()->equalTo($own));
        // players see it on the drop's page
        $live = $this->comp();
        $this->getJson("/api/competitions/{$live->slug}")->assertJsonPath('competition.postal_cutoff_at', $live->closes_at->copy()->subDay()->toIso8601String());
    }

    public function test_tier_bonus_credit_expires_like_other_site_credit(): void
    {
        $u = User::factory()->create();
        $tx = app(\App\Services\WalletService::class)->adjust($u, 200, 'tier_bonus', 'Silver clearance unlocked');
        $this->assertNotNull($tx->expires_at);
        $this->assertEqualsWithDelta(now()->addDays(28)->timestamp, $tx->expires_at->timestamp, 5);
    }

    public function test_changing_the_draw_time_emails_entrants(): void
    {
        Notification::fake();
        $c = $this->comp(['published_at' => now()->subDays(5), 'draw_at' => now()->addDays(5)]);
        $u = User::factory()->create();
        \App\Models\Ticket::query()->create(['competition_id' => $c->id, 'user_id' => $u->id, 'number' => 1, 'code' => 'CTV-TEST-0000-0001', 'is_valid' => true]);
        $this->actingAs($this->admin())->putJson("/api/admin/competitions/{$c->id}", $this->form($c, ['draw_at' => now()->addDay()->startOfMinute()->toIso8601String()]))->assertOk();
        Notification::assertSentTo($u, \App\Notifications\DrawTimeChanged::class);
    }
}
