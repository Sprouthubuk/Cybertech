# Putting CyberTech Vaults on Laravel Forge (preview)

One server, two sites from the same repo:

| Site | What it runs | Address |
|---|---|---|
| **API** | Laravel (`/backend`) via PHP-FPM | `https://<api-site>.on-forge.com` |
| **Front end** | Astro Node server (`/frontend`) behind nginx | `https://<front-site>.on-forge.com` (the one you share) |

The front end talks to the API server-side; players only ever see the front-end address. Every file you need to paste is in this folder.

---

## Current preview (set up 30 Nov 2026)

- Server `cybertech-staging` (Laravel VPS, London, 2 GB, PHP 8.4, MySQL 8.4), IP `129.212.202.62`.
- API: `https://cybertech-api.on-forge.com`. Laravel site type, root directory `/backend`, web directory `/public`, database `forge`. Scheduler runs `php8.4 .../backend/artisan schedule:run` every minute.
- Front end: `https://cybertech.on-forge.com`. "Other" site type, web directory `/frontend/dist/client`. Settings in `frontend/.env` on the server. Background process "Astro front end" runs `bash /home/forge/cybertech.on-forge.com/frontend/start.sh`. Nginx `location /` proxies to `127.0.0.1:4321`, and `client_max_body_size 24M` is set.
- Push to deploy is on for both sites.

The steps below are the general recipe. On this server the API uses Forge's own "Root directory" setting (`/backend`), so its `.env` is `backend/.env`.

## 1. Create the server

Forge > **Create server**, as an App server (nginx + PHP + MySQL + Node):

- Ubuntu 24.04, **PHP 8.4**, **MySQL 8**. The smallest plan (1 GB) works for a preview; 2 GB gives build headroom.
- When it finishes provisioning, note the server's **public IP**.
- Node: Astro needs **Node 22.23 or newer** (24 LTS is fine). SSH in and run `node -v`. If it's older, change the server's Node version in Forge, or run `sudo n 24`.
- PHP > **Max file upload size: 24 MB** (winner photos from phones are 3-8 MB).

## 2. API site

