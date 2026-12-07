<?php

namespace App\Support;

use Illuminate\Support\Str;

/** Tidy utm_source / utm_campaign values (free text from a link anyone can edit). */
class Attribution
{
    public static function clean(?string $v, int $max): ?string
    {
        $v = Str::of((string) $v)->lower()->replaceMatches('/[^a-z0-9._ -]/', '')->trim()->limit($max, '')->value();
        return $v === '' ? null : $v;
    }

    /** ['source' => ..., 'campaign' => ...] from a request, both optional. */
    public static function from(\Illuminate\Http\Request $r): array
    {
        return ['source' => self::clean($r->input('source'), 60), 'campaign' => self::clean($r->input('campaign'), 80)];
    }
}
