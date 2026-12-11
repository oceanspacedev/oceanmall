#!/usr/bin/env bash
# L6-04: two customers place an order for the last unit of a product at the
# same moment (both checkouts prepared, place-order fired together), then
# again with the first one held inside its Komerce payment call.
scenario=L6-04
. "$(dirname "$0")/../env.sh"
. "$(dirname "$0")/lib.sh"

round() {
    local label=$1 hold=$2 product ta tb
    product=$(probe product "L6-04$label-$run_id" 1)
    probe customer "l6-04$label-a-$run_id@example.com" >/dev/null
    probe customer "l6-04$label-b-$run_id@example.com" >/dev/null
    ta=$(probe login "l6-04$label-a-$run_id@example.com")
    tb=$(probe login "l6-04$label-b-$run_id@example.com")
    probe prepare "$ta" "$product" 1 >/dev/null
    probe prepare "$tb" "$product" 1 >/dev/null
    step "$label) product $product has 1 unit; two customers have checkout ready"
    if [ "$hold" = yes ]; then
        gate create any
        bg a probe place "$ta" 3
        arrived create any
        step "$label) customer A's place-order is inside its Komerce payment create call (held); B places now"
        local t0; t0=$(perl -MTime::HiRes=time -e 'print time')
        bg b probe place "$tb" 3
        join b
        step "$label) B answered after $(perl -MTime::HiRes=time -e "printf '%.2f', time - $t0") s while A was held"
        release create any
        join a
    else
        rm -f "$(start_line)"
        bg a probe place "$ta" 3 --wait-for="$(start_line)"
        bg b probe place "$tb" 3 --wait-for="$(start_line)"
        fire
        join a
        join b
    fi
    step "$label) stock left: $(probe stock "$product") (movements must sum to 0, never below)"
}

round a no
run_id="${run_id}x"
round b yes
