<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Present;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $r)
    {
        $data = $r->validate([
            'first_name' => 'required|string|max:60',
            'last_name' => 'required|string|max:60',
            'username' => 'required|alpha_dash|min:3|max:24|unique:users,username',
            'email' => 'required|email|max:190|unique:users,email',
            'password' => 'required|string|min:8',
            'date_of_birth' => ['required', 'date_format:d/m/Y'],
            'marketing_opt_in' => 'boolean',
            'sms_opt_in' => 'boolean',
            'phone' => ['nullable', 'string', 'max:30', 'required_if_accepted:sms_opt_in', function ($a, $v, $fail) { if ($v && ! \App\Services\Omnisend::phone($v)) $fail('Enter a valid mobile number, e.g. 07700 900123.'); }],
            'agree' => 'accepted',
        ], ['date_of_birth.date_format' => 'Enter your date of birth as DD/MM/YYYY.', 'agree.accepted' => 'Please confirm you are 18+ and accept the terms.']);

        $dob = Carbon::createFromFormat('d/m/Y', $data['date_of_birth'])->startOfDay();
        if ($dob->diffInYears(now()) < 18) throw ValidationException::withMessages(['date_of_birth' => 'You must be 18 or over to play.']);

        $user = User::create([
            'name' => $data['first_name'].' '.$data['last_name'],
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'username' => $data['username'],
            'email' => strtolower($data['email']),
            'password' => $data['password'],
            'date_of_birth' => $dob,
            'marketing_opt_in' => (bool) ($data['marketing_opt_in'] ?? false),
            'sms_opt_in' => (bool) ($data['sms_opt_in'] ?? false),
            'phone' => $data['phone'] ?? null,
        ]);
        $user->forceFill(\App\Support\Attribution::from($r))->save(); // which tagged link they first came from, if known
        // Record when marketing consent was given (needed for UK email/SMS rules and Omnisend).
        $user->forceFill([
            'email_consent_at' => $user->marketing_opt_in ? now() : null,
            'sms_consent_at' => $user->sms_opt_in ? now() : null,
        ])->save();
        $user->refresh();
        self::adoptWaitlist($user);
        app(\App\Services\Omnisend::class)->event($user, \App\Services\Omnisend::SIGNED_UP, [
            'username' => $user->username, 'clearance_tier' => 'Bronze',
            'free_draw_url' => rtrim(config('services.frontend_url'), '/').'/competitions?type=free',
        ]);

        return response()->json(['token' => $user->createToken('web')->plainTextToken, 'user' => Present::user($user)], 201);
    }

    /**
     * Someone on the pre-launch list has made an account: link them, and keep the alerts they already
     * asked for (not ticking the box again at sign-up is not the same as unsubscribing).
     */
    private static function adoptWaitlist(User $user): void
    {
        $s = \App\Models\WaitlistSignup::query()->where('email', $user->email)->first();
        if (! $s) return;
        $s->forceFill(['user_id' => $user->id])->save();
        $fill = [];
        if ($s->email_opt_in && ! $user->marketing_opt_in) $fill += ['marketing_opt_in' => true, 'email_consent_at' => $s->email_consent_at];
        if ($s->sms_opt_in && ! $user->sms_opt_in && (! $user->phone || \App\Services\Omnisend::phone($user->phone) === $s->phone)) {
            $fill += ['sms_opt_in' => true, 'sms_consent_at' => $s->sms_consent_at, 'phone' => $user->phone ?: $s->phone];
        }
        if ($fill) { $user->forceFill($fill)->save(); $user->refresh(); }
    }

    public function login(Request $r)
    {
        $data = $r->validate(['email' => 'required|email', 'password' => 'required|string']);
        $user = User::query()->where('email', strtolower($data['email']))->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'Those details don\'t match an account.']);
        }
        if ($user->closed_at) {
            throw ValidationException::withMessages(['email' => 'This account has been closed. If you want to talk to us about it, email '.\App\Models\Setting::get('support_email', 'support@cybertechvaults.co.uk').'.']);
        }
        if (\App\Support\TwoFactor::enabled($user)) {
            // Password was right; now the code from their authenticator app.
            return ['two_factor' => true, 'challenge' => \App\Http\Controllers\Api\TwoFactorController::challengeFor($user)];
        }
        return ['token' => $user->createToken('web')->plainTextToken, 'user' => Present::user($user)];
    }

    public function forgot(Request $r)
    {
        $r->validate(['email' => 'required|email']);
        \App\Support\Mail::safely(fn () => Password::sendResetLink(['email' => strtolower($r->input('email'))]));
        // Same answer whether or not the account exists, so emails can't be probed.
        return ['ok' => true, 'message' => 'If that email has an account, a reset link is on its way.'];
    }

    public function reset(Request $r)
    {
        $data = $r->validate(['token' => 'required', 'email' => 'required|email', 'password' => 'required|string|min:8|confirmed']);
        $reset = fn (string $broker) => Password::broker($broker)->reset(
            ['email' => strtolower($data['email']), 'token' => $data['token'], 'password' => $data['password'], 'password_confirmation' => $r->input('password_confirmation')],
            function (User $user, string $password) {
                $user->forceFill(['password' => $password])->save();
                $user->tokens()->delete(); // sign out everywhere
            }
        );
        $status = $reset('users');
        // Staff invite links last longer (3 days) than normal reset links.
        if ($status === Password::INVALID_TOKEN && User::query()->where('email', strtolower($data['email']))->where('is_admin', true)->exists()) {
            $status = $reset('staff_invites');
        }
        if ($status !== Password::PASSWORD_RESET) throw ValidationException::withMessages(['email' => 'This reset link is invalid or has expired.']);
        return ['ok' => true];
    }

    public function logout(Request $r)
    {
        $r->user()->currentAccessToken()?->delete();
        return ['ok' => true];
    }

    public function me(Request $r)
    {
        return ['user' => Present::user($r->user())];
    }
}
