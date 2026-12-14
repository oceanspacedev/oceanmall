#!/usr/bin/env bash
# L6-02: the customer pays in the last moment before expiry; orders:expire-unpaid
# and the paid callback run at the same time. Both are held at their status
# read-back of the charge, then the expiry goes first.
scenario=L6-02
. "$(dirname "$0")/../env.sh"
. "$(dirname "$0")/lib.sh"

email="l6-02-$run_id@example.com"
probe customer "$email" >/dev/null
product=$(probe product "L6-02-$run_id" 3)
token=$(probe login "$email")
order=$(probe checkout "$token" "$product" 1 3 | sed -E 's/.*"order":"([^"]+)".*/\1/')
charge=$(probe payment-id "$order")
step "setup: order $order placed through the API with BCA VA, charge $charge; $(probe expire-now "$order") (stored expiry passed)"
step "the customer paid just before the VA closed: $(pay "$charge")"
gate status "$charge"
bg expiry php artisan orders:expire-unpaid
bg webhook probe webhook "$charge"
arrived status "$charge" 2
step "orders:expire-unpaid (its reconcile) and the paid callback are both reading the payment back (held)"
release status "$charge"
join expiry
join webhook
step "final state:"
probe state "$order" | tee -a "$evidence"
