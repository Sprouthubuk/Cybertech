#!/bin/bash
# Runs the security probe and the concurrency (race) checks against a throwaway copy of the API on the server:
# its own empty test database (ctv_test), fake payments, local randomness, no email or Omnisend.
# The live site and its database are not touched. Run tools/server-test.sh start first (it prepares the copy).
#   bash tools/server-probe.sh start | status
W=/tmp/ctv-tests
case "$1" in
  start)
    [ -d $W/backend/vendor ] || { echo "run server-test.sh start first"; exit 1; }
    nohup bash -c "
      cd $W/backend
      export APP_ENV=local APP_DEBUG=false DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=ctv_test
      export DB_USERNAME=\$(grep -E '^DB_USERNAME=' /home/forge/cybertech-api.on-forge.com/backend/.env | cut -d= -f2- | tr -d '\"')
      export DB_PASSWORD=\$(grep -E '^DB_PASSWORD=' /home/forge/cybertech-api.on-forge.com/backend/.env | cut -d= -f2- | tr -d '\"')
      export PAYMENT_GATEWAY=fake MAIL_MAILER=log QUEUE_CONNECTION=sync CACHE_STORE=array OMNISEND_API_KEY= RESEND_API_KEY=
      export REQUIRE_STAFF_2FA=false VERITY_BEACON=local VERITY_OWNER_PEPPER=probe VERITY_REF_PREFIX=PROBE-
      export VERITY_SEED_KEY=base64:\$(head -c 32 /dev/urandom | base64)
      [ \"\$DB_DATABASE\" = ctv_test ] || exit 1
      php artisan migrate:fresh --seed --force > $W/probe.log 2>&1
      PHP_CLI_SERVER_WORKERS=8 php artisan serve --port=8091 > $W/serve.log 2>&1 &
      SERVE=\$!
      # Front end: build the same commit and point it at the throwaway API.
      rm -rf $W/frontend; git -C /home/forge/cybertech-api.on-forge.com archive HEAD frontend | tar x -C $W
      FE=\$(ls -d /home/forge/*/frontend/node_modules 2>/dev/null | grep -v ctv-tests | head -1)
      ( cd $W/frontend && { [ -n \"\$FE\" ] && cp -r \"\$FE\" node_modules && npm install --no-audit --no-fund >/dev/null 2>&1 || npm ci --no-audit --no-fund >/dev/null 2>&1; } && npm run build > $W/fe-build.log 2>&1 )
      ( cd $W/frontend && HOST=127.0.0.1 PORT=4391 API_URL=http://127.0.0.1:8091/api node dist/server/entry.mjs > $W/fe.log 2>&1 & echo \$! > $W/fe.pid )
      sleep 4
      sed -e \"s#http://127.0.0.1:8000/api#http://127.0.0.1:8091/api#\" -e \"s#http://127.0.0.1:4321#http://127.0.0.1:4391#\" -e \"s#/home/claude/cybertech/backend#$W/backend#\" tests/Live/security-probe.py > $W/probe.py
      echo '=== SECURITY PROBE' >> $W/probe.log
      timeout 300 python3 $W/probe.py >> $W/probe.log 2>&1
      echo '=== RACE' >> $W/probe.log
      php tests/Concurrency/setup.php > $W/race.json 2>> $W/probe.log
      timeout 120 python3 tests/Concurrency/race.py $W/race.json http://127.0.0.1:8091 >> $W/probe.log 2>&1
      php tests/Concurrency/check.php $W/race.json >> $W/probe.log 2>&1
      kill \$SERVE; pkill -f 'artisan serve --port=8091'; pkill -f 'server.php.*8091'; kill \$(cat $W/fe.pid) 2>/dev/null
      echo PROBE-DONE >> $W/probe.log
    " > $W/probe-runner.log 2>&1 &
    echo started
    ;;
  status)
    echo "pass=$(grep -c '^PASS' $W/probe.log) fail=$(grep -c '^FAIL' $W/probe.log)"; tail -2 $W/fe-build.log 2>/dev/null
    grep -E "^FAIL|Error|Exception|===|holds|tickets|wallet|free tickets|points|PROBE-DONE|^[A-F] " $W/probe.log | cut -c1-200 | head -60
    tail -3 $W/probe-runner.log
    ;;
esac
