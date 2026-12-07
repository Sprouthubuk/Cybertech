<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SpendLimitTest extends TestCase
{
    use RefreshDatabase;

    private function player(?int $limit): User
    {
        $u = User::create(['name' => 'P', 'first_name' => 'P', 'last_name' => 'L', 'email' => 'p@mail.co.uk', 'password' => 'password', 'date_of_birth' => '1990-01-01']);
        $u->forceFill(['monthly_limit_pence' => $limit])->save();
        return $u->fresh();
    }

    public function test_lowering_or_setting_a_first_limit_applies_immediately(): void
    {
        $u = $this->player(null);
        $this->actingAs($u)->putJson('/api/account/play-limits', ['monthly_limit_pence' => 5000])->assertOk()->assertJsonPath('user.monthly_limit_pence', 5000);
        $this->actingAs($u)->putJson('/api/account/play-limits', ['monthly_limit_pence' => 2000])->assertOk()->assertJsonPath('user.monthly_limit_pence', 2000);
    }

    public function test_raising_waits_24_hours(): void
    {
        $u = $this->player(2000);
        $this->actingAs($u)->putJson('/api/account/play-limits', ['monthly_limit_pence' => 9000])->assertOk()
            ->assertJsonPath('user.monthly_limit_pence', 2000)
            ->assertJsonPath('user.pending_limit_pence', 9000);
        $this->travel(23)->hours();
        $this->actingAs($u)->getJson('/api/account')->assertJsonPath('user.monthly_limit_pence', 2000);
        $this->travel(2)->hours();
        $this->actingAs($u->fresh())->getJson('/api/account')->assertJsonPath('user.monthly_limit_pence', 9000)->assertJsonPath('user.pending_limit_at', null);
    }

    public function test_removing_waits_24_hours_and_lowering_cancels_a_pending_increase(): void
    {
        $u = $this->player(2000);
        $this->actingAs($u)->putJson('/api/account/play-limits', ['remove_limit' => true])->assertOk()->assertJsonPath('user.monthly_limit_pence', 2000);
        $this->assertNotNull($u->fresh()->pending_limit_at);
        $this->actingAs($u)->putJson('/api/account/play-limits', ['monthly_limit_pence' => 1000])->assertOk()->assertJsonPath('user.monthly_limit_pence', 1000)->assertJsonPath('user.pending_limit_at', null);
        $this->travel(25)->hours();
        $this->assertSame(1000, $u->fresh()->monthly_limit_pence);
    }

    public function test_pending_increase_can_be_cancelled(): void
    {
        $u = $this->player(2000);
        $this->actingAs($u)->putJson('/api/account/play-limits', ['monthly_limit_pence' => 9000]);
        $this->actingAs($u)->putJson('/api/account/play-limits', ['cancel_pending_limit' => true])->assertOk()->assertJsonPath('user.pending_limit_at', null);
        $this->travel(25)->hours();
        $this->actingAs($u->fresh())->getJson('/api/account')->assertJsonPath('user.monthly_limit_pence', 2000);
    }
}
