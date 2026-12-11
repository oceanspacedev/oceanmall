#!/usr/bin/env bash
# Lane L5: run config.readiness.ts against this checkout booted as production.
#
#   e2e/readiness/l5/prod-mode.sh
#
# Stops this checkout's services and serves :8150 with APP_ENV=production,
# APP_DEBUG=false and Komerce forced off (in production a Komerce base URL has
# no default, and no provider call may leave the machine). Two passes: APP_URL
# on https for the cookie flags (L5-34), then APP_URL on http for the probes
# that keep a session over this plain-http port (a browser does not send a
# Secure cookie back over http). The normal services come back whatever the result.
set -uo pipefail

root="$(cd "$(dirname "$0")/../../.." && pwd)"
cd "$root"
port=8150
run="$root/storage/logs/qa"
server=""

serve() {
    APP_ENV=production APP_DEBUG=false APP_URL="$1" KOMERCE_ENABLED=false \
        PHP_CLI_SERVER_WORKERS=4 nohup php artisan serve --host=127.0.0.1 --port="$port" --no-reload --tries=1 \
        >>"$run/web-prod-mode.out" 2>&1 &
    server=$!

    for _ in $(seq 1 30); do
        lsof -nP -iTCP:"$port" -sTCP:LISTEN >/dev/null 2>&1 && return 0
        sleep 0.5
    done
}

halt() {
    pkill -P "$server" 2>/dev/null
    kill "$server" 2>/dev/null
    pkill -f -- "-S 127.0.0.1:$port " 2>/dev/null

    for _ in $(seq 1 20); do
        lsof -nP -iTCP:"$port" -sTCP:LISTEN >/dev/null 2>&1 || return 0
        sleep 0.5
    done
}

spec() {
    QA_BASE_URL="http://127.0.0.1:$port" L5_PROD_MODE=1 npx playwright test -c e2e/readiness/playwright.config.ts l5/config "$@"
}

scripts/qa/services.sh down

serve "https://127.0.0.1:$port"
spec --grep "L5-34"
cookies=$?
halt

serve "http://127.0.0.1:$port"
spec --grep-invert "L5-34"
rest=$?
halt

scripts/qa/services.sh up
[ "$cookies" -eq 0 ] && [ "$rest" -eq 0 ]
