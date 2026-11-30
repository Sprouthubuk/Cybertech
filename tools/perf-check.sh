#!/usr/bin/env bash
# Time-to-first-byte for the main API endpoints and pages. Usage: bash tools/perf-check.sh [site] [api]
SITE=${1:-https://cybertech.on-forge.com}
API=${2:-https://cybertech-api.on-forge.com}
for u in settings home competitions breaches results; do
  curl -s -o /dev/null -w "api/$u  %{time_starttransfer}s\n" "$API/api/$u"
done
for p in / /competitions /results /competitions/the-safe-rog-ally-x /how-it-works; do
  curl -s -o /dev/null -w "page $p  %{time_starttransfer}s  %{size_download}B\n" -H 'Accept-Encoding: gzip' "$SITE$p"
done
php -r 'echo "opcache: ", (function_exists("opcache_get_status") && @opcache_get_status(false)) ? "on" : "off (CLI view)", "\n";'
