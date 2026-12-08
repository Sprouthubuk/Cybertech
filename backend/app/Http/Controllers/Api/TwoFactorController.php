<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Present;
use App\Support\TwoFactor;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class TwoFactorController extends Controller
{
    /** Short-lived proof that the password step passed (5 minutes). */
    public static function challengeFor(User $u): string
    {
        return Crypt::encryptString(json_encode(['u' => $u->id, 'exp' => now()->addMinutes(5)->timestamp]));
    }

    /** Second login step: a code from the app or a recovery code. */
    public function challenge(Request $r)
    {
        $r->validate(['challenge' => 'required|string', 'code' => 'nullable|string|max:20', 'recovery_code' => 'nullable|string|max:20']);
        try { $p = json_decode(Crypt::decryptString($r->input('challenge')), true); } catch (DecryptException) { $p = null; }
        if (! $p || ($p['exp'] ?? 0) < now()->timestamp) throw ValidationException::withMessages(['code' => 'That took too long. Please sign in again.']);
        $user = User::query()->find($p['u']);
        if (! $user || ! TwoFactor::enabled($user)) throw ValidationException::withMessages(['code' => 'Please sign in again.']);

        $key = '2fa|'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) throw ValidationException::withMessages(['code' => 'Too many wrong codes. Wait a few minutes and try again.']);
        $ok = $r->filled('recovery_code') ? TwoFactor::useRecoveryCode($user, $r->input('recovery_code')) : TwoFactor::verify($user, (string) $r->input('code'));
        if (! $ok) {
            RateLimiter::hit($key, 300);
            throw ValidationException::withMessages(['code' => $r->filled('recovery_code') ? 'That recovery code isn\'t valid or has been used.' : 'That code isn\'t right. Check your app and try again.']);
        }
        RateLimiter::clear($key);
        return ['token' => $user->createToken('web')->plainTextToken, 'user' => Present::user($user)];
    }

    public function status(Request $r)
    {
        $u = $r->user();
        return ['enabled' => TwoFactor::enabled($u), 'recovery_codes_left' => count($u->two_factor_recovery_codes ?? []), 'required' => (bool) $u->is_admin];
    }

    /** Start setup: needs the password, returns a QR code and the key for typing in by hand. */
    public function setup(Request $r)
    {
        $r->validate(['password' => 'required|string']);
        $u = $r->user();
        if (! Hash::check($r->input('password'), $u->password)) throw ValidationException::withMessages(['password' => 'That password isn\'t right.']);
        if (TwoFactor::enabled($u)) throw ValidationException::withMessages(['password' => 'Two-factor sign-in is already on.']);
        $secret = TwoFactor::newSecret();
        $u->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null])->save();
        return ['qr_svg' => TwoFactor::qrSvg($u, $secret), 'secret' => trim(chunk_split($secret, 4, ' '))];
    }

    /** Finish setup with the first code from the app; returns recovery codes (shown once). */
    public function confirm(Request $r)
    {
        $r->validate(['code' => 'required|string|max:20']);
        $u = $r->user();
        if (TwoFactor::enabled($u) || ! $u->two_factor_secret) throw ValidationException::withMessages(['code' => 'Start setup again.']);
        if (! TwoFactor::verify($u, $r->input('code'))) throw ValidationException::withMessages(['code' => 'That code isn\'t right. Make sure your phone\'s clock is set automatically and try the newest code.']);
        $codes = TwoFactor::newRecoveryCodes();
        $u->forceFill(['two_factor_confirmed_at' => now(), 'two_factor_enabled' => true, 'two_factor_recovery_codes' => $codes])->save();
        $current = $u->currentAccessToken();
        $u->tokens()->when($current instanceof \Laravel\Sanctum\PersonalAccessToken, fn ($q) => $q->where('id', '!=', $current->id))->delete(); // sign out other sessions
        return ['recovery_codes' => $codes, 'user' => Present::user($u->fresh())];
    }

    public function newRecoveryCodes(Request $r)
    {
        $r->validate(['code' => 'required|string|max:20']);
        $u = $r->user();
        if (! TwoFactor::enabled($u) || ! TwoFactor::verify($u, $r->input('code'))) throw ValidationException::withMessages(['code' => 'That code isn\'t right.']);
        $codes = TwoFactor::newRecoveryCodes();
        $u->forceFill(['two_factor_recovery_codes' => $codes])->save();
        return ['recovery_codes' => $codes];
    }

    /** Players may turn it off; staff can't (an owner can reset it for them if they lose their phone). */
    public function disable(Request $r)
    {
        $r->validate(['password' => 'required|string', 'code' => 'required|string|max:20']);
        $u = $r->user();
        abort_if($u->is_admin, 403, 'Staff accounts must keep two-factor sign-in on.');
        if (! Hash::check($r->input('password'), $u->password) || ! TwoFactor::verify($u, $r->input('code'))) throw ValidationException::withMessages(['code' => 'Password or code isn\'t right.']);
        self::clear($u);
        return ['ok' => true];
    }

    public static function clear(User $u): void
    {
        $u->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null, 'two_factor_enabled' => false])->save();
    }
}
