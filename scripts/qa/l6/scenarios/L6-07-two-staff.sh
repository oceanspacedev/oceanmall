#!/usr/bin/env bash
# L6-07: two staff act on one order or one return at the same moment.
#  a) two staff cancel the same unpaid VA order (with a coupon);
#  b) two staff record a full refund of the same paid order;
#  c) two staff restock the same approved return.
scenario=L6-07
. "$(dirname "$0")/../env.sh"
. "$(dirname "$0")/lib.sh"

new_order() {
    local tag=$1 product=$2 coupon=${3:-} token
    probe customer "l6-07$tag-$run_id@example.com" >/dev/null
    token=$(probe login "l6-07$tag-$run_id@example.com")
    probe checkout "$token" "$product" 1 3 "$coupon" | sed -E 's/.*"order":"([^"]+)".*/\1/'
}

code="L6CPN07$run_id"
probe coupon "$code" 5 >/dev/null
product=$(probe product "L6-07a-$run_id" 5)
order=$(new_order a "$product" "$code")
step "a) order $order (coupon $code: $(probe coupon-use "$code")), stock $(probe stock "$product")"
rm -f "$(start_line)"
bg s1 probe staff-cancel "$order" --wait-for="$(start_line)"
bg s2 probe staff-cancel "$order" --wait-for="$(start_line)"
fire
join s1
join s2
step "a) stock $(probe stock "$product") (must be 5 again, released once); coupon $(probe coupon-use "$code")"
probe state "$order" | sed 's/^/    a) /' | tee -a "$evidence"

product=$(probe product "L6-07b-$run_id" 5)
order=$(new_order b "$product")
charge=$(probe payment-id "$order"); pay "$charge" >/dev/null; probe webhook "$charge" >/dev/null
step "b) order $order is paid (115000); two staff record a full refund together"
rm -f "$(start_line)"
bg r1 probe refund "$order" 115000 --wait-for="$(start_line)"
bg r2 probe refund "$order" 115000 --wait-for="$(start_line)"
fire
join r1
join r2
probe state "$order" | sed 's/^/    b) /' | tee -a "$evidence"

product=$(probe product "L6-07c-$run_id" 5)
order=$(new_order c "$product")
charge=$(probe payment-id "$order"); pay "$charge" >/dev/null; probe webhook "$charge" >/dev/null
return_id=$(probe make-return "$order")
step "c) order $order paid, return #$return_id approved; stock $(probe stock "$product"); two staff press restock together"
rm -f "$(start_line)"
bg k1 probe restock "$return_id" --wait-for="$(start_line)"
bg k2 probe restock "$return_id" --wait-for="$(start_line)"
fire
join k1
join k2
step "c) stock $(probe stock "$product") (must be 5: one unit back once)"
