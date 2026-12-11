#!/usr/bin/env bash
# Build a complete local environment in a new git worktree, from tracked files only.
#
#   scripts/qa/from-zero.sh <new-dir> <port> [--profile sqlite|parity] [--ref <git-ref>] [--branch <name>]
#
# sqlite  the README development setup: SQLite, database-backed session, cache and queue.
# parity  the README production stack on this machine: PostgreSQL, Redis session, cache and queue.
#         Needs the `oceanmall-qa-pg` container (see docs/production-readiness/SETUP.md), a local
#         Redis, and QA_REDIS_DB set to an even database number from 2 to 14 that no other
#         environment uses.
#
# Provider keys are copied from QA_ENV_SOURCE (default: this checkout's .env) and never printed.
set -euo pipefail

src="$(cd "$(dirname "$0")/../.." && pwd)"
dir=${1:?usage: from-zero.sh <new-dir> <port> [options]}
port=${2:?usage: from-zero.sh <new-dir> <port> [options]}
shift 2

profile=sqlite
ref=HEAD
branch=

while [ $# -gt 0 ]; do
    case $1 in
        --profile) profile=$2; shift 2 ;;
        --ref) ref=$2; shift 2 ;;
        --branch) branch=$2; shift 2 ;;
        *) echo "unknown option $1" >&2; exit 2 ;;
    esac
done

name=$(basename "$dir")
branch=${branch:-qa/$name}
env_source=${QA_ENV_SOURCE:-$src/.env}

if [ -e "$dir" ]; then
    echo "$dir already exists" >&2
    exit 1
fi

step() { printf '\n== %s\n' "$*"; }

step "worktree $dir on $branch at $ref"
git -C "$src" worktree add --no-track -b "$branch" "$dir" "$ref"
cd "$dir"

step "composer install"
composer install --no-interaction --prefer-dist --no-progress

step ".env ($profile)"
cp .env.example .env
chmod 600 .env
php scripts/qa/env.php .env copy "$env_source" \
    KOMERCE_SHIPPING_COST_API_KEY KOMERCE_SHIPPING_DELIVERY_API_KEY KOMERCE_PAYMENT_API_KEY \
    KOMERCE_QRISLY_API_KEY KOMERCE_QRISLY_QRIS_ID
php scripts/qa/env.php .env set "APP_URL=http://127.0.0.1:$port" "KOMERCE_WEBHOOK_SECRET=$(openssl rand -hex 24)"

if [ "$profile" = parity ]; then
    db="oceanmall_${name//[^a-zA-Z0-9]/_}"
    redis_db=${QA_REDIS_DB:?parity needs QA_REDIS_DB}
    docker exec oceanmall-qa-pg psql -U oceanmall -d postgres -qc "create database \"$db\""
    php scripts/qa/env.php .env set \
        DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=54329 "DB_DATABASE=$db" \
        DB_USERNAME=oceanmall DB_PASSWORD=oceanmall_qa_local \
        SESSION_DRIVER=redis QUEUE_CONNECTION=redis CACHE_STORE=redis REDIS_CLIENT=predis \
        REDIS_HOST=127.0.0.1 REDIS_PORT=6379 "REDIS_DB=$redis_db" "REDIS_CACHE_DB=$((redis_db + 1))" \
        "REDIS_PREFIX=${name}-" "CACHE_PREFIX=${name}-cache-"
elif [ "$profile" = sqlite ]; then
    touch database/database.sqlite
else
    echo "unknown profile $profile" >&2
    exit 2
fi

php artisan key:generate --ansi

step "migrate and seed"
php artisan migrate --force
php artisan db:seed --force
# The README omits this step. Without it no seeded product image is served (HTTP 403).
php artisan storage:link

step "web assets"
npm ci --no-audit --no-fund
npm run build
# The Wayfinder plugin rewrites tracked files on every build. They are build output.
git checkout -- resources/js/actions resources/js/routes

step "services"
scripts/qa/services.sh up "$port"

for _ in $(seq 1 30); do
    [ "$(curl -s -o /dev/null -m 3 -w '%{http_code}' "http://127.0.0.1:$port/" || true)" = 200 ] && break
    sleep 1
done

scripts/qa/services.sh status "$port"

if [ "$(curl -s -o /dev/null -m 10 -w '%{http_code}' "http://127.0.0.1:$port/")" != 200 ]; then
    echo "storefront did not answer 200" >&2
    exit 1
fi

echo "ready: http://127.0.0.1:$port (admin at /cpanel)"
