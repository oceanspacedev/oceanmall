# Environment of the L6 probe app: the worktree's code on its own PostgreSQL
# database, Komerce pointed at scripts/qa/l6/fake-komerce.php. Sourced by the
# L6 scripts; real environment variables win over .env, so nothing in .env is
# read for these keys and none of its values is printed.
#
#   L6_DB    PostgreSQL database (default oceanmall_l6_probe, in oceanmall-qa-pg)
#   L6_PORT  app port (default 8168); the fake Komerce listens on L6_PORT+1

l6_root="$(cd "$(dirname "${BASH_SOURCE[0]:-$0}")/../../.." && pwd)"
export L6_DB="${L6_DB:-oceanmall_l6_probe}"
export L6_PORT="${L6_PORT:-8168}"
export L6_FAKE_PORT="$((L6_PORT + 1))"
export L6_RUN="$l6_root/storage/logs/qa/l6"
export L6_FAKE_DIR="$L6_RUN/fake"
export L6_URL="http://127.0.0.1:$L6_PORT"
export L6_FAKE_URL="http://127.0.0.1:$L6_FAKE_PORT"
mkdir -p "$L6_FAKE_DIR"

export APP_ENV=local APP_DEBUG=true APP_URL="$L6_URL"
export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=54329 DB_DATABASE="$L6_DB" \
    DB_USERNAME=oceanmall DB_PASSWORD=oceanmall_qa_local
export CACHE_STORE=database SESSION_DRIVER=database QUEUE_CONNECTION=sync MAIL_MAILER=log
export KOMERCE_ENABLED=true \
    KOMERCE_PAYMENT_BASE_URL="$L6_FAKE_URL/user" \
    KOMERCE_QRISLY_BASE_URL="$L6_FAKE_URL/user" \
    KOMERCE_PAYMENT_API_KEY=l6-probe-payment-key \
    KOMERCE_QRISLY_API_KEY="${L6_QRISLY_KEY-l6-probe-qrisly-key}" \
    KOMERCE_QRISLY_QRIS_ID="${L6_QRISLY_QRIS_ID-18}" \
    KOMERCE_SHIPPING_COST_API_KEY= \
    KOMERCE_SHIPPING_DELIVERY_API_KEY= \
    KOMERCE_WEBHOOK_SECRET=l6-probe-webhook-secret \
    KOMERCE_TIMEOUT=60 \
    PAYMENT_PROVIDER=komerce SHIPPING_PROVIDER=none
