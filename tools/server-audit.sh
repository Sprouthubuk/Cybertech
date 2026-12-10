#!/bin/bash
# Read-only health and config report for the live API server. Prints whether secrets are set, never their values.
#   bash tools/server-audit.sh
ROOT=/home/forge/cybertech-api.on-forge.com
cd $ROOT/backend || exit 1
val() { grep -E "^$1=" .env | tail -1 | cut -d= -f2- | tr -d '"'; }
set_or_empty() { [ -n "$(val $1)" ] && echo SET || echo EMPTY; }
echo "== app"
for k in APP_ENV APP_DEBUG APP_URL FRONTEND_URL LOG_LEVEL LOG_STACK QUEUE_CONNECTION CACHE_STORE SESSION_DRIVER MAIL_MAILER MAIL_FROM_ADDRESS PAYMENT_GATEWAY CASHFLOWS_LIVE REQUIRE_STAFF_2FA; do echo "$k=$(val $k)"; done
for k in APP_KEY DB_PASSWORD RESEND_API_KEY CASHFLOWS_API_KEY CASHFLOWS_CONFIGURATION_ID CASHFLOWS_DEBIT_API_KEY CASHFLOWS_DEBIT_CONFIGURATION_ID OMNISEND_API_KEY; do echo "$k: $(set_or_empty $k)"; done
echo "== effective config"
php artisan about --only=environment,drivers 2>/dev/null | grep -vE "^\s*$" | head -30
php artisan tinker --execute="echo 'gateway='.config('services.payment_gateway', '?').' prelaunch='.json_encode(\App\Models\Setting::get('prelaunch_mode')).' maintenance='.json_encode(\App\Models\Setting::get('maintenance_mode')).PHP_EOL;" 2>&1 | tail -1
echo "== schedule"
crontab -l 2>/dev/null | grep -v '^#' | head -5
php artisan schedule:list 2>/dev/null | head -20
echo "== queue workers"
ps aux | grep -E "queue:work|artisan queue" | grep -v grep | awk '{print $11,$12,$13,$14,$15,$16}' | head -5
echo "failed_jobs=$(php artisan tinker --execute="echo DB::table('failed_jobs')->count();" 2>/dev/null | tail -1)"
echo "== recent log errors (types only)"
LOG=$(ls -t storage/logs/*.log 2>/dev/null | head -1); echo "log: $LOG"
grep -oE "production\.(ERROR|CRITICAL|ALERT|EMERGENCY): [^{]{0,140}" $LOG 2>/dev/null | sort | uniq -c | sort -rn | head -15
echo "== disk / php / versions"
df -h / | tail -1; php -v | head -1; mysql --version 2>/dev/null | head -1
git -C $ROOT log -1 --format='deployed %h %cr'
echo "== composer audit"
composer audit --no-interaction --format=plain 2>&1 | tail -15
echo "== storage"
ls -la public | grep storage; du -sh storage/app 2>/dev/null
echo "== backups"
ls /home/forge/.forge 2>/dev/null | grep -i backup | head; crontab -l 2>/dev/null | grep -i backup | head -3
