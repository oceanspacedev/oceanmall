#!/usr/bin/env bash
# L6-06: one customer submits place-order twice at the same moment (double tap).
scenario=L6-06
. "$(dirname "$0")/../env.sh"
. "$(dirname "$0")/lib.sh"

product=$(probe product "L6-06-$run_id" 5)
probe customer "l6-06-$run_id@example.com" >/dev/null
token=$(probe login "l6-06-$run_id@example.com")
probe prepare "$token" "$product" 1 >/dev/null
rm -f "$(start_line)"
bg first probe place "$token" 3 --wait-for="$(start_line)"
bg second probe place "$token" 3 --wait-for="$(start_line)"
step "one prepared checkout, two place-order requests fire together"
fire
join first
join second
step "stock of product $product after: $(probe stock "$product") (was 5)"
