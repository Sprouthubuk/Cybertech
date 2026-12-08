<?php

namespace Tests\Feature;

use App\Models\PrizeClaim;
use App\Models\User;
use App\Notifications\StaffInvite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $role, string $email = 'o@mail.co.uk'): User
    {
        $u = User::create(['name' => 'S', 'first_name' => 'S', 'last_name' => 'X', 'email' => $email, 'password' => 'password123', 'date_of_birth' => '1990-01-01']);
        $u->forceFill(['is_admin' => true, 'admin_role' => $role])->save();
        return $u->fresh();
    }

    /** Runs setup and returns [secret, recovery codes]. */
    private function enrol(User $u): array
    {
        $this->actingAs($u)->postJson('/api/account/two-factor/setup', ['password' => 'password123'])->assertOk()->assertJsonStructure(['qr_svg', 'secret']);
        $secret = $u->fresh()->two_factor_secret;
        $codes = $this->actingAs($u)->postJson('/api/account/two-factor/confirm', ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertOk()->json('recovery_codes');
        return [$secret, $codes];
    }

    public function test_staff_must_turn_on_two_factor_before_using_admin(): void
    {
        config(['services.require_staff_2fa' => true]);
        $u = $this->staff('owner');
        $this->actingAs($u)->getJson('/api/admin/dashboard')->assertForbidden();
        $this->actingAs($u)->getJson('/api/me')->assertOk()->assertJsonPath('user.two_factor_enabled', false);
        $this->enrol($u);
        $this->actingAs($u->fresh())->getJson('/api/admin/dashboard')->assertOk();
    }

    public function test_login_needs_the_code_and_codes_cannot_be_reused(): void
    {
        $u = $this->staff('owner');
        [$secret, $codes] = $this->enrol($u);
        $this->assertCount(8, $codes);

        $res = $this->postJson('/api/auth/login', ['email' => 'o@mail.co.uk', 'password' => 'password123'])->assertOk();
        $this->assertTrue($res->json('two_factor'));
        $this->assertNull($res->json('token')); // no token until the code is given
        $challenge = $res->json('challenge');

        $this->postJson('/api/auth/two-factor', ['challenge' => $challenge, 'code' => '000000'])->assertStatus(422);
        $u->fresh()->forceFill(['two_factor_last_step' => (int) floor(time() / 30) - 2])->save(); // as if setup was a minute ago
        $code = (new Google2FA)->getCurrentOtp($secret);
        $this->postJson('/api/auth/two-factor', ['challenge' => $challenge, 'code' => $code])->assertOk()->assertJsonStructure(['token']);
        $this->postJson('/api/auth/two-factor', ['challenge' => $challenge, 'code' => $code])->assertStatus(422); // same code again
    }

    public function test_recovery_codes_work_once_and_challenges_expire(): void
    {
        $u = $this->staff('owner');
        [, $codes] = $this->enrol($u);
        $challenge = $this->postJson('/api/auth/login', ['email' => 'o@mail.co.uk', 'password' => 'password123'])->json('challenge');
        $this->postJson('/api/auth/two-factor', ['challenge' => $challenge, 'recovery_code' => strtolower($codes[0])])->assertOk();
        $this->postJson('/api/auth/two-factor', ['challenge' => $challenge, 'recovery_code' => $codes[0]])->assertStatus(422);
        $this->travel(6)->minutes();
        $this->postJson('/api/auth/two-factor', ['challenge' => $challenge, 'recovery_code' => $codes[1]])->assertStatus(422);
    }

    public function test_wrong_codes_are_rate_limited(): void
    {
        $u = $this->staff('owner');
        $this->enrol($u);
        $challenge = $this->postJson('/api/auth/login', ['email' => 'o@mail.co.uk', 'password' => 'password123'])->json('challenge');
        for ($i = 0; $i < 5; $i++) $this->postJson('/api/auth/two-factor', ['challenge' => $challenge, 'code' => '12345'.$i])->assertStatus(422);
        $this->postJson('/api/auth/two-factor', ['challenge' => $challenge, 'code' => '123459'])->assertStatus(422)->assertJsonPath('errors.code.0', 'Too many wrong codes. Wait a few minutes and try again.');
    }

    public function test_secret_is_encrypted_and_never_sent(): void
    {
        $u = $this->staff('owner');
        [$secret] = $this->enrol($u);
        $raw = \DB::table('users')->where('id', $u->id)->value('two_factor_secret');
        $this->assertNotSame($secret, $raw);
        $this->assertStringNotContainsString($secret, $this->actingAs($u->fresh())->getJson('/api/me')->getContent());
    }

    public function test_staff_cannot_turn_it_off_but_an_owner_can_reset_it(): void
    {
        $owner = $this->staff('owner');
        $support = $this->staff('support', 'n@mail.co.uk');
        [$secret] = $this->enrol($support);
        $this->actingAs($support->fresh())->deleteJson('/api/account/two-factor', ['password' => 'password123', 'code' => (new Google2FA)->getCurrentOtp($secret)])->assertForbidden();
        $this->actingAs($support->fresh())->postJson("/api/admin/staff/{$owner->id}/reset-two-factor")->assertForbidden();
        $this->actingAs($owner)->postJson("/api/admin/staff/{$support->id}/reset-two-factor")->assertOk();
        $this->assertNull($support->fresh()->two_factor_confirmed_at);
    }

    public function test_support_can_view_and_delete_id_documents_but_not_draws_or_credit(): void
    {
        $support = $this->staff('support', 'n@mail.co.uk');
        $c = \App\Models\Competition::create(['type' => 'vault', 'slug' => 'v1', 'title' => 'PS5', 'price_pence' => 100, 'max_tickets' => 10, 'status' => 'live',
            'opens_at' => now()->subDay(), 'closes_at' => now()->addDay(), 'skill_question' => 'Q?', 'skill_options' => ['A', 'B'], 'skill_answer' => 0]);
        $this->actingAs($support)->postJson("/api/admin/players/{$support->id}/wallet", ['amount_pence' => 100])->assertForbidden();
        $this->actingAs($support)->postJson("/api/admin/competitions/{$c->id}/draw/run")->assertForbidden();
        $this->actingAs($support)->putJson('/api/admin/settings', ['settings' => ['company_name' => 'X']])->assertForbidden();
        $this->assertContains('claims.id', $this->actingAs($support)->getJson('/api/me')->json('user.permissions'));
        $this->actingAs($support)->deleteJson('/api/admin/claims/999/id-document')->assertNotFound(); // allowed, just no such claim
    }

    public function test_staff_invite_link_lasts_three_days(): void
    {
        Notification::fake();
        $owner = $this->staff('owner');
        $this->actingAs($owner)->postJson('/api/admin/staff', ['email' => 'james@mail.co.uk', 'first_name' => 'James', 'last_name' => 'P', 'role' => 'owner'])->assertOk();
        $james = User::query()->where('email', 'james@mail.co.uk')->sole();
        $token = null;
        Notification::assertSentTo($james, StaffInvite::class, function ($n) use (&$token) { $token = $n->token; return true; });
        $this->travel(2)->days();
        $this->postJson('/api/auth/reset-password', ['email' => 'james@mail.co.uk', 'token' => $token, 'password' => 'newpass123', 'password_confirmation' => 'newpass123'])->assertOk();
    }
}
