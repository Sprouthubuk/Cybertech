# Forge deploy script: CyberTech Vaults front end (Astro in /frontend)
# Paste into Site > Deployments > Deploy script. Zero-downtime deployments: OFF.
set -e
cd $FORGE_SITE_PATH
git pull origin $FORGE_SITE_BRANCH

cd frontend
# Forge's Environment panel edits the repo-root .env; the build (SITE_URL) and start.sh read frontend/.env.
[ -e .env ] || ln -s ../.env .env

npm ci --no-audit --no-fund
npm run build

# The daemon (supervisor) restarts the server straight away with the new build.
pkill -f "frontend/dist/server/entry.mjs" || true
