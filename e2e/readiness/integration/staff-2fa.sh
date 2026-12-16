#!/usr/bin/env bash
# Staff two-factor on the candidate server with the production switches.
#
#   e2e/readiness/integration/staff-2fa.sh
#
# Creates a throwaway administrator holding a store secret, serves the app with
# APP_ENV=production and APP_DEBUG=false (so SHOPPER_REQUIRE_TWO_FACTOR and
# SHOPPER_ENABLED_TWO_FACTOR take their production defaults), runs
# staff-2fa.readiness.ts, then restores the .env byte for byte, restarts the
# services and deletes the user. The queue worker and scheduler stay stopped
# while production mode is on, so nothing reaches Komerce without a base URL.
# No .env value is printed.
set -uo pipefail

root="$(cd "$(dirname "$0")/../../.." && pwd)"
cd "$root"
log="docs/production-readiness/integration/final/step3-staff-2fa.txt"
backup="$(mktemp "${TMPDIR:-/tmp}/candidate-env.XXXXXX")"
mkdir -p "$(dirname "$log")"
: >"$log"

say() { echo "$*" | tee -a "$log"; }

port="$(sed -nE 's#^APP_URL=https?://[^:/]+:([0-9]+)/?$#\1#p' .env | head -1)"

if grep -qE '^SHOPPER_(REQUIRE|ENABLED)_TWO_FACTOR=' .env; then
    say "the .env sets a SHOPPER_*_TWO_FACTOR switch: production defaults would not apply"
    exit 1
fi

say "# step 3, staff two-factor with the production switches ($(date '+%F %T %Z'), HEAD $(git rev-parse --short HEAD))"
staff="$(php e2e/readiness/integration/fixtures.php staff-2fa)"
email="$(php -r 'echo json_decode($argv[1], true)["email"];' "$staff")"
say "throwaway administrator created: $email (store secret only, role administrator)"

cp .env "$backup"
restore() {
    cp "$backup" .env
    rm -f "$backup"
    php artisan config:clear >/dev/null
    scripts/qa/services.sh restart >/dev/null
    say ".env restored: $(git hash-object .env | cut -c1-12) (same hash as before: $([ "$(git hash-object .env)" = "$before" ] && echo yes || echo NO))"
    say "services: $(scripts/qa/services.sh status | tr '\n' ';')"
    say "delete user: $(php e2e/readiness/integration/fixtures.php delete-user "$email")"
    say "user still exists: $(php e2e/readiness/integration/fixtures.php user-exists "$email")"
}
before="$(git hash-object .env)"
trap restore EXIT

sed -i '' -E 's/^APP_ENV=.*/APP_ENV=production/; s/^APP_DEBUG=.*/APP_DEBUG=false/' .env
php artisan config:clear >/dev/null
scripts/qa/services.sh down >/dev/null
scripts/qa/services.sh up >/dev/null
for name in scheduler queue; do
    pid="$(cat "storage/logs/qa/$name.pid")"
    pkill -P "$pid" 2>/dev/null || true
    kill "$pid" 2>/dev/null || true
    rm -f "storage/logs/qa/$name.pid"
done
say "server in production mode: $(php artisan tinker --execute='echo json_encode(["env" => app()->environment(), "debug" => config("app.debug"), "shopper.auth.require_two_factor" => config("shopper.auth.require_two_factor"), "shopper.auth.2fa_enabled" => config("shopper.auth.2fa_enabled")]);' 2>&1)"
say "services: $(scripts/qa/services.sh status | tr '\n' ';')"

QA_STAFF_2FA="$staff" QA_BASE_URL="http://127.0.0.1:$port" npx playwright test -c e2e/readiness/playwright.config.ts integration/staff-2fa 2>&1 | tee -a "$log"
status=${PIPESTATUS[0]}
say "playwright exit=$status"
exit "$status"
