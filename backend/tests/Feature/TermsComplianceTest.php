<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\User;
use App\Services\DrawService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

/** Rules from Sprintlaw's competition terms v1.0 that the site enforces. */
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
}
