<?php

use Illuminate\Support\Facades\Schedule;
use RaffleLabs\Verity\Facades\Verity;

// Server cron: * * * * * cd /path/to/backend && php artisan schedule:run >> /dev/null 2>&1
Schedule::command('ctv:close-competitions')->everyMinute()->withoutOverlapping();
Schedule::command('ctv:expire-orders')->everyFiveMinutes()->withoutOverlapping();
// Main-draw winners are announced once revealed on the live draw (or at the fallback time).
Schedule::command('ctv:announce-draws')->everyMinute()->withoutOverlapping();
// Housekeeping: drop expired sign-in tokens and old password-reset links.
Schedule::command('sanctum:prune-expired --hours=24')->daily();
Schedule::command('auth:clear-resets')->daily();
// Site credit expiry (7-day promo / 28-day Safe) and 48h reminders; Omnisend sync.
Schedule::command('ctv:credit-expiry')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('ctv:closing-alerts')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('omnisend:flush')->everyMinute()->withoutOverlapping();
Schedule::command('omnisend:flush --prune --limit=0')->daily();

// RaffleLabs Verity: publish scheduled drops, close at the closing time, draw once the committed drand round is
// out, redraws, audit-chain checks and anchors. verity:process-due must run every minute.
Verity::schedule(app(Illuminate\Console\Scheduling\Schedule::class));
