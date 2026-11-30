# Concurrency checks

Fires parallel requests at a running API to prove the money and ticket rules hold under load.
Run against MySQL/MariaDB (SQLite serialises writes, so it can't show races), never in production.

```bash
PHP_CLI_SERVER_WORKERS=8 php artisan serve &
php tests/Concurrency/setup.php > /tmp/race.json
python3 tests/Concurrency/race.py /tmp/race.json http://127.0.0.1:8000
php tests/Concurrency/check.php /tmp/race.json
```

Expected: at most 5 holds on the 10-ticket drop, every confirm `paid` (no 500s), 10 tickets with no
duplicate numbers, wallet never below zero, one free entry, and each tier bonus paid once
(Silver 200 + Gold 500 for the Bronze-to-Gold player).
