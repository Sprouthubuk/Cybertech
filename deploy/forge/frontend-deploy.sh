# Forge deploy script: front-end site ("Other" site type, Web directory /frontend/dist/client)
# Settings live in frontend/.env (created once on the server, not in git).
set -e
cd /home/forge/cybertech.on-forge.com
git pull origin $FORGE_SITE_BRANCH
cd frontend
npm ci --no-audit --no-fund
npm run build
pkill -f cybertech.on-forge.com/frontend/dist/server/entry.mjs || true
