<?php

namespace App\Support;

use Throwable;

/**
 * Emails must never break the money path: a mail-server outage is logged, not thrown,
 * so a paid order or a draw still completes.
 */
class Mail
{
    public static function safely(callable $send): void
    {
        try {
            $send();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
