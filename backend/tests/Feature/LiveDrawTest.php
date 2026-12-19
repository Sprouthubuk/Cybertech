<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\PrizeClaim;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LiveDrawTest extends TestCase
{
    use RefreshDatabase;

    private function comp(): Competition
    {
        return Competition::create([
            'type' => 'vault', 'slug' => 'live-test', 'title' => 'Live test', 'prize_name' => 'Test Rig', 'price_pence' => 100,
            'max_tickets' => 100, 'status' => 'live', 'published_at' => now()->subDays(4), 'closes_at' => now()->addDay(), 'draw_at' => now()->addDay(),
            'skill_question' => 'Q?', 'skill_options' => ['A', 'B'], 'skill_answer' => 0, 'bundles' => [],
        ]);
    }

    private function player(array $a = []): User
    {
        static $n = 0; $n++;
        return User::create(array_merge(['name' => "P$n", 'username' => "p$n", 'email' => "p$n@test.local", 'password' => 'Secret!2345', 'date_of_birth' => '1990-01-01'], $a));
    }

    private function enter(Competition $c, User $u, int $qty): void
    {
        app(\App\Services\EntryService::class)->issue($c, $u, $qty);
    }

    public function test_live_screen_goes_open_then_drawn_and_admin_redraw_needs_a_second_admin(): void
    {
        $c = $this->comp();
        $a = $this->player(); $b = $this->player();
        $this->enter($c, $a, 3); $this->enter($c, $b, 2);

        $this->getJson('/api/live/live-test')->assertOk()->assertJsonPath('data.phase', 'open')->assertJsonPath('data.valid_entries', 5)->assertJsonPath('data.winner', null);
        $this->getJson('/api/live/nope')->assertNotFound();

        $admin1 = $this->player(['is_admin' => true]); $admin1->forceFill(['is_admin' => true])->save();
        $admin2 = $this->player(); $admin2->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin1)->postJson("/api/admin/competitions/{$c->id}/draw/run")->assertOk();
        \Illuminate\Support\Facades\Cache::flush();
        $live = $this->getJson('/api/live/live-test')->assertOk()->assertJsonPath('data.phase', 'drawn');
        $first = $c->fresh()->draw->winningTicket;
        $this->assertSame($first->number, $live->json('data.winner.ticket'));
        $this->assertSame($first->user->username, $live->json('data.winner.handle'));
        $this->assertArrayNotHasKey('email', $live->json('data.winner'));

        // The claim opens once the winner is announced (here straight away, with "Announce now").
        $this->assertSame(0, PrizeClaim::query()->where('competition_id', $c->id)->count());
        $this->actingAs($admin1)->postJson("/api/admin/competitions/{$c->id}/draw/announce")->assertOk();

        // Forfeit + redraw: requested by admin 1, refused for admin 1, approved by admin 2.
        $claim = PrizeClaim::query()->where('competition_id', $c->id)->where('source', 'main')->firstOrFail();
        $this->actingAs($admin1)->postJson("/api/admin/claims/{$claim->id}/forfeit", ['mode' => 'redraw', 'reason' => 'short'])->assertStatus(422);
        $this->actingAs($admin1)->postJson("/api/admin/claims/{$claim->id}/forfeit", ['mode' => 'redraw', 'reason' => 'Claim not completed within 14 days'])->assertOk();
        $this->actingAs($admin1)->postJson("/api/admin/claims/{$claim->id}/forfeit/approve")->assertStatus(422)->assertJsonValidationErrors('claim');
        $this->actingAs($admin2)->postJson("/api/admin/claims/{$claim->id}/forfeit/approve")->assertOk();
        $this->assertSame('forfeited', $claim->fresh()->status);

        // The redraw runs on its committed round (local beacon in tests) and picks a different ticket.
        $this->artisan('verity:process-due')->assertSuccessful();
        \Illuminate\Support\Facades\Cache::flush();
        $d = $c->fresh()->draw;
        $this->assertNull($d->redraw_round);
        $this->assertNotSame($first->id, $d->winning_ticket_id);
        // The replacement winner is sealed until an admin reveals or announces them.
        $this->getJson('/api/live/live-test')->assertJsonPath('data.phase', 'sealed')->assertJsonPath('data.winner', null);
        $this->assertSame(1, PrizeClaim::query()->where('competition_id', $c->id)->where('source', 'main')->count());
        $this->actingAs($admin2)->postJson("/api/admin/competitions/{$c->id}/draw/announce")->assertOk();
        $this->assertSame(2, PrizeClaim::query()->where('competition_id', $c->id)->where('source', 'main')->count());
        $this->getJson('/api/live/live-test')->assertJsonPath('data.phase', 'drawn')->assertJsonPath('data.winner.ticket', $d->winningTicket->number);
        $this->getJson('/api/verity/'.$c->fresh()->verity_ref)->assertOk();

        // Non-admins can't touch it.
        $this->actingAs($a)->postJson("/api/admin/claims/{$claim->id}/forfeit", ['mode' => 'forfeit', 'reason' => 'Trying to cheat the draw here'])->assertForbidden();
    }

    public function test_forfeit_without_redraw_leaves_the_prize_unawarded(): void
    {
        $c = $this->comp();
        $this->enter($c, $this->player(), 2);
        $admin1 = $this->player(); $admin1->forceFill(['is_admin' => true])->save();
        $admin2 = $this->player(); $admin2->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin1)->postJson("/api/admin/competitions/{$c->id}/draw/run")->assertOk();
        $this->actingAs($admin1)->postJson("/api/admin/competitions/{$c->id}/draw/announce")->assertOk();
        $claim = PrizeClaim::query()->where('competition_id', $c->id)->firstOrFail();
        $this->actingAs($admin1)->postJson("/api/admin/claims/{$claim->id}/forfeit", ['mode' => 'forfeit', 'reason' => 'Winner failed the age check'])->assertOk();
        $this->actingAs($admin2)->postJson("/api/admin/claims/{$claim->id}/forfeit/approve")->assertOk();
        $this->assertTrue($c->fresh()->draw->unawarded);
        \Illuminate\Support\Facades\Cache::flush();
        $this->getJson('/api/live/live-test')->assertJsonPath('data.phase', 'unawarded');
    }
}
