#!/usr/bin/env bash
# L6-01: Komerce delivers the same paid callback twice at the same moment.
# Both deliveries are held at their status read-back, after both have read the
# order as unpaid, then released together into MarkOrderPaid.
scenario=L6-01
. "$(dirname "$0")/../env.sh"
. "$(dirname "$0")/lib.sh"

email="l6-01-$run_id@example.com"
probe customer "$email" >/dev/null
product=$(probe product "L6-01-$run_id" 3)
token=$(probe login "$email")
order=$(probe checkout "$token" "$product" 1 3 | sed -E 's/.*"order":"([^"]+)".*/\1/')
charge=$(probe payment-id "$order")
step "setup: order $order placed through the API with BCA VA, charge $charge"
step "the customer pays the VA: $(pay "$charge")"
gate status "$charge"
bg first probe webhook "$charge"
bg second probe webhook "$charge"
arrived status "$charge" 2
step "both signed callbacks read the order (unpaid) and are reading the payment back (held)"
release status "$charge"
join first
join second
step "final state:"
probe state "$order" | tee -a "$evidence"
