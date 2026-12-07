<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Preview link: lets someone without an admin account (e.g. the solicitor) see the whole site while
 * pre-launch mode is on. One link at a time; making a new one stops the old one working.
 * The token is kept out of Setting::DEFAULTS so it never appears in the public settings feed.
 */
class PreviewController extends Controller
{
    private const KEY = 'preview_token';

    public function show()
    {
        $token = Setting::get(self::KEY);
        if (! $token) { $token = Str::random(40); Setting::put(self::KEY, $token); }
        return ['token' => $token];
    }

    public function rotate()
    {
        $token = Str::random(40);
        Setting::put(self::KEY, $token);
        return ['token' => $token];
    }

    /** Public, rate-limited: is this preview token the current one? */
    public function check(Request $r)
    {
        $given = (string) $r->input('token');
        $token = (string) Setting::get(self::KEY);
        return ['ok' => $token !== '' && strlen($given) === 40 && hash_equals($token, $given)];
    }
}
