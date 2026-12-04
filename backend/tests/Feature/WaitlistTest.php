<?php

namespace Tests\Feature;

use App\Models\OmnisendOutbox;
use App\Models\User;
use App\Models\WaitlistSignup;
use App\Services\Omnisend;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WaitlistTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.omnisend.key' => 'test-key', 'services.omnisend.base_url' => 'https://api.omnisend.com/api', 'services.frontend_url' => 'https://site.test']);
    }

    private function join(array $o = [])
    {
        return $this->postJson('/api/waitlist', $o + ['email' => 'Sam@Mail.co.uk', 'first_name' => 'Sam', 'email_opt_in' => true, 'adult' => true, 'source' => 'TikTok', 'campaign' => 'teaser-1']);
    }

    public function test_sign_up_is_stored_with_consent_and_source(): void
    {
        $this->join()->assertOk()->assertJson(['ok' => true]);
        $s = WaitlistSignup::query()->sole();
        $this->assertSame('sam@mail.co.uk', $s->email);
        $this->assertTrue($s->email_opt_in);
        $this->assertNotNull($s->email_consent_at);
        $this->assertFalse($s->sms_opt_in);
        $this->assertSame('tiktok', $s->source);
        $this->assertSame('teaser-1', $s->campaign);
    }

    public function test_rules(): void
    {
        $this->join(['adult' => false])->assertStatus(422)->assertJsonValidationErrors('adult');
        $this->join(['email_opt_in' => false])->assertStatus(422)->assertJsonValidationErrors('email_opt_in');
        $this->join(['sms_opt_in' => true])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->join(['sms_opt_in' => true, 'phone' => '12345'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->join(['email' => 'not-an-email'])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->assertSame(0, WaitlistSignup::count());
    }

    public function test_sms_only_and_phone_is_normalised(): void
    {
        $this->join(['email_opt_in' => false, 'sms_opt_in' => true, 'phone' => '07700 900123'])->assertOk();
        $s = WaitlistSignup::query()->sole();
        $this->assertSame('+447700900123', $s->phone);
        $this->assertTrue($s->sms_opt_in);
        $this->assertFalse($s->email_opt_in);
    }

    public function test_signing_up_again_adds_consent_and_keeps_first_source(): void
    {
        $this->join()->assertOk();
        $first = WaitlistSignup::query()->sole()->email_consent_at;
        $this->travel(5)->minutes();
        $this->join(['email_opt_in' => false, 'sms_opt_in' => true, 'phone' => '07700900123', 'source' => 'instagram'])->assertOk();
        $s = WaitlistSignup::query()->sole();
        $this->assertTrue($s->email_opt_in); // not removed by the second form
        $this->assertTrue($s->sms_opt_in);
        $this->assertEquals($first, $s->email_consent_at);
        $this->assertSame('tiktok', $s->source);
    }

    public function test_honeypot_is_ignored_silently(): void
    {
        $this->join(['website' => 'http://spam.example'])->assertOk();
        $this->assertSame(0, WaitlistSignup::count());
    }

    public function test_sent_to_omnisend_with_pre_launch_tag_and_event(): void
    {
        $this->join(['sms_opt_in' => true, 'phone' => '07700900123'])->assertOk();
        $this->join()->assertOk(); // a repeat sign-up doesn't send the "joined" event twice
        $this->assertSame(1, OmnisendOutbox::query()->where('kind', 'wl_event')->count());

        Http::fake(['api.omnisend.com/*' => Http::response([])]);
        $this->artisan('omnisend:flush')->assertSuccessful();
        Http::assertSent(function ($r) {
            if (! str_ends_with($r->url(), '/contacts')) return false;
            $b = $r->data();
            return in_array('pre-launch', $b['tags'], true)
                && $b['identifiers'][0]['id'] === 'sam@mail.co.uk' && $b['identifiers'][0]['channels']['email']['status'] === 'subscribed'
                && $b['identifiers'][1]['id'] === '+447700900123' && $b['identifiers'][1]['channels']['sms']['status'] === 'subscribed'
                && $b['customProperties']['prelaunch_source'] === 'tiktok';
        });
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/events') && $r['eventName'] === Omnisend::JOINED_WAITLIST && $r['contact']['email'] === 'sam@mail.co.uk');
        $this->assertSame(0, OmnisendOutbox::query()->whereNull('sent_at')->count());
    }

    public function test_sign_ups_before_the_key_is_set_are_sent_by_backfill(): void
    {
        config(['services.omnisend.key' => null]);
        $this->join()->assertOk();
        $this->assertSame(0, OmnisendOutbox::count());

        config(['services.omnisend.key' => 'test-key']);
        Http::fake(['api.omnisend.com/*' => Http::response([])]);
        $this->artisan('omnisend:flush --backfill')->assertSuccessful();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/events') && $r['eventName'] === Omnisend::JOINED_WAITLIST);
        $this->assertNotNull(WaitlistSignup::query()->sole()->omnisend_queued_at);
    }

    public function test_creating_an_account_links_the_sign_up_and_keeps_alerts(): void
    {
        $this->join(['sms_opt_in' => true, 'phone' => '07700900123'])->assertOk();
        $this->postJson('/api/auth/register', [
            'first_name' => 'Sam', 'last_name' => 'Lee', 'username' => 'samlee', 'email' => 'sam@mail.co.uk', 'password' => 'password123',
            'date_of_birth' => '01/01/1990', 'agree' => true, // alert boxes left unticked
        ])->assertCreated();
        $u = User::query()->where('email', 'sam@mail.co.uk')->sole();
        $this->assertTrue($u->marketing_opt_in);
        $this->assertTrue($u->sms_opt_in);
        $this->assertSame('+447700900123', $u->phone);
        $this->assertSame($u->id, WaitlistSignup::query()->sole()->user_id);
        $this->assertContains('pre-launch', Omnisend::contactPayload($u)['tags']);
    }

    public function test_admin_list_export_and_erase(): void
    {
        $this->join()->assertOk();
        $this->join(['email' => 'b@mail.co.uk', 'email_opt_in' => false, 'sms_opt_in' => true, 'phone' => '07700900124', 'source' => '=cmd|calc']);
        $player = User::create(['name' => 'P', 'first_name' => 'P', 'last_name' => 'L', 'email' => 'p@mail.co.uk', 'password' => 'password', 'date_of_birth' => '1990-01-01']);
        $this->actingAs($player)->getJson('/api/admin/waitlist')->assertForbidden();

        $admin = User::create(['name' => 'A', 'first_name' => 'A', 'last_name' => 'D', 'email' => 'a@mail.co.uk', 'password' => 'password', 'date_of_birth' => '1990-01-01']);
        $admin->forceFill(['is_admin' => true])->save();
        $res = $this->actingAs($admin)->getJson('/api/admin/waitlist')->assertOk();
        $this->assertSame(2, $res['stats']['total']);
        $this->assertSame(1, $res['stats']['email']);
        $this->assertSame(1, $res['stats']['sms']);

        $csv = $this->actingAs($admin)->get('/api/admin/waitlist/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('sam@mail.co.uk', $csv);
        $this->assertStringContainsString('+447700900124', $csv); // phone numbers kept as they are
        $this->assertStringNotContainsString(',=cmd', $csv);

        $id = WaitlistSignup::query()->where('email', 'b@mail.co.uk')->value('id');
        $this->actingAs($admin)->deleteJson("/api/admin/waitlist/{$id}")->assertOk();
        $this->assertSame(1, WaitlistSignup::count());
    }

    public function test_prelaunch_settings_saved_by_admin(): void
    {
        $admin = User::create(['name' => 'A', 'first_name' => 'A', 'last_name' => 'D', 'email' => 'a@mail.co.uk', 'password' => 'password', 'date_of_birth' => '1990-01-01']);
        $admin->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin)->putJson('/api/admin/settings', ['settings' => ['prelaunch_mode' => true, 'launch_at' => '2027-01-15T19:00:00Z']])->assertOk();
        $s = $this->getJson('/api/settings')->assertOk()->json('settings');
        $this->assertTrue($s['prelaunch_mode']);
        $this->assertSame('2027-01-15T19:00:00Z', $s['launch_at']);
    }
}
