# L2 final handoff - ISSUES (2026-12-11)

20 registered scenarios: 17 PASS, 1 FAIL, 2 BLOCKED, 0 NOT TESTED. All three non-passes are critical. These are lane totals, not a claim that every surface was replayed in this recovery.

| Scenario | Still missing |
|---|---|
| L2-003 | Booking at the checkout amount worked. Two real sandbox carriers refused pickup, without a reason or AWB. |
| L2-005 | No real refusal/return-to-sender lifecycle. The local delivery simulator used for L2-004 is not evidence of a courier scan or cash deposit. |
| L2-019 | A staff note reopens the seven-day return window. D-L2-006 needs the operator to choose the start event, including partial deliveries. |

## Review disposition

- Finance: `147595d` plus `7aeddd9` retains a captured sale after staff cancellation; counts processed full/partial refunds, not the awaiting ticket. Removing just the cancelled filter would double count. Leave settlement/PPN format, COD payout fees and sale-period vs refund-period accounting to the operator. The eight prior exports reconciled to 1,688,200 captured minus 583,000 refunded = 1,105,200 IDR; this is not an external payout reconciliation.
- Proof: `fee63ec` covers a second approval after payment; `6ad6f7d` locks the order in the proof transaction and refuses approval after a partial refund. `fa30172` adds the queue regression and evidence: one capture, second proof pending, original partial refund retained. No finding in that narrow fix. Callback idempotence is separate: integrate/recheck L6 `c2643ad`; this lane did not edit MarkOrderPaid. Whether to supersede other pending receipts is still an operator decision.
- Return evidence: storefront `f40a351`, staff access `46eaa61`, server matrix `68c2901`, queue link `94b0a16`. Cancellation and shipping: COD booking `dabca60`, pickup `2ce1d63`, customer label `bbd9d47`, underlying unfulfilled aggregate `dae5b61`. No live 100%-discount COD payout was verified.

## Verification

From `qa/l2-cod-finance` at `fa301726c96118cfa046de8f85f38bba3e1925b5`:

```sh
SHIPPING_COMBINE_ZONE_OPTIONS=false php -d memory_limit=1G vendor/bin/phpunit tests/Feature/QaRegression/Fase2RefundRmaAndProofTest.php tests/Feature/QaRegression/Fase3GovernanceFinanceTest.php tests/Feature/Returns/ReturnEvidenceAccessTest.php tests/Feature/Komerce/Cpanel/ShopperOrderBridgeTest.php
SHIPPING_COMBINE_ZONE_OPTIONS=false php -d memory_limit=1G vendor/bin/phpunit --do-not-cache-result
```

Recovery results: 21/21 tests, 131 assertions; full 1449/1449, 10613 assertions. SQLite PHPUnit, not a PostgreSQL locking stress test. Prior Chromium proof result (1 passed, 3.5 s on :8120) is in [partial-refund-proof.txt](evidence/partial-refund-proof.txt); [run.md](run.md) links the live finance and COD evidence. The prior type-check failures are listed in [checks.txt](evidence/checks.txt); no frontend change or new type-check claim here.

Independent reviewer: OpenAI GPT-6.2 Astra Medium; earlier round Claude Opus reviewed the original GPT fixes, Claude and Grok supplied follow-ups. No new L2 app fix, no delegate, no integration with other lanes. At takeover only the three generated Csa/Foundation/integrations JS directories were untracked; untouched.
