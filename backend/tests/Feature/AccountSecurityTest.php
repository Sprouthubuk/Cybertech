<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function player(array $o = []): User
    {
        $u = User::create(['name' => 'P', 'email' => uniqid().'@x.com', 'password' => 'password', 'date_of_birth' => '1990-01-01']);
        $u->forceFill($o)->save();
        return $u->refresh();
    }

    public function test_changing_email_needs_current_password_and_is_lower_cased(): void
    {
        $u = $this->player();
        $this->actingAs($u)->putJson('/api/account/profile', ['email' => 'New@Example.com'])->assertStatus(422)->assertJsonValidationErrors('current_password');
        $this->actingAs($u)->putJson('/api/account/profile', ['email' => 'New@Example.com', 'current_password' => 'wrong'])->assertStatus(422);
        $this->actingAs($u)->putJson('/api/account/profile', ['email' => 'New@Example.com', 'current_password' => 'password'])->assertOk();
        $this->assertSame('new@example.com', $u->refresh()->email);
        // Other profile fields still save without a password.
        $this->actingAs($u)->putJson('/api/account/profile', ['first_name' => 'Sam', 'email' => 'new@example.com'])->assertOk();
        $this->assertSame('Sam', $u->refresh()->first_name);
    }

    public function test_password_change_signs_out_other_devices(): void
    {
        $u = $this->player();
        $u->createToken('other-device');
        $mine = $u->createToken('this-device')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$mine)->putJson('/api/account/password', ['current_password' => 'password', 'password' => 'NewPassword1!', 'password_confirmation' => 'NewPassword1!'])->assertOk();
        $this->assertSame(1, $u->tokens()->count());
    }

    public function test_only_admins_can_upload_prize_images_and_only_images(): void
    {
        Storage::fake('local');
        $admin = $this->player(['is_admin' => true]);
        $this->actingAs($this->player())->postJson('/api/admin/uploads', ['image' => UploadedFile::fake()->image('a.png', 400, 400)])->assertForbidden();
        $this->actingAs($admin)->postJson('/api/admin/uploads', ['image' => UploadedFile::fake()->create('evil.php', 10, 'application/x-php')])->assertStatus(422);
        $this->actingAs($admin)->postJson('/api/admin/uploads', ['image' => UploadedFile::fake()->create('fake.png', 10, 'text/html')])->assertStatus(422);
        $url = $this->actingAs($admin)->postJson('/api/admin/uploads', ['image' => UploadedFile::fake()->image('prize.png', 800, 600)])->assertOk()->json('url');
        // Uploads are shrunk to at most 1600px and saved as WebP.
        $this->assertMatchesRegularExpression('#^/media/prize-images/[0-9a-f-]{36}\.webp$#', $url);
        $big = $this->actingAs($admin)->postJson('/api/admin/uploads', ['image' => UploadedFile::fake()->image('photo.jpg', 4032, 3024)])->assertOk()->json('url');
        [$w, $h] = getimagesizefromstring(Storage::disk('local')->get(substr($big, strlen('/media/'))));
        $this->assertSame([1600, 1200], [$w, $h]);
        $this->get('/api'.$url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get('/api/media/other-folder/x.png')->assertNotFound();
    }

    public function test_api_sends_hardening_headers_and_locks_cors(): void
    {
        config(['cors.allowed_origins' => ['https://cybertech.example']]);
        $res = $this->withHeader('Origin', 'https://evil.example')->getJson('/api/settings');
        $res->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY');
        $this->assertNotSame('*', $res->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotSame('https://evil.example', $res->headers->get('Access-Control-Allow-Origin'));
        $token = $this->player()->createToken('t')->plainTextToken;
        $cc = $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/account')->assertOk()->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cc);
    }
}
