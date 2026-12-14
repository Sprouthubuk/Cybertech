<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    protected $primaryKey = 'key';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['value' => 'array'];
    }

    /** Defaults agreed with CyberTech Vaults (V2 feedback). Admin can override any of them. */
    public const DEFAULTS = [
        'company_name' => 'CyberTech Vaults Ltd',
        'company_number' => 'SC906299',
        'registered_address' => 'Clyde Offices, 48 West George Street, Glasgow, G2 1BP',
        'postal_entry_address' => 'CyberTech Vaults, PO Box 312, Selby, YO8 1FT',
        'postal_address' => 'CyberTech Vaults, PO Box 312, Selby, YO8 1FT', // correspondence address shown in footers and on the contact page
        'support_email' => 'support@cybertechvaults.co.uk',
        'gateway' => 'Cashflows',
        'points_per_pound' => 100,
        'winner_photo_credit_pence' => 150,
        'winner_video_credit_pence' => 300,
        'credit_expiry_days' => 28,  // all prize credit (free-draw and Safe instant wins); 0 = never
        'basket_hold_minutes' => 10,
        'tiers' => [
            ['key' => 'bronze', 'name' => 'Bronze', 'points' => 0, 'bonus_pence' => 0, 'perks' => ['Free Launch Special entry', 'Draw alerts', 'Discord access']],
            ['key' => 'silver', 'name' => 'Silver', 'points' => 2500, 'bonus_pence' => 200, 'perks' => ['Everything in Bronze', '+£2.00 site credit on unlock', '24h early access to The Vault and The Safe']],
            ['key' => 'gold', 'name' => 'Gold', 'points' => 10000, 'bonus_pence' => 500, 'perks' => ['Everything in Silver', '+£5.00 site credit on unlock', '24h early access to The Vault and The Safe', 'Free Gold member draws', 'VIP Discord channel']],
        ],
        'stream_schedule' => [
            ['day' => 'Friday', 'time' => '20:00', 'title' => 'Vault Drop draw + Safe weekly draw'],
            ['day' => 'Sunday', 'time' => '19:00', 'title' => 'Rapid Extraction draws'],
        ],
        'socials' => ['youtube' => '', 'instagram' => '', 'facebook' => '', 'tiktok' => '', 'discord' => '', 'twitch' => ''], // empty = button hidden until set in admin
        'card_fee_percent' => 0,     // card processing fee % (for profit estimates in reports)
        'card_fee_fixed_pence' => 0, // fixed fee per card payment, in pence
        'credit_card_monthly_cap_pence' => 25000, // most a player can pay by credit card per calendar month, across all drops
        'announcement_active' => false, // bar across the top of every page
        'announcement_text' => '',
        'announcement_link' => '',
        'announcement_tone' => 'promo', // promo (teal) or info (neutral)
        'prelaunch_mode' => false, // on = visitors see only the pre-launch sign-up page (admins still see everything)
        'launch_at' => null,       // optional launch date/time (ISO) for the countdown on the pre-launch page
        'maintenance_mode' => false, // on = visitors see a 'back soon' page and checkout is closed (admins still see everything)
        'maintenance_message' => 'We\'re making some upgrades. Back very soon.',
    ];

    /** Settings loaded once per request (the cache store itself may be the database). */
    private static ?array $memo = null;

    public static function get(string $key, mixed $default = null): mixed
    {
        $all = static::$memo ??= Cache::rememberForever('settings.all', fn () => static::query()->pluck('value', 'key')->all());
        return $all[$key] ?? static::DEFAULTS[$key] ?? $default;
    }

    public static function put(string $key, mixed $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        Cache::forget('settings.all');
        static::$memo = null;
    }

    public static function allPublic(): array
    {
        $out = [];
        foreach (array_keys(static::DEFAULTS) as $k) $out[$k] = static::get($k);
        return $out;
    }
}
