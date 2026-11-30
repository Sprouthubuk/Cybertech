# Forge deploy script: CyberTech Vaults API site (Laravel lives in /backend)
# Paste into Site > Deployments > Deploy script. Zero-downtime deployments: OFF.
set -e
cd $FORGE_SITE_PATH
git pull origin $FORGE_SITE_BRANCH

cd backend
# Forge's Environment panel edits the repo-root .env; Laravel reads backend/.env.
[ -e .env ] || ln -s ../.env .env

$FORGE_COMPOSER install --no-dev --no-interaction --prefer-dist --optimize-autoloader

( flock -w 10 9 || exit 1
    echo 'Restarting FPM...'; sudo -S service $FORGE_PHP_FPM reload ) 9>/tmp/fpmlock

$FORGE_PHP artisan migrate --force
$FORGE_PHP artisan optimize:clear
$FORGE_PHP artisan config:cache
$FORGE_PHP artisan route:cache
$FORGE_PHP artisan view:cache
