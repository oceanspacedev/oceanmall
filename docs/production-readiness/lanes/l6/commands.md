# Verification record

All commands below are relative to the exclusive L6 worktree. No git checkout
change, external gateway, real refund, shared cache flush, or database drop
is required. Local UI `:8160` stayed up. For r2, the real Laravel probe app
ran at `127.0.0.1:8168` and the local payment substitute at `:8169`, both
with `scripts/qa/l6/env.sh`. Redis uses DBs 14/15 and a lane prefix.
The probe queue is synchronous: no stale external queue worker processes
the test orders. Both r2 servers were stopped after the probes.

## Reused evidence

The predecessor had already run all eleven numbered PostgreSQL probes,
the scratch guard-removal proof and the original 16 reconciliation controls.
See `evidence/L6-01.txt` through `evidence/L6-11.txt` (including before and
after histories). These are observational transcripts, not exit-code-only
assertions. The predecessor's high-volume fixture setup minted test tokens;
those runs do not verify login. The checked-in runner and r2 probes use the
actual login route. The complete predecessor diff of the fixture helper is
also preserved in ignored `storage/logs/qa/l6/recovered-probe.patch`.

## Application and concurrency (r2)

```sh
# Separate foreground shells for these two commands; start the provider
# only after recording the offline responses for L6-12.
. scripts/qa/l6/env.sh; APP_DEBUG=false php artisan serve --host=127.0.0.1 --port=8168 --no-reload
. scripts/qa/l6/env.sh; PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8169 scripts/qa/l6/fake-komerce.php

# Each subsequent CLI command uses the lane environment, never the real keys.
. scripts/qa/l6/env.sh
php scripts/qa/l6/probe.php qr-webhook 90070
php scripts/qa/l6/probe.php qr-webhook 90066
php scripts/qa/l6/probe.php state ORD-20261211-000107
L6_LABEL=review L6_CACHE=redis bash scripts/qa/l6/scenarios/L6-03-paid-callback-vs-cancel.sh
bash scripts/qa/l6/scenarios/L6-13-refunded-capture-redelivery.sh
```

L6-12 on the existing closed-order fixture, with the provider offline: 200
before D-L6-06, **503 `lookup_failed` after**. After recovery QRISLY
acknowledged the provider's unpaid result (90070) and verified redelivery for
the already-disputed paid second transfer (90066) left exactly one dispute.
The automated test verifies creating a previously missing dispute after
recovery. L6-03 and L6-13 exited 0 with real database end states.

L6-15 used `DB_DATABASE=oceanmall_l6_proof_20261211142048_25771 php` with
the lane environment, bootstrapped Laravel, disabled stray HTTP, began an
outer transaction, and invoked
`resolve(CancelOrderWithProviders::class)->expireLocally($order->refresh())`
on the two order numbers listed in `evidence/L6-15.txt`. It compared status,
payment status, transaction count and stock movement count before/after and
rolled back. Exit 0. This checks the scheduler's locked write boundary; it
does not claim a wall-clock scheduler replay.

PHPUnit ran in a separate shell **without** the PostgreSQL probe environment:

```sh
php -d memory_limit=1G vendor/bin/phpunit --filter test_callback_for_another_charge_is_retried_when_its_lookup_fails
php -d memory_limit=1G vendor/bin/phpunit --filter test_duplicate_of_a_charge_refunded_during_readback_is_not_a_late_payment
php -d memory_limit=1G vendor/bin/phpunit --filter test_local_expiry_does_not_release_stock_after_settlement
php -d memory_limit=1G vendor/bin/phpunit --filter 'CpanelCancelReleaseStockTest|ExpireUnpaid|PaymentRetryCancelRaceTest|LostCaptureDisputeTest|RefundedOrderStaysRefundedTest|CouponCheckoutLockOrderTest|RetryAfterRefundTest|KomerceCheckoutTest'
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL='' php -d memory_limit=1G vendor/bin/phpunit
```

The first three failed on the pre-fix paths as expected (1, 1, 3 failures).
Final focused and full results: `evidence/phpunit-final-focused.txt` and
`evidence/phpunit-final-full.txt`.

## Reconciliation

```sh
. scripts/qa/l6/env.sh
php scripts/qa/reconcile.php
php scripts/qa/reconcile.php --order=ORD-20261211-000110
php scripts/qa/reconcile.php --order=ORD-20261211-000111
php scripts/qa/reconcile.php --order=ORD-20261211-000112
php scripts/qa/reconcile.php --order=L6-ABSENT
DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/database.sqlite" php scripts/qa/reconcile.php
bash scripts/qa/l6/reconcile-proof.sh
```

