<?php

namespace App\Services;

/**
 * Encrypted ticket codes (CTV-XXXX-XXXX-XXXX).
 *
 * Each code is an HMAC of the competition and ticket number keyed with the app key,
 * so a code can't be guessed or forged, and the server can always prove which
 * ticket a code belongs to.
 */
class TicketCodes
{
    public static function make(int $competitionId, int|string $number): string
    {
        $h = strtoupper(hash_hmac('sha256', "ctv:{$competitionId}:{$number}", (string) config('app.key')));

        return 'CTV-'.substr($h, 0, 4).'-'.substr($h, 4, 4).'-'.substr($h, 8, 4);
    }

    public static function normalise(string $code): string
    {
        $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
        if (str_starts_with($c, 'CTV')) {
            $c = substr($c, 3);
        }

        return strlen($c) === 12 ? 'CTV-'.substr($c, 0, 4).'-'.substr($c, 4, 4).'-'.substr($c, 8, 4) : '';
    }
}
