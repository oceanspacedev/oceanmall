#!/usr/bin/env bash
# A reconciliation already verified the same charge as a callback, but its
# local write finishes after both the callback and a legitimate staff refund.
scenario=L6-13
. "$(dirname "$0")/../env.sh"
. "$(dirname "$0")/lib.sh"

email="l6-13-$run_id@example.com"
probe customer "$email" >/dev/null
product=$(probe product "L6-13-$run_id" 3)
token=$(probe login "$email")
order=$(probe checkout "$token" "$product" 1 3 | python3 -c 'import json,sys; print(json.load(sys.stdin)["order"])')
charge=$(probe payment-id "$order")
step "Loopback VA settled for $order: $(pay "$charge")"
touch "$(sqlgate reconcile)"
bg reconcile probe reconcile "$order" --pause-before-sql="$order_lock_sql" --gate="$(sqlgate reconcile)"
sql_arrived reconcile
probe webhook "$charge" | tee -a "$evidence"
probe refund "$order" 115000 | tee -a "$evidence"
sql_release reconcile
join reconcile
state=$(probe state "$order")
printf '%s\n' "$state" | tee -a "$evidence"
python3 -c 'import json,sys; s=json.load(sys.stdin); sys.exit(not (s["payment_status"]=="refunded" and not s["disputes"] and sorted((t["type"],t["status"],t["amount"]) for t in s["transactions"])==[("capture","success",115000),("refund","success",115000)]))' <<<"$state"
