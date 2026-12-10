<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsAdminTest extends TestCase
{
    use RefreshDatabase;

    private function user(?string $role): User
    {
        $u = User::create(['name' => 'U', 'first_name' => 'U', 'last_name' => 'X', 'email' => uniqid().'@mail.co.uk', 'password' => 'password', 'date_of_birth' => '1990-01-01']);
        if ($role) $u->forceFill(['is_admin' => true, 'admin_role' => $role])->save();
        return $u->fresh();
    }

    public function test_checkout_is_closed_in_maintenance_mode(): void
    {
        Setting::put('maintenance_mode', true);
        $c = Competition::create(['type' => 'rapid', 'slug' => 'r1', 'title' => 'Mouse', 'price_pence' => 99, 'max_tickets' => 100, 'status' => 'live',
            'opens_at' => now()->subDay(), 'closes_at' => now()->addDay(), 'skill_question' => 'Q?', 'skill_options' => ['A', 'B'], 'skill_answer' => 0]);
        $this->actingAs($this->user(null))->postJson('/api/checkout', ['items' => [['competition_id' => $c->id, 'quantity' => 1, 'skill_answer' => 0]], 'agree' => true, 'allocate_now' => true])
            ->assertStatus(422)->assertJsonValidationErrors('payment');
    }

    public function test_integration_status_is_owner_only_and_has_no_secrets(): void
    {
        config(['services.cashflows.api_key' => 'super-secret-key-123', 'services.cashflows.configuration_id' => 'cfg-1', 'services.payment_gateway' => 'cashflows']);
        $this->actingAs($this->user('manager'))->getJson('/api/admin/integrations')->assertForbidden();
        $res = $this->actingAs($this->user('owner'))->getJson('/api/admin/integrations')->assertOk();
        $this->assertStringNotContainsString('super-secret-key-123', $res->getContent());
        $this->assertTrue(collect($res->json('integrations'))->firstWhere('name', 'Cashflows payments')['ok']);
    }

    public function test_saving_one_tab_leaves_the_others_alone(): void
    {
        $owner = $this->user('owner');
        $this->actingAs($owner)->putJson('/api/admin/settings', ['settings' => ['support_email' => 'help@cybertechvaults.co.uk']])->assertOk();
        $this->actingAs($owner)->putJson('/api/admin/settings', ['settings' => ['card_fee_percent' => 1.6, 'card_fee_fixed_pence' => 20]])->assertOk();
        $s = $this->getJson('/api/settings')->json('settings');
        $this->assertSame('help@cybertechvaults.co.uk', $s['support_email']);
        $this->assertEquals(1.6, $s['card_fee_percent']);
        $this->assertSame('CyberTech Vaults Ltd', $s['company_name']);
    }
}
