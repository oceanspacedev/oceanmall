#!/usr/bin/env bash
# L6-05: a coupon with usage_limit 2; four customers with the coupon in their
# cart place orders at the same moment.
scenario=L6-05
. "$(dirname "$0")/../env.sh"
. "$(dirname "$0")/lib.sh"

code="L6CPN$run_id"
probe coupon "$code" 2 >/dev/null
product=$(probe product "L6-05-$run_id" 20)
rm -f "$(start_line)"
for who in a b c d; do
    probe customer "l6-05$who-$run_id@example.com" >/dev/null
    token=$(probe login "l6-05$who-$run_id@example.com")
    probe prepare "$token" "$product" 1 "$code" >/dev/null
    bg "$who" probe place "$token" 3 --wait-for="$(start_line)"
done
step "coupon $code (usage_limit 2) is in four prepared carts; all four place-order requests fire together"
fire 3
for who in a b c d; do join "$who"; done
step "coupon after the race: $(probe coupon-use "$code")"