Probe DB: initially 58 orders/8 violations; after r2, **61/8**, exit 1. All
eight are open pending charges on closed/settled orders; no other check
flagged a row. Each r2 order checked alone: 1/0, exit 0. Missing named order:
exit 1. SQLite: 0 qualifying orders, exit 0. The mutation proof made a new
local copy, `oceanmall_l6_proof_20261211142048_25771`: **8 to 29 violations**,
17/17 new failure categories detected, proof exit 0. It was retained rather
than dropping a database. Rechecking the copy with the final checker gives
29 violations, exit 1. Evidence: `reconcile-controls.txt`, `reconcile-final.txt`.

## Formal

```sh
export JAVA_TOOL_OPTIONS='-Xmx1g -XX:MaxDirectMemorySize=512m'
python3 -u .claude/skills/verify-order-payment-races/scripts/check.py --out storage/logs/qa/l6/tlc-final
python3 -u .claude/skills/verify-order-payment-races/scripts/check.py --mutants --out storage/logs/qa/l6/tlc-controls
```

Pinned TLC 1.7.4 on Java 21.0.9. Default strict run: exit 1, one real failing
rule; mutation controls: exit 0, 16/16 exact expected violations. Scope,
invariant map and version pin are in the existing verification skill. The
old scratch real-code guard removal remains in `evidence/formal-verification-proof.txt`.
The `/statechart` report used the existing jar via `TLA2TOOLS` and the local
Java binary via `JAVA` (no mise needed), the generated QRISLY
`NoChargeForClosedOrder.cfg` and `model/statechart-view.mjs`. Exit 1, shortest
counterexample 10 steps. Evidence: `formal-final.txt`, `formal-controls.txt`,
`formal-audit.txt`, `qrisly-statechart.txt`, `qrisly-chart.mmd`.

## Serviceable expiry re-review (L6-16)

From this lane only, without sourcing the probe environment:

```sh
export APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL=''
php -d memory_limit=1G vendor/bin/phpunit --filter test_serviceable_expiry
php -d memory_limit=1G vendor/bin/phpunit --filter 'CpanelCancelReleaseStockTest|ExpireUnpaid|PaymentRetryCancelRaceTest|LostCaptureDisputeTest|RefundedOrderStaysRefundedTest|CouponCheckoutLockOrderTest|RetryAfterRefundTest|KomerceCheckoutTest|MidtransLifecycleTest|XenditLifecycleTest|Stripe|PaymentOrderHardeningTest'
nice -n 10 php -d memory_limit=1G vendor/bin/phpunit

export JAVA_TOOL_OPTIONS='-Xmx1g -XX:MaxDirectMemorySize=512m -XX:ActiveProcessorCount=2'
s=.claude/skills/verify-order-payment-races
out=storage/logs/qa/l6
nice -n 10 python3 -u "$s/scripts/check.py" --out "$out/tlc-eligibility"
nice -n 10 python3 -u "$s/scripts/check.py" --mutants --out "$out/tlc-eligibility-controls"
JAVA="$(command -v java)" TLA2TOOLS="$HOME/.cache/oceanmall-formal/tla2tools-1.7.4.jar" \
  "$HOME/.claude/plugins/cache/t3-pstack/t3-pstack/2.11.0/skills/statechart/scripts/statechart" \
  "$PWD/$out/tlc-eligibility/qrisly/OrderPaymentRaces.tla" --config "$PWD/$out/tlc-eligibility/qrisly/all.cfg" \
  --view "$PWD/$s/model/statechart-view.mjs" --out "$PWD/$out/eligibility-chart"
```

The chart exits 1 on the unchanged 10-step D-L6-04 trace. Its 100,000-state
rerun cap does not apply to the formal checker's per-rule searches.
The same statechart command with `payment_api` instead of `qrisly` hit
TLC 1.7.4's default fingerprint-set division-by-zero (exit 2).
Appending `-Dtlc2.tool.fp.FPSet.impl=tlc2.tool.fp.OffHeapDiskFPSet` to
`JAVA_TOOL_OPTIONS` (as in `check.py`) and using fresh output directory
`eligibility-chart-payment-api-offheap` completed, exit 0: all rules hold,
no diagram generated because the chart budget is 500 states.
