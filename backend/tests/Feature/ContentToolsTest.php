<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Competition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContentToolsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::create(['name' => 'A', 'first_name' => 'A', 'last_name' => 'D', 'email' => 'a@mail.co.uk', 'password' => 'password', 'date_of_birth' => '1990-01-01']);
        $u->forceFill(['is_admin' => true])->save();
        return $u;
    }

    private function comp(array $o = []): Competition
    {
        return Competition::create($o + ['type' => 'rapid', 'slug' => 'c-'.uniqid(), 'title' => 'Mouse', 'price_pence' => 99, 'max_tickets' => 100, 'status' => 'live',
            'opens_at' => now()->subDay(), 'closes_at' => now()->addDay(), 'skill_question' => 'Q?', 'skill_options' => ['A', 'B'], 'skill_answer' => 0]);
    }

    public function test_seeded_faqs_and_categories_fill_in_settings(): void
    {
        $c = $this->getJson('/api/content')->assertOk()->json();
        $this->assertCount(8, $c['faqs']);
        $this->assertStringContainsString('lasts 28 days', collect($c['faqs'])->firstWhere('question', 'What is site credit?')['answer']);
        $this->assertSame('consoles', $c['categories'][0]['slug']);
    }

    public function test_admin_manages_categories_and_drops_filter_by_them(): void
    {
        $a = $this->admin();
        $id = $this->actingAs($a)->postJson('/api/admin/content/categories', ['name' => 'Consoles', 'active' => true])->assertOk()->json('category.id');
        $this->assertSame('consoles-2', Category::find($id)->slug); // seeded "consoles" already exists
        $console = Category::query()->where('slug', 'consoles')->first();
        $this->comp(['title' => 'PS5', 'category_id' => $console->id]);
        $this->comp(['title' => 'Mouse']);
        $titles = collect($this->getJson('/api/competitions?category=consoles')->json('competitions'))->pluck('title');
        $this->assertSame(['PS5'], $titles->all());
        $this->assertSame('Consoles', $this->getJson('/api/competitions?category=consoles')->json('competitions.0.category.name'));

        $this->actingAs($a)->deleteJson("/api/admin/content/categories/{$console->id}")->assertOk();
        $this->assertNull(Competition::query()->where('title', 'PS5')->value('category_id'));
    }

    public function test_banners_respect_dates_and_links_must_be_safe(): void
    {
        $a = $this->admin();
        $this->actingAs($a)->postJson('/api/admin/content/banners', ['title' => 'Now', 'link_url' => '/competitions', 'active' => true])->assertOk();
        $this->actingAs($a)->postJson('/api/admin/content/banners', ['title' => 'Later', 'starts_at' => now()->addDay()->toIso8601String(), 'active' => true])->assertOk();
        $this->actingAs($a)->postJson('/api/admin/content/banners', ['title' => 'Bad', 'link_url' => 'javascript:alert(1)'])->assertStatus(422);
        $this->actingAs($a)->postJson('/api/admin/content/banners', ['title' => 'Bad', 'image_url' => 'http://evil.example/x.png'])->assertStatus(422);
        $this->assertSame(['Now'], collect($this->getJson('/api/content')->json('banners'))->pluck('title')->all());
    }

    public function test_players_cannot_edit_content_and_announcement_link_is_checked(): void
    {
        $p = User::create(['name' => 'P', 'first_name' => 'P', 'last_name' => 'L', 'email' => 'p@mail.co.uk', 'password' => 'password', 'date_of_birth' => '1990-01-01']);
        $this->actingAs($p)->postJson('/api/admin/content/faqs', ['question' => 'Q', 'answer' => 'A'])->assertForbidden();
        $this->actingAs($this->admin())->putJson('/api/admin/settings', ['settings' => ['announcement_link' => 'javascript:alert(1)']])->assertStatus(422);
    }

    /** The live site caches in the database, which serialises: a cached copy must come back as plain lists. */
    public function test_public_content_survives_a_serialising_cache(): void
    {
        config(['cache.default' => 'file']);
        \Illuminate\Support\Facades\Cache::store('file')->forget('public.content');
        try {
            $first = $this->getJson('/api/content')->assertOk()->json();
            $again = $this->getJson('/api/content')->assertOk()->json();
            $this->assertSame($first, $again);
            foreach (['categories', 'faqs', 'banners'] as $k) {
                $this->assertTrue(array_is_list($again[$k]), "$k is not a list after a cache hit");
            }
            $this->assertNotEmpty($again['faqs']);
            $this->assertArrayHasKey('question', $again['faqs'][0]);
        } finally {
            \Illuminate\Support\Facades\Cache::store('file')->forget('public.content');
        }
    }
}
