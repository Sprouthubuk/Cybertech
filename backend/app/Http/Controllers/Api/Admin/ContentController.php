<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Banner;
use App\Models\Category;
use App\Models\Faq;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Admin: categories, FAQs and homepage banners. */
class ContentController extends Controller
{
    private const MODELS = ['categories' => Category::class, 'faqs' => Faq::class, 'banners' => Banner::class];

    private function rules(string $kind): array
    {
        return match ($kind) {
            'categories' => ['name' => 'required|string|max:60', 'sort' => 'nullable|integer|min:0', 'active' => 'boolean'],
            'faqs' => ['question' => 'required|string|max:255', 'answer' => 'required|string|max:5000', 'sort' => 'nullable|integer|min:0', 'active' => 'boolean'],
            'banners' => ['title' => 'required|string|max:120', 'subtitle' => 'nullable|string|max:255', 'image_url' => ['nullable', 'string', 'max:500', 'regex:#^(/media/|https://)#'],
                'link_url' => ['nullable', 'string', 'max:500', 'regex:#^(/|https://)#'], 'button_text' => 'nullable|string|max:40', 'sort' => 'nullable|integer|min:0', 'active' => 'boolean',
                'starts_at' => 'nullable|date', 'ends_at' => 'nullable|date|after:starts_at'],
        };
    }

    private function model(string $kind): string
    {
        return self::MODELS[$kind] ?? abort(404);
    }

    public function index()
    {
        return [
            'categories' => Category::query()->withCount('competitions')->orderBy('sort')->orderBy('name')->get(),
            'faqs' => Faq::query()->orderBy('sort')->get(),
            'banners' => Banner::query()->orderBy('sort')->get(),
        ];
    }

    public function store(Request $r, string $kind)
    {
        $m = $this->model($kind);
        $data = $r->validate($this->rules($kind));
        $data['sort'] ??= ((int) $m::query()->max('sort')) + 1;
        if ($kind === 'categories') $data['slug'] = $this->slug($data['name']);
        $row = $m::create($data);
        Cache::forget('public.content');
        return [$kind === 'faqs' ? 'faq' : Str::singular($kind) => $row];
    }

    public function update(Request $r, string $kind, int $id)
    {
        $m = $this->model($kind);
        $row = $m::query()->findOrFail($id);
        $row->update($r->validate($this->rules($kind)));
        Cache::forget('public.content');
        return ['ok' => true];
    }

    public function destroy(string $kind, int $id)
    {
        $m = $this->model($kind);
        $m::query()->findOrFail($id)->delete(); // a deleted category just leaves its drops uncategorised
        Cache::forget('public.content');
        return ['ok' => true];
    }

    private function slug(string $name): string
    {
        $base = Str::slug($name) ?: 'category';
        $slug = $base;
        for ($i = 2; Category::query()->where('slug', $slug)->exists(); $i++) $slug = "$base-$i";
        return $slug;
    }
}
