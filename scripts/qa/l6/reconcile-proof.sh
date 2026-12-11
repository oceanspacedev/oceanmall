#!/usr/bin/env bash
# Prove that scripts/qa/reconcile.php can fail: copy the L6 probe database to
# a scratch database, break one row per check there, and require that each
# check reports its break. The probe database itself is only read (as the
# template of the copy). Needs the L6 servers stopped (a template database
# must have no open connections).
#
#   scripts/qa/l6/reconcile-proof.sh
set -euo pipefail
. "$(dirname "$0")/env.sh"
cd "$l6_root"

[[ "$L6_DB" =~ ^oceanmall_l6_[a-z0-9_]+$ ]] || { echo 'Expected an L6 probe database' >&2; exit 2; }
scratch="oceanmall_l6_proof_$(date +%Y%m%d%H%M%S)_$$"
psql() { docker exec -i oceanmall-qa-pg psql -U oceanmall -v ON_ERROR_STOP=1 -qAt "$@"; }
psql -d "$L6_DB" -c "create database $scratch template $L6_DB"
echo "== proof copy: $scratch (retained; no existing database is replaced)"
reconcile() { DB_DATABASE=$scratch php scripts/qa/reconcile.php "$@" 2>&1; }

echo "== baseline (the copy as it is)"
before=$(reconcile) || true
echo "$before"

# Clean rows to break: the newest paid, pending-unpaid and coupon orders the
# probes left, picked by what they are, not by id.
q() { psql -d "$scratch" -c "$1"; }
paid=$(q "select id from sh_orders o where payment_status='paid' and metadata is not null and invoice_number is not null and exists (select 1 from order_shipments s where s.order_id=o.id) and not exists (select 1 from sh_payment_transactions t where t.order_id=o.id and t.status='pending') order by id desc limit 1")
paid2=$(q "select id from sh_orders o where payment_status='paid' and metadata is not null and invoice_number is not null and id <> $paid and not exists (select 1 from sh_payment_transactions t where t.order_id=o.id and t.status='pending') order by id desc limit 1")
paid3=$(q "select id from sh_orders o where payment_status='paid' and metadata is not null and invoice_number is not null and id not in ($paid, $paid2) and not exists (select 1 from sh_payment_transactions t where t.order_id=o.id and t.status='pending') order by id desc limit 1")
unpaid=$(q "select id from sh_orders o where payment_status='pending' and status='new' and metadata is not null and exists (select 1 from order_shipments s where s.order_id=o.id) order by id desc limit 1")
unpaid2=$(q "select id from sh_orders o where payment_status='pending' and status='new' and metadata is not null and id <> $unpaid and exists (select 1 from sh_payment_transactions t where t.order_id=o.id and t.status='pending') order by id desc limit 1")
released=$(q "select reference_id from sh_inventory_histories where event='payment_expired' order by id desc limit 1")
coupon=$(q "select id from sh_discounts where usage_limit is not null and total_use > 0 order by id desc limit 1")
product=$(q "select stockable_id from sh_inventory_histories where stockable_type='product' group by stockable_id order by stockable_id desc limit 1")
redemption=$(q "select id from discount_redemptions where released_at is null order by id desc limit 1")
[ -n "$redemption" ] || { echo 'Missing open redemption fixture' >&2; exit 2; }
echo "== rows to break: paid $paid $paid2 $paid3, unpaid $unpaid $unpaid2, released $released, coupon $coupon, product $product, redemption ${redemption:-none}"

q "update sh_orders set price_amount = price_amount + 1000 where id = $paid"                                   # ORDER_TOTAL, CAPTURE_AMOUNT
q "insert into sh_payment_transactions (order_id, driver, type, status, amount, currency_code, reference, created_at, updated_at) select order_id, driver, type, status, amount, currency_code, reference || '-dup', now(), now() from sh_payment_transactions where order_id = $paid2 and type='capture' limit 1"  # PAID_ONE_CAPTURE
q "update sh_orders set invoice_number = null where id = $paid3"                                               # PAID_INVOICED
q "insert into sh_order_refunds (order_id, amount, currency, status, reason, created_at, updated_at) select id, price_amount, 'IDR', 'refunded', 'proof', now(), now() from sh_orders where id = $paid3"  # REFUND_STATUS
q "insert into sh_order_refunds (order_id, amount, currency, status, reason, created_at, updated_at) select id, price_amount * 2, 'IDR', 'refunded', 'proof', now(), now() from sh_orders where id = $paid2"  # REFUND_WITHIN_PAID
q "update order_shipments set awb = 'PROOF-AWB' where order_id = $unpaid"                                      # SHIPPED_PAID_OR_COD
q "update sh_orders set status = 'cancelled' where id = $unpaid2"                                               # CANCELLED_VOIDED, OPEN_CHARGE
q "insert into sh_payment_transactions (order_id, driver, type, status, amount, currency_code, reference, created_at, updated_at) values ($unpaid, 'komerce', 'capture', 'success', 1, 'IDR', 'PROOF-CAPTURE', now(), now())"  # UNPAID_NO_CAPTURE
q "insert into sh_inventory_histories (stockable_type, stockable_id, reference_type, reference_id, quantity, old_quantity, event, inventory_id, created_at, updated_at) select stockable_type, stockable_id, reference_type, reference_id, quantity, 0, event, inventory_id, now(), now() from sh_inventory_histories where event='payment_expired' and reference_id = $released limit 1"  # RELEASED_ONCE
q "insert into sh_inventory_histories (stockable_type, stockable_id, reference_type, reference_id, quantity, old_quantity, event, inventory_id, created_at, updated_at) values ('product', $product, 'order', $paid, 1, 0, 'payment_expired', 1, now(), now())"  # RELEASE_ONLY_CANCELLED
q "insert into sh_inventory_histories (stockable_type, stockable_id, quantity, old_quantity, event, inventory_id, created_at, updated_at) values ('product', $product, -1000, 0, 'proof', 1, now(), now())"  # STOCK_NOT_NEGATIVE
q "update sh_discounts set total_use = usage_limit + 1 where id = $coupon"                                     # COUPON_USE, COUPON_LIMIT
q "update discount_redemptions set released_at = now() where id = $redemption"                                 # REDEMPTION

echo "== after breaking one row per check"
after=$(reconcile) || status=$?
echo "$after"
echo "exit code: ${status:-0}"
[ "${status:-0}" = 1 ] || { echo 'Expected a reconciliation failure' >&2; exit 1; }

missing=0
for check in ORDER_TOTAL CAPTURE_AMOUNT PAID_ONE_CAPTURE PAID_INVOICED REFUND_STATUS REFUND_WITHIN_PAID REFUND_LEDGER SHIPPED_PAID_OR_COD CANCELLED_VOIDED OPEN_CHARGE UNPAID_NO_CAPTURE RELEASED_ONCE RELEASE_ONLY_CANCELLED STOCK_NOT_NEGATIVE COUPON_USE COUPON_LIMIT REDEMPTION; do
    # Caught: a violation line of this check that the baseline did not have.
    if comm -13 <(sort <<<"$before") <(sort <<<"$after") | grep -q "^$check "; then echo "caught $check"; else echo "MISSED $check"; missing=1; fi
done
exit $missing
