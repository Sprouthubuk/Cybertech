<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WaitlistSignup;
use App\Services\Omnisend;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Public pre-launch sign-up (email and/or SMS). */
class WaitlistController extends Controller
{
    public function store(Request $r, Omnisend $omnisend)
    {
        $done = ['ok' => true];
        // Hidden field that people never see; bots fill it in. Pretend it worked.
        if (filled($r->input('website'))) return $done;

        $data = $r->validate([
            'email' => 'required|email|max:190',
            'first_name' => 'nullable|string|max:60',
            'email_opt_in' => 'boolean',
            'sms_opt_in' => 'boolean',
            'phone' => ['nullable', 'string', 'max:30', 'required_if_accepted:sms_opt_in', function ($a, $v, $fail) { if ($v && ! Omnisend::phone($v)) $fail('Enter a valid UK mobile number, e.g. 07700 900123.'); }],
            'adult' => 'accepted',
            'source' => 'nullable|string|max:60',
            'campaign' => 'nullable|string|max:80',
        ], [
            'adult.accepted' => 'Please confirm you are 18 or over and live in the UK.',
            'phone.required_if_accepted' => 'Enter your mobile number to get text alerts.',
            'email.email' => 'Enter a valid email address.',
        ]);
        $wantsEmail = $r->boolean('email_opt_in');
        $wantsSms = $r->boolean('sms_opt_in');
        if (! $wantsEmail && ! $wantsSms) throw ValidationException::withMessages(['email_opt_in' => 'Choose email alerts, text alerts or both.']);

        $email = strtolower(trim($data['email']));
        $s = WaitlistSignup::query()->firstOrNew(['email' => $email]);
        if (filled($data['first_name'] ?? null)) $s->first_name = Str::limit(trim(strip_tags($data['first_name'])), 60, '');
        // Signing up again only ever adds consent; unsubscribing is done from the link in any message.
        if ($wantsEmail && ! $s->email_opt_in) { $s->email_opt_in = true; $s->email_consent_at = now(); }
        if ($wantsSms) {
            $phone = Omnisend::phone($data['phone']);
            if (! $s->sms_opt_in || $s->phone !== $phone) $s->sms_consent_at = now();
            $s->sms_opt_in = true;
            $s->phone = $phone;
        }
        if (! $s->exists) { // first visit decides where they came from
            $s->source = self::tag($data['source'] ?? null, 60) ?? 'direct';
            $s->campaign = self::tag($data['campaign'] ?? null, 80);
        }
        $s->user_id ??= User::query()->where('email', $email)->value('id');
        $s->save();
        $omnisend->queueWaitlist($s);

        // Same answer for new and returning emails, so the list can't be probed.
        return $done;
    }

    /** utm values are free text in a link anyone can edit: keep them short and tidy. */
    private static function tag(?string $v, int $max): ?string
    {
        $v = Str::of((string) $v)->lower()->replaceMatches('/[^a-z0-9._ -]/', '')->trim()->limit($max, '')->value();
        return $v === '' ? null : $v;
    }
}
