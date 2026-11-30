<?php

use Illuminate\Support\Facades\Schedule;

// Server cron: * * * * * cd /path/to/backend && php artisan schedule:run >> /dev/null 2>&1
Schedule::command('ctv:close-competitions')->everyMinute()->withoutOverlapping();
Schedule::command('ctv:expire-orders')->everyFiveMinutes()->withoutOverlapping();
