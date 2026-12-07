<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PreviewAndPoliciesTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::create(['name' => 'A', 'first_name' => 'A', 'last_name' => 'D', 'email' => 'a@mail.co.uk', 'password' => 'password', 'date_of_birth' => '1990-01-01']);
        $u->forceFill(['is_admin' => true])->save();
        return $u;
    }

    public function test_preview_link_checks_rotates_and_never_shows_in_public_settings(): void
    {
        $admin = $this->admin();
        $token = $this->actingAs($admin)->getJson('/api/admin/preview-link')->assertOk()->json('token');
        $this->assertSame(40, strlen($token));
        $this->assertSame($token, $this->actingAs($admin)->getJson('/api/admin/preview-link')->json('token')); // stable until rotated

        $this->postJson('/api/preview/check', ['token' => $token])->assertJson(['ok' => true]);
        $this->postJson('/api/preview/check', ['token' => str_repeat('x', 40)])->assertJson(['ok' => false]);
        $this->assertStringNotContainsString($token, $this->getJson('/api/settings')->getContent());

        $new = $this->actingAs($admin)->postJson('/api/admin/preview-link/rotate')->assertOk()->json('token');
        $this->assertNotSame($token, $new);
        $this->postJson('/api/preview/check', ['token' => $token])->assertJson(['ok' => false]);
        $this->postJson('/api/preview/check', ['token' => $new])->assertJson(['ok' => true]);
    }

    public function test_players_cannot_get_or_rotate_the_preview_link(): void
    {
        $p = User::create(['name' => 'P', 'first_name' => 'P', 'last_name' => 'L', 'email' => 'p@mail.co.uk', 'password' => 'password', 'date_of_birth' => '1990-01-01']);
        $this->actingAs($p)->getJson('/api/admin/preview-link')->assertForbidden();
        $this->actingAs($p)->postJson('/api/admin/preview-link/rotate')->assertForbidden();
    }
}