1. **New site** with the generic PHP project type (or Laravel if that's the only PHP option), with Forge's free on-forge.com domain switched on.
   - Repository: `Sprouthubuk/cybertech`, branch `main`.
   - **Web directory: `/backend/public`**.
   - Create database: yes. Note the database name and password.
   - **Zero-downtime deployments: off.** The app lives in a subfolder, and uploads need to stay in `backend/storage`.
2. **Environment**: paste `api.env` and fill in every `<...>` value. Use the database details from step 1, the server IP, both on-forge addresses and the Cashflows sandbox keys.
3. **Deploy script**: replace it with `api-deploy.sh`, then **Deploy**.
4. **Commands** (Forge's site command runner), run once in this order:
   ```
   cd backend && php artisan key:generate --force
   cd backend && php artisan config:clear && php artisan db:seed --force
   cd backend && php artisan config:cache
   ```
   Once real tickets exist, never change `APP_KEY`, because every ticket code is derived from it.
   - The seeder refuses to run without `ADMIN_EMAIL` and a strong `ADMIN_PASSWORD`.
   - Production seeding adds the demo competitions but no demo players. For a preview with realistic activity (players, sold tickets, scratched keycards, winners, two completed draws) add `DEMO_ACTIVITY=true` to the environment before seeding. Demo accounts get random passwords, so nobody can sign in as them. Never set it on the live site.
5. **Nginx**: add `client_max_body_size 24M;` inside the `server { }` block.
6. **Scheduler** (Server > Scheduler), as user `forge`, every minute:
   ```
   php /home/forge/<api-site-folder>/backend/artisan schedule:run
   ```
   This closes drops when their timer ends or they sell out, and expires abandoned orders.
7. Check it works: `https://<api-site>.on-forge.com/api/settings` should return JSON.

## 3. Front-end site

1. **New site**, project type **Static HTML / Other** (it's only used to get nginx and the domain), on-forge domain on.
   - Same repo and branch. No database. **Zero-downtime deployments: off.**
2. **Environment**: paste `frontend.env` and fill in both on-forge addresses.
   - `SITE_URL` must be the exact front-end address, starting `https://`. The build bakes it in for the form origin check, so if it's wrong every form returns 403.
3. **Deploy script**: replace it with `frontend-deploy.sh`, then **Deploy** (about a minute for `npm ci` + build).
4. **Nginx**: replace the `location / { }` block with the contents of `frontend-nginx.conf`, and include its `client_max_body_size` line.
5. **Daemon** (Server > Daemons > New):
   - Command: `bash /home/forge/<front-site-folder>/frontend/start.sh`
   - User: `forge`
   - Directory: `/home/forge/<front-site-folder>/frontend`

   Each deploy stops the old process and the daemon restarts it on the new build.
6. Open the front-end address. You should see the home page with the demo drops.

## 4. Cashflows sandbox

In the Cashflows **integration (sandbox)** portal:

- Copy the **Configuration ID** and **API key** into the API site's environment, with `CASHFLOWS_LIVE=false`. Then redeploy (or run `php artisan config:cache`).
- Set the payment notification / webhook URL to:
  `https://<api-site>.on-forge.com/api/payments/cashflows/webhook`
- Customers return to `https://<front-site>.on-forge.com/checkout/return`. This is built automatically from `FRONTEND_URL`.
- Use Cashflows' published test card numbers. Checking each path should show:
  - A successful payment leads to a paid order with ticket codes.
  - A cancelled payment releases the order and any reserved credit.
  - Paying after the 10-minute hold leaves the order paid, or `refund_due` if the drop sold out in the meantime.

## 5. Day-to-day

- **Deploys**: push to `main`, then press Deploy on **both** sites. You can turn on Quick Deploy for each so pushes deploy automatically.
- **Admin**: `https://<front-site>.on-forge.com/admin`, logging in with `ADMIN_EMAIL` / `ADMIN_PASSWORD`.
- **Emails**: the preview uses `MAIL_MAILER=log`, which writes emails to `backend/storage/logs/laravel.log` instead of sending them. Add real SMTP or Postmark settings before launch.
- **Search engines**: `NOINDEX=true` keeps the preview out of Google. Remove it on the real domain.
- **Reset the demo data**: `cd backend && php artisan migrate:fresh --seed --force`. **This wipes everything**, so preview only.

## 6. Moving to the real domain later

1. Add `cybertechvaults.co.uk` (front end) and `api.cybertechvaults.co.uk` (API) as domains on the two sites, with SSL.
2. Update the addresses in the environments:
   - Front end: `SITE_URL`, `API_URL`, and remove `NOINDEX`.
   - API: `APP_URL`, `FRONTEND_URL`.
3. Switch Cashflows to live keys with `CASHFLOWS_LIVE=true`, and set the live webhook URL.
4. Redeploy both sites. The front end must be rebuilt after `SITE_URL` changes.

## Troubleshooting

- **Every form returns 403**: `SITE_URL` doesn't match the address in the browser, or the nginx block is missing `X-Forwarded-Proto`/`Host`. Fix it, then redeploy the front end.
- **"Something went wrong" on every page**: the front end can't reach the API.
  - Check `API_URL`, and that `/api/settings` loads.
  - Check the daemon log: Server > Daemons > View logs.
- **Login rate limits hit everyone at once**: `TRUSTED_PROXIES` on the API is missing the server's public IP, so all players look like one IP.
- **Uploads fail at "413"**: `client_max_body_size 24M` is missing on one of the two nginx configs, or the PHP upload size is still at its default.

## Verity (draw engine)

Draws, ticket numbers and instant wins run on **RaffleLabs Verity** (`rafflelabs/verity`, a private Composer
package from `github.com/RaffleLabs/Verity`). Full guide: `backend/vendor/rafflelabs/verity/INTEGRATION.md`.

One-off setup on the server, **before** the first deploy that includes it:

1. **Let Composer read the private repo.** Create a GitHub fine-grained token with *Contents: read* on
   `RaffleLabs/Verity` only. Then either add it in Forge (Server > Packages > GitHub credentials), or run once in
   the site's Commands: `composer config --global github-oauth.github.com <token>`. Never commit it.
2. **PHP gmp.** `php -m | grep gmp` must print `gmp` (Forge's PHP 8.4 normally has it; otherwise
   `sudo apt-get install php8.4-gmp` and restart PHP-FPM). Production refuses to draw without it.
3. **Keys.** Generate once, paste into the API environment, keep an offline copy of both (password manager):
   ```
   cd backend && php artisan verity:seal-seeds --new-key        # prints VERITY_SEED_KEY=base64:...
   php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"            # VERITY_OWNER_PEPPER
   ```
   Without the seed key no draw can be revealed. Never change either once a drop is live.
4. **Environment.** Add the `VERITY_*` block from `api.env` (witness and alert emails included).
5. **Database triggers.** Verity installs database guards. On MySQL 8.4 the migration checks the `forge` user can
   create triggers and stops with both fixes if not (`SET PERSIST log_bin_trust_function_creators = 1;` as the
   MySQL root user is the usual one).
6. After deploying, **reset the preview data** (the old demo draws aren't Verity draws):
   `cd backend && php artisan migrate:fresh --seed --force`, then `php artisan verity:check`.
   Every row should be `ok`, apart from warnings you've chosen to accept.

The scheduler entry you already have runs `verity:process-due` every minute: it closes drops at their closing time
and draws them once the committed drand round is public (about a minute later). The two demo "completed" drops are
drawn by it within a couple of minutes of seeding.

For the live site: start with an empty database (no staging data), and run `php artisan verity:check --strict`
before launch.
