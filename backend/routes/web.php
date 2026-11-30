<?php

use Illuminate\Support\Facades\Route;

// The API has no public pages; send stray visitors to the Astro site.
Route::get('/', fn () => redirect()->away(config('services.frontend_url')));
