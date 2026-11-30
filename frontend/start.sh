#!/usr/bin/env bash
# Starts the Astro server. Used by the Forge daemon (and any process manager).
# Reads frontend/.env, falling back to the repo-root .env that Forge's Environment panel edits.
set -euo pipefail
cd "$(dirname "$0")"
ENV_FILE=.env
[ -f "$ENV_FILE" ] || ENV_FILE=../.env
if [ -f "$ENV_FILE" ]; then set -a; . "$ENV_FILE"; set +a; fi
export HOST="${HOST:-127.0.0.1}" PORT="${PORT:-4321}" NODE_ENV=production
exec node "$PWD/dist/server/entry.mjs"
