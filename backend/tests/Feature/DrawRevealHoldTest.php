<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\OmnisendOutbox;
use App\Models\PrizeClaim;
use App\Models\User;
use App\Notifications\PrizeWon;
use App\Services\Omnisend;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * A main-draw win stays sealed until it has been revealed on the live draw: no email, no Omnisend event, no claim
 * and no winner on any page. Verity's own public record is not gated.
 */
class DrawRevealHoldTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.omnisend.key' => 'test-key', 'services.omnisend.base_url' => 'https://api.omnisend.com/api', 'services.frontend_url' => 'https://site.test']);
        Notification::fake();
    }

    private function comp(): Competition
    {
        return Competition::create([
            'type' => 'rapid', 'slug' => 'hold-test', 'title' => 'Hold test', 'prize_name' => 'Test Headset', 'price_pence' => 99,
            'max_tickets' => 100, 'status' => 'live', 'published_at' => now()->subDays(4), 'closes_at' => now()->addDay(), 'draw_at' => now()->addDay()->addMinutes(30),
            'skill_question' => 'Q?', 'skill_options' => ['A', 'B'], 'skill_answer' => 0, 'bundles' => [],
        ]);
    }

    private function player(bool $admin = false): User
    {
        static $n = 0; $n++;
        $u = User::create(['name' => "H$n", 'first_name' => "H$n", 'username' => "h$n", 'email' => "h$n@mail.co.uk", 'password' => 'Secret!2345', 'date_of_birth' => '1990-01-01']);
        if ($admin) $u->forceFill(['is_admin' => true])->save();

        return $u->fresh();
    }

    /** The drop reaches its closing time and the engine draws it on its own, as it does in production. */
    private function closeAndDrawOnSchedule(Competition $c): Competition
    {
        $this->travelTo($c->closes_at->copy()->addSeconds(5));
        for ($i = 0; $i < 6 && ! $c->fresh()->draw?->drawn_at; $i++) {
            $this->artisan('verity:process-due')->assertSuccessful();
            $this->travel(1)->minutes();
        }
        Cache::flush();
        $this->assertNotNull($c->fresh()->draw->drawn_at, 'the engine drew the drop after it closed');

        return $c->fresh();
    }

    private function assertSealed(Competition $c, User $winner): void
    {
        Cache::flush();
        $code = $c->draw->winningTicket->code;
        $this->assertSame(0, PrizeClaim::query()->where('competition_id', $c->id)->count(), 'no claim before the reveal');
        Notification::assertNotSentTo($winner, PrizeWon::class);
        $this->assertSame(0, OmnisendOutbox::query()->where('event_name', Omnisend::MAIN_DRAW_WIN)->count(), 'no Omnisend win event before the reveal');
        $this->getJson('/api/results')->assertOk()->assertJsonCount(0, 'completed');
        $this->getJson('/api/winners')->assertOk()->assertJsonCount(0, 'winners')->assertJsonPath('stats.draws_completed', 0);
        $this->getJson("/api/competitions/{$c->slug}")->assertOk()->assertJsonPath('competition.status', 'closed')
            ->assertJsonPath('competition.draw.winner', null)->assertJsonPath('competition.draw.winning_code', null)->assertJsonPath('competition.draw.drawn_at', null);
        $this->getJson("/api/verify/{$code}")->assertOk()->assertJsonPath('draw_status', 'pending')->assertJsonPath('check', null);
        $this->actingAs($winner)->getJson('/api/account/claims')->assertOk()->assertJsonCount(0, 'claims');
        $this->app['auth']->forgetGuards();
    }

    public function test_a_scheduled_draw_stays_sealed_until_it_is_revealed_then_announces_once(): void
    {
        $c = $this->comp();
        $u = $this->player();
        app(\App\Services\EntryService::class)->issue($c, $u, 3);
        $admin = $this->player(true);

        $c = $this->closeAndDrawOnSchedule($c);
        $this->assertSealed($c, $u);
        $this->getJson('/api/live/hold-test')->assertOk()->assertJsonPath('data.phase', 'sealed')->assertJsonPath('data.winner', null);
        // Verity's own fair-play record stays public.
        $this->getJson('/api/verity/'.$c->verity_ref)->assertOk()->assertJsonPath('data.competition.status', 'drawn');
        // Nothing is announced by the scheduler while the hold is running.
        $this->artisan('ctv:announce-draws')->assertSuccessful();
        $this->assertSealed($c, $u);

        // "Reveal winner": the stream screen shows the winner straight away, everything else a little later.
        $this->actingAs($this->player())->postJson("/api/admin/competitions/{$c->id}/draw/reveal")->assertForbidden();
        $this->actingAs($admin)->postJson("/api/admin/competitions/{$c->id}/draw/reveal")->assertOk()->assertJsonPath('draw.winner', $u->username);
        $this->app['auth']->forgetGuards();
        Cache::flush();
        $this->getJson('/api/live/hold-test')->assertJsonPath('data.phase', 'drawn')->assertJsonPath('data.winner.handle', $u->username);
        $this->artisan('ctv:announce-draws')->assertSuccessful();
        $this->assertSealed($c, $u);

        $this->travel(3)->minutes();
        $this->artisan('ctv:announce-draws')->assertSuccessful();
        $this->artisan('ctv:announce-draws')->assertSuccessful(); // a second run announces nothing new
        Cache::flush();
        $this->assertSame(1, PrizeClaim::query()->where('competition_id', $c->id)->where('source', 'main')->count());
        Notification::assertSentToTimes($u, PrizeWon::class, 1);
        $this->assertSame(1, OmnisendOutbox::query()->where('event_name', Omnisend::MAIN_DRAW_WIN)->count());
        $this->getJson('/api/results')->assertJsonCount(1, 'completed')->assertJsonPath('completed.0.draw.winner', $u->username);
        $this->getJson("/api/competitions/{$c->slug}")->assertJsonPath('competition.status', 'drawn')->assertJsonPath('competition.draw.winner', $u->username);
        $this->getJson('/api/verify/'.$c->draw->winningTicket->code)->assertJsonPath('draw_status', 'winner');
        $this->actingAs($u)->getJson('/api/account/claims')->assertJsonCount(1, 'claims');
    }

    public function test_an_unrevealed_draw_is_announced_three_hours_after_the_scheduled_draw_time(): void
    {
        $c = $this->comp();
        $u = $this->player();
        app(\App\Services\EntryService::class)->issue($c, $u, 2);
        $c = $this->closeAndDrawOnSchedule($c);

        $this->travelTo($c->draw_at->copy()->addHours(3)->subMinutes(2));
        $this->artisan('ctv:announce-draws')->assertSuccessful();
        $this->assertSealed($c, $u);

        $this->travelTo($c->draw_at->copy()->addHours(3)->addMinute());
        $this->artisan('ctv:announce-draws')->assertSuccessful();
        $this->artisan('ctv:announce-draws')->assertSuccessful();
        $this->assertSame(1, PrizeClaim::query()->where('competition_id', $c->id)->count());
        Notification::assertSentToTimes($u, PrizeWon::class, 1);
        Cache::flush();
        $this->getJson('/api/live/hold-test')->assertJsonPath('data.phase', 'drawn')->assertJsonPath('data.winner.handle', $u->username);
    }

    public function test_admin_can_announce_a_sealed_draw_now_and_only_once(): void
    {
        $c = $this->comp();
        $u = $this->player();
        app(\App\Services\EntryService::class)->issue($c, $u, 2);
        $admin = $this->player(true);
        $c = $this->closeAndDrawOnSchedule($c);

        $this->actingAs($admin)->postJson("/api/admin/competitions/{$c->id}/draw/announce")->assertOk()->assertJsonPath('draw.winner', $u->username);
        $this->actingAs($admin)->postJson("/api/admin/competitions/{$c->id}/draw/announce")->assertOk();
        $this->artisan('ctv:announce-draws')->assertSuccessful();
        $this->assertSame(1, PrizeClaim::query()->where('competition_id', $c->id)->count());
        Notification::assertSentToTimes($u, PrizeWon::class, 1);
        $this->assertSame(1, OmnisendOutbox::query()->where('event_name', Omnisend::MAIN_DRAW_WIN)->count());

        // Nothing to announce on a drop that hasn't been drawn.
        $open = Competition::create(['type' => 'rapid', 'slug' => 'open-test', 'title' => 'Open', 'price_pence' => 99, 'max_tickets' => 10, 'status' => 'live', 'published_at' => now(), 'closes_at' => now()->addDay(),
            'skill_question' => 'Q?', 'skill_options' => ['A', 'B'], 'skill_answer' => 0, 'bundles' => []]);
        $this->actingAs($admin)->postJson("/api/admin/competitions/{$open->id}/draw/announce")->assertStatus(422);
        $this->actingAs($admin)->postJson("/api/admin/competitions/{$open->id}/draw/reveal")->assertStatus(422);
    }

    public function test_run_draw_on_the_stream_reveals_on_screen_at_once_and_announces_shortly_after(): void
    {
        $c = $this->comp();
        $u = $this->player();
        app(\App\Services\EntryService::class)->issue($c, $u, 2);
        $admin = $this->player(true);

        $this->actingAs($admin)->postJson("/api/admin/competitions/{$c->id}/draw/run")->assertOk();
        $this->app['auth']->forgetGuards();
        Cache::flush();
        $c->refresh();
        $this->getJson('/api/live/hold-test')->assertJsonPath('data.phase', 'drawn')->assertJsonPath('data.winner.handle', $u->username);
        $this->assertSealed($c, $u);

        $this->travel(3)->minutes();
        $this->artisan('ctv:announce-draws')->assertSuccessful();
        $this->assertSame(1, PrizeClaim::query()->where('competition_id', $c->id)->count());
        Notification::assertSentToTimes($u, PrizeWon::class, 1);
    }
}
