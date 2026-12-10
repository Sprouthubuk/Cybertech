#!/bin/bash
# Runs the backend test suite on the Forge server in a throwaway copy of the deployed code.
# Tests use a separate, empty MySQL database (ctv_test, wiped by each test) and a fresh .env from .env.example,
# so no real keys, live data, emails or payments are touched. The live site is not affected.
#
#   bash tools/server-test.sh start [filter]   # starts in the background
#   bash tools/server-test.sh status           # shows progress / results
ROOT=/home/forge/cybertech-api.on-forge.com
W=/tmp/ctv-tests
case "$1" in
  start)
    rm -rf "$W"; mkdir -p "$W"
    FILTER="$2"
    nohup bash -c "
      set -e
      git -C $ROOT archive HEAD backend tools | tar x -C $W
      cd $W/backend
      mkdir -p tests/Unit
      cp .env.example .env
      cp -r $ROOT/backend/vendor ./vendor
      composer install --no-interaction --no-progress --no-scripts > $W/composer.log 2>&1
      php artisan key:generate --force >> $W/composer.log 2>&1
      # The server's PHP has no SQLite, so use an empty MySQL database of our own. Credentials come from the
      # live .env without being printed; DB_DATABASE is always the separate test database.
      export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=ctv_test
      export DB_USERNAME=\$(grep -E '^DB_USERNAME=' $ROOT/backend/.env | cut -d= -f2- | tr -d '\"')
      export DB_PASSWORD=\$(grep -E '^DB_PASSWORD=' $ROOT/backend/.env | cut -d= -f2- | tr -d '\"')
      MYSQL_PWD=\"\$DB_PASSWORD\" mysql -u \"\$DB_USERNAME\" -h 127.0.0.1 -e 'CREATE DATABASE IF NOT EXISTS ctv_test'
      php artisan test ${FILTER:+--filter=$FILTER} > $W/test.log 2>&1 || true
      echo ALL-DONE >> $W/test.log
    " > $W/runner.log 2>&1 &
    echo "started in $W"
    ;;
  status)
    echo "--- runner"; tail -n 5 $W/runner.log 2>/dev/null
    echo "--- composer"; tail -n 3 $W/composer.log 2>/dev/null
    echo "--- tests"; grep -E "FAIL|✗|⨯|Tests:|Duration|ALL-DONE|Error|Exception" $W/test.log 2>/dev/null | head -60
    ;;
  log)
    sed -n "${2:-1},${3:-200}p" $W/test.log
    ;;
esac
