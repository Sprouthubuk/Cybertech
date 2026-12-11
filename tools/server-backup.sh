#!/bin/bash
# Full database backup on the server, kept outside the web root. Prints only the file name and size.
#   bash tools/server-backup.sh        (run from the API site's backend folder or anywhere in the repo)
set -euo pipefail
cd "$(dirname "$0")/../backend"
get() { php artisan tinker --execute="echo config('database.connections.mysql.$1');" 2>/dev/null | tail -1; }
OUT="/home/forge/ctv-backup-$(date +%Y%m%d-%H%M%S).sql.gz"
CNF="$(mktemp)"; chmod 600 "$CNF"
printf '[client]\nuser=%s\npassword=%s\nhost=%s\nport=%s\n' "$(get username)" "$(get password)" "$(get host)" "$(get port)" > "$CNF"
mysqldump --defaults-extra-file="$CNF" --single-transaction --no-tablespaces --routines "$(get database)" | gzip > "$OUT"
rm -f "$CNF"; chmod 600 "$OUT"
echo "backup: $OUT ($(du -h "$OUT" | cut -f1), $(zcat "$OUT" | grep -c '^CREATE TABLE') tables)"
