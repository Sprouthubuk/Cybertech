<?php

namespace App\Support;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/** Time-based one-time codes (authenticator apps) plus one-off recovery codes. */
class TwoFactor
{
    public static function engine(): Google2FA
    {
        return new Google2FA();
    }

    public static function enabled(User $u): bool
    {
        return $u->two_factor_confirmed_at !== null && $u->two_factor_secret;
    }

    public static function newSecret(): string
    {
        return self::engine()->generateSecretKey(32);
    }

    public static function qrSvg(User $u, string $secret): string
    {
        $url = self::engine()->getQRCodeUrl('CyberTech Vaults', $u->email, $secret);
        return (new Writer(new ImageRenderer(new RendererStyle(220, 2), new SvgImageBackEnd())))->writeString($url);
    }

    /** Checks a 6-digit code (allowing ±30 seconds) and refuses one that has already been used. */
    public static function verify(User $u, string $code): bool
    {
        $code = preg_replace('/\D/', '', $code);
        if (strlen($code) !== 6 || ! $u->two_factor_secret) return false;
        $step = self::engine()->verifyKeyNewer($u->two_factor_secret, $code, $u->two_factor_last_step, 1);
        if ($step === false) return false;
        $u->forceFill(['two_factor_last_step' => $step === true ? (int) floor(time() / 30) : $step])->save();
        return true;
    }

    public static function newRecoveryCodes(): array
    {
        return collect(range(1, 8))->map(fn () => Str::upper(Str::random(5).'-'.Str::random(5)))->all();
    }

    /** Uses up a recovery code if it matches. */
    public static function useRecoveryCode(User $u, string $code): bool
    {
        $code = Str::upper(trim($code));
        $codes = $u->two_factor_recovery_codes ?? [];
        foreach ($codes as $i => $c) {
            if (hash_equals($c, $code)) {
                unset($codes[$i]);
                $u->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();
                return true;
            }
        }
        return false;
    }
}
