# Forge deploy script: API site (Laravel site type, Root directory /backend, Web directory /public)
set -e
cd /home/forge/cybertech-api.on-forge.com
git pull origin $FORGE_SITE_BRANCH
cd backend
$FORGE_COMPOSER install --no-dev --no-interaction --prefer-dist --optimize-autoloader
sudo -S service $FORGE_PHP_FPM reload
$FORGE_PHP artisan migrate --force
$FORGE_PHP artisan optimize:clear
$FORGE_PHP artisan config:cache
$FORGE_PHP artisan route:cache
$FORGE_PHP artisan view:cache
$FORGE_PHP artisan queue:restart
