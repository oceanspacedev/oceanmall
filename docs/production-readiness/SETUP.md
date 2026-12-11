# Local setup from zero

Verified on 2026-12-11 on macOS (Apple M4) at `origin/staging` `de63c69` plus this branch.
Six environments were built from tracked files only with the script below: five on the first try,
one after a rerun (two `git worktree add` calls raced; build environments one at a time).

## What the machine needs

| Tool | Version used | Note |
|---|---|---|
| PHP | 8.4.28 | 8.3 fails Composer's platform check (`roave/better-reflection` needs 8.4) |
| Composer | 2.11 | no credentials needed: `composer.json` names no private repository, and the install ran with none configured. The README still asks for a Shopper `auth.json` |
| Node / npm | 22.22 / 10.9 | |
| Redis | 8 | production stack only |
| Docker (OrbStack) | 29.8 | production stack only, for PostgreSQL |
| Playwright Chromium | 1.62 | `npx playwright install chromium`, once per machine |

## One command

```bash
# README development setup: SQLite, database-backed session, cache and queue
scripts/qa/from-zero.sh ../oceanmall-dev 8200

# README production stack on this machine: PostgreSQL 17, Redis session, cache and queue
docker run -d --name oceanmall-qa-pg --restart unless-stopped \
  -e POSTGRES_USER=oceanmall -e POSTGRES_PASSWORD=oceanmall_qa_local -e TZ=Asia/Jakarta \
  -p 127.0.0.1:54329:5432 postgres:17-alpine
QA_REDIS_DB=12 scripts/qa/from-zero.sh ../oceanmall-parity 8210 --profile parity
```

The script creates a git worktree, then runs exactly the README steps: `composer install`,
`.env` from `.env.example`, `key:generate`, `migrate`, `db:seed`, `npm ci`, `npm run build`, plus `storage:link`, which the README omits (defect D-009). It ends by
starting the web server, the queue worker and the scheduler and fails unless the storefront
answers 200. It takes 20 to 45 seconds with warm package caches.

Provider keys are copied from the `.env` named by `QA_ENV_SOURCE` (default: the checkout the
script runs from). They are never printed. Without keys the store still works with manual payment
and zone shipping, as the README section "Running without Komerce" says.

## The same steps by hand

```bash
composer install
cp .env.example .env          # then fill the KOMERCE_* keys
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan db:seed
php artisan storage:link   # missing from the README: without it no product image is served (HTTP 403)
npm ci
npm run build
scripts/qa/services.sh up     # web on the APP_URL port, queue:work, schedule:work
```

Storefront at the `APP_URL`, admin at `/cpanel`. The seed creates `admin@oceanmall.test` and
`customer@oceanmall.test`, both with password `password123`, 100 demo customers, 115 products with
820 variants, one warehouse, one discount (`OCEAN10`) and 50 demo orders.

## Checks that should pass on a fresh environment

```bash
php -d memory_limit=1G vendor/bin/phpunit    # 1438 tests, about 2 minutes
npm run lint:check
cd mobile && npm ci && npm run check && npm test
php artisan komerce:capabilities             # which Komerce products the keys allow
php artisan providers:status                 # which provider sells payment and shipping
```

## Things that surprise a new environment

- **The warehouse has no map pin point after seeding.** Komerce Delivery cannot quote without it.
  Set latitude and longitude on the location in `/cpanel` (defect D-006).
- **`npm run build` rewrites about 250 tracked files** under `resources/js/actions` and
  `resources/js/routes`. They are build output. Restore them before committing:
  `git checkout -- resources/js/actions resources/js/routes` (defect D-008).
- **On a Mac with Herd or Valet**, `.test` hostnames go to a local resolver. With that resolver
  stopped each lookup takes 30 seconds. The test suite no longer depends on it (defect D-003).
- **SQLite locks under load.** With the web server and the queue worker writing at once, a queued
  job can fail with "database is locked" (defect D-007). The production stack does not have this.
- **`composer install` warns that the lock file is out of date** (defect D-004). The install still
  succeeds and both patches apply.
- **Sandbox payments cannot be completed in a browser, and Komerce cannot call a laptop.**
  `php artisan komerce:simulate-payment ORD-...` marks an order paid through the real paid path.

## Android

Filled in by lane L4 once the emulator build is proven.
