<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\StaffInvite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class StaffRolesTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $role, string $email): User
    {
        $u = User::create(['name' => $role, 'first_name' => ucfirst($role), 'last_name' => 'X', 'email' => $email, 'password' => 'password', 'date_of_birth' => '1990-01-01']);
        $u->forceFill(['is_admin' => true, 'admin_role' => $role])->save();
        return $u;
    }

    public function test_each_role_gets_only_its_tools(): void
    {
        $support = $this->staff('support', 's@mail.co.uk');
        $manager = $this->staff('manager', 'm@mail.co.uk');
        $owner = $this->staff('owner', 'o@mail.co.uk');

        $this->actingAs($support)->getJson('/api/admin/orders')->assertOk();
        $this->actingAs($support)->getJson('/api/admin/reports/sales')->assertForbidden();
        $this->actingAs($support)->postJson('/api/admin/discount-codes', ['code' => 'X'])->assertForbidden();
        $this->actingAs($support)->getJson('/api/admin/staff')->assertForbidden();

        $this->actingAs($manager)->getJson('/api/admin/reports/sales')->assertOk();
        $this->actingAs($manager)->getJson('/api/admin/staff')->assertForbidden();
        $this->actingAs($manager)->getJson('/api/admin/audit')->assertForbidden();
        $this->actingAs($manager)->putJson('/api/admin/settings', ['settings' => ['company_name' => 'Hacked Ltd']])->assertForbidden();
        $this->actingAs($manager)->putJson('/api/admin/settings', ['settings' => ['announcement_active' => true, 'announcement_text' => 'Hello']])->assertOk();

        $this->actingAs($owner)->putJson('/api/admin/settings', ['settings' => ['company_name' => 'CyberTech Vaults Ltd']])->assertOk();
        $this->actingAs($owner)->getJson('/api/admin/audit')->assertOk();
    }

    public function test_owner_invites_staff_who_set_their_own_password(): void
    {
        Notification::fake();
        $owner = $this->staff('owner', 'o@mail.co.uk');
        $this->actingAs($owner)->postJson('/api/admin/staff', ['email' => 'Noelle@Mail.co.uk', 'first_name' => 'Noelle', 'last_name' => 'P', 'role' => 'manager'])->assertOk()->assertJson(['invited' => true]);
        $n = User::query()->where('email', 'noelle@mail.co.uk')->sole();
        $this->assertTrue($n->is_admin);
        $this->assertSame('manager', $n->admin_role);
        Notification::assertSentTo($n, StaffInvite::class);
        $this->assertContains('reports', $this->actingAs($n)->getJson('/api/me')->json('user.permissions'));
    }

    public function test_guard_rails_on_roles(): void
    {
        $owner = $this->staff('owner', 'o@mail.co.uk');
        $other = $this->staff('manager', 'm@mail.co.uk');
        $this->actingAs($owner)->putJson("/api/admin/staff/{$owner->id}", ['role' => 'support'])->assertStatus(422); // not your own
        $this->actingAs($owner)->deleteJson("/api/admin/staff/{$owner->id}")->assertStatus(422);
        $this->actingAs($owner)->putJson("/api/admin/staff/{$other->id}", ['role' => 'owner'])->assertOk();
        $this->actingAs($other->fresh())->putJson("/api/admin/staff/{$owner->id}", ['role' => 'manager'])->assertOk(); // another owner remains
        $this->actingAs($other->fresh())->deleteJson("/api/admin/staff/{$owner->id}")->assertOk();
        $this->assertFalse($owner->fresh()->is_admin);
        $this->actingAs($owner->fresh())->getJson('/api/admin/dashboard')->assertForbidden();
    }

    public function test_changes_are_audited_without_secrets(): void
    {
        $owner = $this->staff('owner', 'o@mail.co.uk');
        $this->actingAs($owner)->postJson('/api/admin/content/faqs', ['question' => 'Q?', 'answer' => 'A.'])->assertOk();
        $this->actingAs($owner)->postJson('/api/admin/staff', ['email' => 'x@mail.co.uk', 'first_name' => 'X', 'last_name' => 'Y', 'role' => 'support', 'password' => 'secret123'])->assertOk();
        $this->actingAs($owner)->getJson('/api/admin/dashboard')->assertOk(); // reads aren't logged
        $rows = DB::table('admin_audit')->orderBy('id')->get();
        $this->assertSame(['Added content', 'Added a staff member'], $rows->pluck('action')->all());
        $this->assertStringNotContainsString('secret123', (string) $rows[1]->details);
        $this->assertSame('Added content', $this->actingAs($owner)->getJson('/api/admin/audit')->json('entries.1.action'));
    }
}
