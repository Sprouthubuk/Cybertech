<?php

use Illuminate\Support\Facades\Schedule;

// Server cron: * * * * * cd /path/to/backend && php artisan schedule:run >> /dev/null 2>&1
Schedule::command('ctv:close-competitions')->everyMinute()->withoutOverlapping();
Schedule::command('ctv:expire-orders')->everyFiveMinutes()->withoutOverlapping();
// Housekeeping: drop expired sign-in tokens and old password-reset links.
Schedule::command('sanctum:prune-expired --hours=24')->daily();
Schedule::command('auth:clear-resets')->daily();
// Site credit expiry (7-day promo / 28-day Safe) and 48h reminders; Omnisend sync.
Schedule::command('ctv:credit-expiry')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('ctv:closing-alerts')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('omnisend:flush')->everyMinute()->withoutOverlapping();
Schedule::command('omnisend:flush --prune --limit=0')->daily();
