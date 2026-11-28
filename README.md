# CyberTech Vaults

Prize-competition platform for **CyberTech Vaults Ltd**, built by RaffleLabs (Sprout Hub Limited) from the V2 design showcase.

| Part | Stack | Folder |
|---|---|---|
| Front end (public site, player account, admin Control Room) | Astro 7, server-rendered (Node adapter) | `frontend/` |
| API (competitions, tickets, payments, draws, wallet, admin) | Laravel 13 + Sanctum, MySQL in production | `backend/` |

The browser only ever talks to Astro. Astro calls the Laravel API server-side and keeps the player's Sanctum token in an httpOnly cookie, so the token is never exposed to client JavaScript.

## Quick start (local)

Requirements: PHP 8.3+, Composer, Node 22+.

```bash
# 1. API
cd backend
cp .env.example .env
composer install
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed        # launch drops + demo players and activity
php artisan storage:link          # serves winner photos
php artisan serve --port=8000

# 2. Front end (new terminal)
cd frontend
cp .env.example .env              # API_URL=http://127.0.0.1:8000/api
npm install
npm run dev                       # http://localhost:4321
```

Seeded logins (local only):

| Role | Email | Password |
|---|---|---|
| Admin | `admin@cybertechvaults.co.uk` | `ChangeMe!2026` (set `ADMIN_EMAIL` / `ADMIN_PASSWORD` before seeding production) |
| Player | `player@example.com` | `password` |

Locally `PAYMENT_GATEWAY=fake` skips the card page so the full flow can be tested. The fake gateway is refused in production.

Run the API tests with `cd backend && php artisan test`.

## What's built

**Public site:** homepage, all drops (filter/sort), Vault / Safe / Rapid / Free Draw pages, basket, checkout, payment return, order confirmation ("Access granted"), Security Keycard scratch reveal, results and code verification, Winners Archive, How it works and FAQs, Vault Clearance tiers, community / stream schedule, contact, policies, 404.

**Player account:** overview, encrypted entries, wallet ledger, wins and prize claims (delivery address, ID upload, winner photo upload), settings, responsible play (monthly limit, breaks, self-exclusion).

**Admin Control Room (`/admin`):** dashboard, reports, drops (create/edit, bundles, schedule, early access, Gold-only, skill question, instant-win pool, postal entries), draw room, orders, players (wallet adjustments, suspend), winners and photo approvals, wallet ledger, promotions (discount codes), site settings, inbox.

## Business rules (agreed V2 feedback)

- **Bundles 1/3/5/10** on every paid drop. Vault £3.49 / £9.99 / £16.49 / £31.99, Safe £1.99 / £5.69 / £9.29 / £17.99, Rapid £1.49 / £4.29 / £6.99 / £13.49. Editable per drop.
- **Skill question** (Gambling Act 2005 s.14(3)) for every paid drop at checkout, above the 18+ box, and on the free draw. Wrong answers are recorded but those entries are **invalid**: excluded from instant wins and the main draw.
- **Encrypted ticket codes** `CTV-XXXX-XXXX-XXXX`: HMAC of competition + ticket number, so codes can't be guessed and can be publicly verified at `/results`.
- **Random ticket allocation** from the unsold pool (capped drops); sequential for uncapped drops.
- **The Safe instant wins:** winning ticket numbers are fixed when the prize pool is set up. Credit prizes go to the wallet immediately; physical prizes create a prize claim. Scratching the keycard only reveals the result.
- **Vault** capped at 2,000. **Launch Special** uncapped, timer only, one free entry per account.
- **Site credit:** minimum basket £2.99 when paying with credit.
- **Winner photos:** player uploads from My Wins, admin approves, £1.50 credit paid automatically (amount in Site settings).
- **Vault Clearance:** 100 points per £1 on paid entries. Silver 2,500 points (+£2), Gold 10,000 (+£5). Bonuses pay once per tier.
- **Early access:** per-drop setting (default 24h). Silver and Gold can buy from `opens_at − early_access_hours`; Bronze sees an unlock countdown. Optional Gold-only drops.
- **Verifiable draws (commit-reveal):** "Commit seed" publishes SHA-256(seed) before the stream; "Run draw" reveals the seed and picks valid ticket `HMAC-SHA256(seed, competition id) mod valid entries`, counting valid tickets in number order from 0.
- **Responsible play:** monthly spend limit (can only be lowered by the player), cooling-off breaks, self-exclusion; all enforced at checkout.

## Payments: Cashflows

`backend/app/Services/Payments/CashflowsGateway.php` uses the Cashflows Gateway API Hosted Payment Page:

1. Checkout creates a pending order and a **payment job** (`POST /api/gateway/payment-jobs`, signed with `Hash = SHA-512(api key + body)` and the `ConfigurationId` header).
2. The player is sent to `links.action.url`, then returns to `/checkout/return`.
3. The order is only fulfilled after the API re-reads the payment status from Cashflows. Return URLs alone are never trusted.
4. Set the notification webhook in the Cashflows Portal to `https://<api-domain>/api/payments/cashflows/webhook`.

Fill in `CASHFLOWS_CONFIGURATION_ID` / `CASHFLOWS_API_KEY` (Portal > Configuration > API Data), test on the integration environment, then set `CASHFLOWS_LIVE=true`.

## Production notes

- **API:** MySQL (`DB_CONNECTION=mysql`), `APP_ENV=production`, `APP_DEBUG=false`, `PAYMENT_GATEWAY=cashflows`, `FRONTEND_URL=https://cybertechvaults.co.uk`. Run `php artisan migrate --force` and `php artisan db:seed --force` (the seeder skips demo players in production), then `php artisan storage:link`.
- **Front end:** `npm run build`, then `node dist/server/entry.mjs` (set `HOST`, `PORT`, `API_URL`). Keep the API on a private URL if possible; only Astro needs to reach it.
- **Images:** prize images live in `frontend/public/images` and are referenced by URL in the admin drop form.

## Still to confirm before launch

- Final legal wording for terms, privacy (ICO number) and liability (marked `[To be confirmed]` in `/policies`).
- Final Vault PC specification and prize renders (placeholders in the seed data).
- Cashflows credentials and webhook setup.
- Real skill questions per drop (seed questions are examples).
