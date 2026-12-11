# L2 run record

The L2 browser scenarios ran on `http://127.0.0.1:8120` with PostgreSQL database
`oceanmall_l2_cod_finance` and Redis sessions, cache, and queue. The lane offered the seeded
manual carrier alongside Komerce by setting `SHIPPING_COMBINE_ZONE_OPTIONS=true`.
The PHPUnit runs used `SHIPPING_COMBINE_ZONE_OPTIONS=false` to isolate the suite's defaults from
the browser fixture. All provider transactions used the sandbox.

The sandbox confirmed booking and cancellation. J&T EZ and SPXSTD returned failed pickup items
with no AWB or reason. Cpanel's local simulator supplied the AWB and scans for the
remittance scenario. There was no physical courier pickup, refusal, return-to-sender scan,
or cash payout. [Booking evidence](evidence/cod-booking.txt), [Remittance evidence](evidence/cod-remittance.txt)

All eight finance exports matched across formats. The independent check used five orders and
their PostgreSQL capture, refund, item and coupon rows. It reconciled Rp1,688,200 in captures,
Rp583,000 in refunds, and Rp1,105,200 in net revenue. [Finance evidence](evidence/finance-after-fix.txt)

## Replay the checks

Use the named test for each stage. These are stateful browser checks. The seed buyer, admin,
and lane managers need to exist as recorded in the evidence. A stage that approves, pays, returns,
or cancels an order needs an order at that point in the lifecycle.

```sh
QA_BASE_URL=http://127.0.0.1:8120 npx playwright test -c e2e/readiness/playwright.config.ts l2 -g 'mixed parcels'
QA_BASE_URL=http://127.0.0.1:8120 QA_L2_RECONCILE_ORDERS=51,52,54,55,56 npx playwright test -c e2e/readiness/playwright.config.ts l2 -g L2-015
SHIPPING_COMBINE_ZONE_OPTIONS=false php -d memory_limit=1G vendor/bin/phpunit
```

The scenario specs support `QA_L2_BOOKING_ORDER`, `QA_L2_COD_ORDER`, `QA_L2_TRANSFER_ORDER`,
`QA_L2_COUPON_ORDER`, and `QA_L2_CANCELLED_ORDER_NUMBER` when rerunning an individual stage.
The order IDs above refer to this run's database. The CSV and XLSX downloads stay in Playwright's
output directory. The tracked text evidence records their comparisons and the selected ledgers.
