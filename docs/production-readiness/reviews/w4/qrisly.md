# QRISLY (Komerce) and Komerce payment flows: re-audit

Goal: re-check QRISLY and the Komerce payment flows against the official contracts, best practice,
Bank Indonesia QRIS rules and what an Indonesian online store needs, and say whether QRISLY can be
switched on.

Scope: hub `/Users/apriansyahrs/Documents/Code/oceanmall-qa`, branch `qa/production-readiness`,
HEAD `8a54584`. Inspect only. No tracked file was changed (`git status` shows only the Wayfinder
files that were already untracked). Probes ran from scratch files outside the repo, copied to
`/private/tmp/claude-501/-Users-apriansyahrs-Documents-Code-oceanmall/98ecba4e-ea19-4a82-b88c-7784fab7f017/scratchpad/audit2/qrisly-probes/`.

Not re-reported (already in the registers): D-013 (no caller for `uploadQris`), D-L6-04 (old QR
stays payable after refund / pay again), D-L1-005 (VA cancel 404), D-L7-009 (webhook lookups
seq-scan), the settlement export without refunds, L5-16 (no QRIS id in sandbox).

## Verdict

**QRISLY cannot be switched on safely yet.** Keep `KOMERCE_QRISLY_API_KEY` or
`KOMERCE_QRISLY_QRIS_ID` empty in production. QRIS through the Komerce Payment API is the safe
path.

What blocks it, in order:

1. **QRISLY cannot revoke or expire a QR at the payment network** (A-QRIS-11, inferred, and
   D-L6-04 known). Expiry and cancel are local only. Komerce has not said what happens to a payment
   made after `expiry_time`, or how a payment is matched to a `history_id`. Get these answers from
   Komerce in writing first.
2. **QRISLY offers QRIS up to Rp100 juta, but BI caps one QRIS transaction at Rp10 juta**
   (A-QRIS-01, verified). Customers with orders above Rp10 juta get a QR they cannot pay.
3. **The unique-code amount is charged to the customer, not shown as such, and not recorded**
   (A-QRIS-03, A-QRIS-09, verified). Staff cannot reconcile the store's QRIS account statement
   (which lists Rp150.123) against orders that say Rp150.000.
4. **Operator setup is incomplete**: the master QRIS has to be uploaded by hand (D-013, known).
   QRISLY routing is env-only and silent (A-QRIS-13). Check with the QRIS acquirer that a
   third-party dynamic QR built from the store's static QRIS is allowed under its merchant terms
   (A-QRIS-12, owner decision).

Fix A-QRIS-02 (shared webhook rate limit) before launch whatever is decided about QRISLY. It also
affects Payment API VA/QRIS callbacks.

## Comparison: QRISLY vs Payment API QRIS (as implemented)

| | QRISLY | Payment API QRIS |
|---|---|---|
| Where the money lands | the store's own QRIS account (the static QRIS uploaded to QRISLY; contract example `provider: DANA`). Inferred | Komerce balance |
| Webhook auth | none in the contract; the code re-reads status by `history_id` (`KomerceQrislyWebhookController.php:16-19`) | HMAC-SHA256 of the raw body, `hash_equals` (`KomerceCallbackSignature.php:21-27`) |
| Webhook verdict "not paid yet" | 200, acknowledged (`KomerceQrislyWebhookController.php:54-63`) | 503 + `Retry-After` (`KomercePaymentWebhookController.php:54-56`) |
| Amount check | `abs(paid - price) <= 999` (`MarkOrderPaidFromKomerce.php:100-101`, `MarkOrderPaid.php:83-88`) | exact |
| Remote cancel | none (`KomerceDriver.php:390-403`) | `POST /payment/cancel` (sandbox answers 404, D-L1-005) |
| Merchant reference sent | none; the only link is the returned `history_id` | `order_id` = order number |
| Amount range | Rp1.000 – Rp100.000.000 (`KomerceDriver.php:48-50`) | catalog `min_amount`/`max_amount` (10.000 – 10.000.000 in the contract) |
| Customer pays | `final_amount` = price + unique code | exactly the order total |

## Clear defects, safe to fix in code

### A-QRIS-01 · medium · bug · verified
**QRIS is offered up to Rp100 juta when QRISLY is on. BI caps one QRIS transaction at Rp10 juta.**

- Evidence: `KomerceDriver.php:50` `QRISLY_MAX_AMOUNT = 100_000_000`. `withQrislyCatalog()`
  (`KomerceDriver.php:857-880`) overwrites the official catalog's QRIS `max_amount` (10.000.000
  in `docs/official-contracts/payment-api-v1.md`) with 100.000.000, and `amountLimitsFor()`
  (`:133-139`) returns the same. The repo test asserts this override:
  `tests/Feature/Komerce/QrislyCheckoutTest.php` (method at line 296), lines 324-337: the catalog's
  `max_amount 10000000` becomes `100_000_000`. `initiatePayment()` routes any QRIS order up to
  100M to QRISLY (`KomerceDriver.php:286`). BI rule: PADG 24/1/PADG/2022 FAQ caps a QRIS
  transaction at Rp10.000.000. Issuers may set lower daily limits on top of that.
- Failure: an order of Rp12.500.000 with QRIS selected → checkout accepts it, QRISLY issues a QR
  for 12.500.xxx → every e-wallet / m-banking app refuses it → the customer cannot pay, the stock
  is held until the QR expires, and the customer has to cancel and order again with VA.
- Fix: cap QRIS at `min(catalog max, 10_000_000)` for both sub-providers. Set
  `QRISLY_MAX_AMOUNT = 10_000_000`, keep the catalog max in `withQrislyCatalog()` instead of
  raising it, and give `amountLimitsFor()` a 10M QRIS max when the catalog is unreachable (today it
  returns `null` for Payment API QRIS, `:142-146`). Update the asserts in `QrislyCheckoutTest`.

### A-QRIS-02 · medium · bug · verified
**All Komerce webhooks share one 60-per-minute rate-limit bucket per source IP.** A burst of
delivery callbacks makes payment and QRISLY callbacks fail with 429.

- Evidence: `app/Integrations/Komerce/routes/webhooks.php:18,22,26` all use `throttle:60,1`.
  Laravel keys an unnamed throttle by `route domain | client IP` with an empty prefix
  (`vendor/laravel/framework/src/Illuminate/Routing/Middleware/ThrottleRequests.php:95,217-223`),
  so the three routes share one counter. The Stripe and Xendit webhooks and the guest cart routes
  use the same `throttle:60,1` (`routes/web.php:83,133`, `app/Integrations/Xendit/routes/webhooks.php:17`).
- Probe (`qrisly-probes/WebhookThrottleProbeTest.php`):
  `60 delivery posts -> {"200":60} then qrisly=429 payment=429`, and the control from another IP gives
  `qrisly=200`.
- Failure: Komerce sends 60 or more delivery status callbacks in a minute from its callback IP, for
  example after a pickup batch. The PAID callback that follows gets 429. If Komerce does not retry
  a 429 (its retry policy is undocumented), a VA order stays "Menunggu pembayaran" until the
  customer presses "Cek status" or `orders:expire-unpaid` reconciles it at the 24 h expiry.
  Shipping is delayed by the same amount. Behind a load balancer with a wrong `TRUSTED_PROXIES`
  (default `127.0.0.1,::1`, `config/trustedproxy.php:20`), every visitor and every webhook shares
  the bucket.
- Fix: define a named limiter per webhook route, keyed by route name + IP with a generous limit
  (for example 600/min), or drop the IP throttle on the HMAC-signed payment route. Add
  `TRUSTED_PROXIES` to the go-live checklist.

### A-QRIS-03 · medium · bug · verified
**The QRISLY unique code is paid by the customer but recorded nowhere staff can see.** Orders,
transactions and settlement say the order total. The store's QRIS statement says the total plus
the code.

- Evidence: the transaction amount is the order total (`CreateKomercePayment.php:150`). Capture only
  flips its type and status (`MarkOrderPaid.php:103-106`). `final_amount` survives only inside
  `metadata.komerce_response` JSON. The cpanel table shows `amount` and the reference
  (`app/Livewire/Shopper/OrderPaymentTransactions.php:73-85`).
- Probe (`QrislyAuditProbeTest::test_probe_unique_amount_is_shown_but_not_recorded`):
  `order.price_amount=150000 instructions.amount=150123 initiate.amount=150000`, and after the
  webhook `payment_status=paid gateway_fee=0 net_settlement=150000 transactions=[{"type":"capture","status":"success","amount":150000,...}]`.
- Failure: the store's QRIS account shows a Rp150.123 credit. Staff searching cpanel for 150.123
  find nothing. Daily totals differ from the settlement report by the sum of the codes, and a
  refund pays back 150.000 for a 150.123 payment.
- Fix: store `expected_paid_amount` (the generated `final_amount`) and `paid_amount` (the read-back)
  in the transaction metadata. Show "Dibayar" and the sub-provider in `OrderPaymentTransactions`.
  Use the paid amount in the settlement gross for QRISLY rows.

### A-QRIS-04 · low · bug · verified
**The QRISLY amount check accepts underpayment.** The tolerance is ±999 around the order total
instead of an exact match to the amount the QR was generated for.

- Evidence: `MarkOrderPaidFromKomerce.php:101` passes `amountTolerance: 999`. `MarkOrderPaid.php:86`
  checks `abs($confirmedAmount - $expected) > $amountTolerance`, with `$expected` = order total
  (see A-QRIS-03).
- Probe: `read-back final_amount=149001 price=150000 -> payment_status=paid disputes=0`.
- Failure: impact is small today because the amount is fixed inside the QR and the read-back is
  authenticated. But with `KOMERCE_QRISLY_UNIQUE_AMOUNT=false`, or a QRISLY mismatch, a payment up
  to Rp999 short marks the order paid with no dispute.
- Fix: compare against the stored generated `final_amount` with zero tolerance. When it is missing,
  accept only `price <= paid <= price + 999`.

### A-QRIS-05 · medium · bug · verified
**`gateway_fee` is never written, so the settlement report always shows "Biaya Gateway Rp 0" and
"Net Settlement" equal to gross** for Komerce VA/QRIS (and every other provider).

- Evidence: `grep -rn gateway_fee app` finds only readers: `FinanceReportService.php:61,210`,
  `RecordOrderPaidFinancials.php:48`, `OrderSummary.php:81` and the export. There is no writer and
  no input field. The probe shows `gateway_fee=0 net_settlement=150000`.
- Failure: the finance report overstates what reaches the bank by the provider fee on every
  prepaid order (Komerce VA fee, QRIS MDR of 0.7% above Rp100.000 for non-micro merchants from
  1 Oct 2026), so margin is overstated too.
- Fix: the owner supplies the fee schedule per channel. `RecordOrderPaidFinancials` writes
  `gateway_fee` from config at OrderPaid. Staff can correct it on the order.

### A-QRIS-06 · medium · best-practice · verified (grouping), inferred (destination)
**The settlement report puts QRISLY and Payment API QRIS in one "QRIS" row, although the money
lands in different accounts.**

- Evidence: one payment method row `komerce-qris` serves both
  (`KomercePaymentMethodSeeder.php:68-75`). The settlement key is `driver|method title`
  (`FinanceReportService.php:206-208`), so both become `komerce|QRIS`.
- Failure: with QRISLY on and the Payment API kept for QRIS above the cap, or after switching
  between them, finance cannot tell which part of "QRIS" to expect in the Komerce withdrawal and
  which part is already in the store's QRIS account.
- Fix: add the sub-provider from the capture transaction's `metadata.komerce_provider` to the
  channel key and label (for example "QRIS · QRISLY (akun QRIS toko)" and "QRIS · Komerce Payment").

### A-QRIS-07 · medium · best-practice · verified (code trace)
**The web QR has no countdown, keeps showing an expired QR as payable, and stops checking status
after 3 minutes.** Mobile already has all three right.

- Evidence: `payment-instructions-panel.vue:136-141` prints a static "Bayar sebelum …" and renders
  the QR whatever the time (`:223-262`). `order-show.vue:195-202` compares `Date.now()` once inside
  a `computed`, so the check is not reactive. `checkout-success.vue:138-147` polls every 15 s, at
  most 12 times (3 min), while a QRISLY QR lives about 15 min (contract `expiry_time`).
  `order-show.vue` has no polling. Mobile `payment-panel.tsx:52,89-100` has a live countdown and
  flips to an expired strip.
- Failure: a web buyer leaves the tab open, the QR expires, and the page still shows "Belum
  dibayar", the QR and a deadline in the past. With QRISLY the QR may still be payable at the
  network (A-QRIS-11), so the buyer pays an order that `orders:expire-unpaid` cancels minutes later.
  A buyer who pays after minute 3 sees no change until they press the button.
- Fix: reuse a countdown in `payment-instructions-panel.vue`, hide the QR at expiry with "QR sudah
  kedaluwarsa, buat ulang", and poll until `expiry_date`, not a fixed 12 times, on both pages.

### A-QRIS-08 · medium · missing-feature · verified (code trace)
**No "Unduh / Simpan QR" on web or mobile**, so a buyer paying on the same phone cannot pay by
QRIS. Copying the raw EMV string (`payment-instructions-panel.vue:251-259`) is not accepted by
wallet apps.

- Evidence: the web panel offers only "Salin kode QRIS". Mobile `payment-panel.tsx:156-165` shows the
  QR with no save or share action.
- Failure: most Indonesian buyers shop and pay on the same phone. They cannot scan their own screen,
  and the common "scan from gallery" path in GoPay, DANA, OVO and m-banking needs a saved image.
  Large marketplaces offer "Download QR" for this reason.
- Fix: web, a download link on the generated data URL (`qrcode` already makes it). Mobile, save to
  gallery or share via the QR component's `getRef().toDataURL()` plus the share sheet. A native
  media-library dependency would need the owner's OK for the store build.

## Needs a decision by the owner (or an answer from Komerce)

### A-QRIS-09 · medium · needs-owner-decision · verified
**With QRISLY the customer pays up to Rp999 more than the order total, and no page says why.**

- Evidence: `komerce.qrisly_unique_amount` defaults to true (`app/Integrations/Komerce/config/komerce.php:48`). The contract
  example turns 150.000 into 150.123. The web shows the order total `order.price_amount` in the
  header and summary (`checkout-success.vue:315-320`, `order-show.vue:965-973`) next to "Total
  dibayar 150.123" (`payment-instructions-panel.vue:126-130`). Mobile order-placed shows "Total
  belanja" = `price_amount` (API `CheckoutController.php:448`, `order-placed.tsx:272-275`), and its
  compact panel hides the payment amount, while the QR asks 150.123. `grep -i "kode unik"` finds no
  disclosure anywhere. The invoice uses `price_amount`.
- Why it matters: BI forbids passing payment costs to the customer as a surcharge (PBI
  23/6/PBI/2021 Art. 52; BI repeats that MDR "tidak boleh dibebankan kepada konsumen"). A unique
  code is not MDR, but an unexplained amount above the invoice looks like one to a buyer and to a
  regulator, and the buyer's guide says "Cek nominal … di layar" with nothing to check against.
- Options: (a) show "Termasuk kode unik Rp123" wherever the total appears, and refund or credit it on
  refunds; (b) turn `unique_amount` off only if Komerce confirms matching does not depend on it (see
  A-QRIS-11 c); (c) stay on Payment API QRIS, which charges exactly the total.

### A-QRIS-11 · high · needs-owner-decision (Komerce answer) · inferred
**QRISLY cannot revoke a QR, so expiry and cancel are only local. Whether a late payment is ever
reported, and how payments are matched, is undocumented.** This is broader than D-L6-04: it covers
every expired or cancelled QRISLY order, not only refund or pay-again races.

- Evidence: QRISLY generates a dynamic QR from the store's uploaded static QRIS
  (`qrisly-v1.md` §1-2). No cancel endpoint exists. `cancelPayment()` returns `success` locally with
  the comment "local cancellation voids the order safely" (`KomerceDriver.php:395`), and
  `CancelUnpaidKomerceOrder.php:104-107` skips the remote cancel. The `payment.expired` event is
  ignored (`KomerceQrislyWebhookController.php:48-51`). Expiry reconciles only the current
  `history_id` (`SyncKomercePaymentStatus.php:56-62`). There is no job that re-reads expired or
  replaced history ids.
- What works (probe `test_probe_expired_event_and_late_payment_after_local_expiry`): `payment.expired`
  leaves the order pending, `orders:expire-unpaid` at +20 min cancels it (`status=cancelled
  payment_status=voided`), and a later verified `payment.success` records
  `{"type":"paid_after_cancellation","amount":150123,"expected_amount":150000,"status":"open"}`.
  That holds only if QRISLY still reports the payment.
- Failure (inferred): a buyer pays a QR after its `expiry_time`. The static-QRIS-based payment
  settles into the store's QRIS account, but QRISLY has already marked the history expired and never
  sends `payment.success`. The order stays cancelled, the stock is back on sale, and no dispute
  exists. Worse, if QRISLY matches payments by `final_amount` and reuses an amount after expiry, a
  late payment of an old QR could be credited to a newer QR of the same amount: the wrong order is
  marked paid.
- Ask Komerce in writing: (a) is a QRISLY QR still payable after `expiry_time`; (b) is such a
  payment reported (status, webhook); (c) how is a payment matched to `history_id`, and can a
  `final_amount` be reissued while an older QR with that amount is unpaid or expired; (d) webhook
  retry policy on non-2xx and 429; (e) any revoke endpoint.
- Code fix once answered: a daily job that re-reads QRISLY status for failed, replaced and expired
  history ids of the last N days and records disputes. Remove or correct the "voids the order
  safely" comment.

### A-QRIS-12 · medium · needs-owner-decision · inferred
**Check that the QRIS acquirer allows a third party to turn the store's static QRIS into dynamic
QRs for online sales.**

- Evidence: QRISLY's upload takes the store's static QRIS image and returns `provider` (e.g. DANA)
  (`qrisly-v1.md` §1). The store's PJP issued that QRIS under its merchant agreement and category.
  I found no BI/ASPI text that settles this either way.
- Risk: if the acquirer's terms forbid it, or the declared merchant category is offline retail,
  the acquirer can freeze the QRIS account holding the store's sales money.
- Decision: owner asks the acquirer, or stays on Payment API QRIS, where Komerce is the
  merchant-side provider.

### A-QRIS-13 · low · best-practice · verified
**Turning QRISLY on is env-only and silent: setting two env values moves every QRIS order up to the
cap from the Payment API to QRISLY**, with no cpanel switch and no status line.

- Evidence: `KomerceDriver.php:286` prefers QRISLY whenever `Komerce::qrislyEnabled()`
  (key + `qris_id` + entitlement, `Komerce.php:79-83`). `php artisan providers:status` prints only
  `payment | … | komerce` and nothing about the QRIS route. D-013 (known) covers the missing upload
  command.
- Fix: print the QRIS route in `providers:status` and `komerce:capabilities` ("QRIS via QRISLY,
  qris_id …"). Ship the `uploadQris` artisan command (D-013) that also stores `merchant_name` for
  display (A-QRIS-10). Give the operator a cpanel switch for QRISLY separate from the Payment API.

### A-QRIS-10 · low · best-practice · inferred
**The QR is shown without the QRIS logo or the merchant name.** BI/ASPI branding expects the QRIS
mark, and the buyer's guide asks them to check "nama tujuan" with nothing to compare against.

- Evidence: `payment-instructions-panel.vue:224-260` and `payment-panel.tsx:156-165` render only the
  code and a hint.
- Fix: show the QRIS logo and the expected merchant name above the QR. QRISLY's upload response
  returns `merchant_name`.

### A-QRIS-14 · low · best-practice · verified (code), inferred (impact)
**A QRISLY success webhook whose read-back is not yet "paid" is acknowledged with 200.** The Payment
API answers 503 so Komerce retries.

- Evidence: `KomerceQrislyWebhookController.php:54-63` returns 503 only for `lookup_failed`.
- Failure: if QRISLY's status endpoint lags its webhook, the order is confirmed only when the
  customer checks or when `orders:expire-unpaid` reconciles at expiry (up to about 30 min later),
  and only while QRISLY is entitled.
- Fix: answer 503 for `not_paid` when the `history_id` belongs to an open order, like the Payment
  API route.

## Checked and fine

- Unknown `history_id` on the unsigned QRISLY webhook makes no outbound call. Probe:
  `[probe unknown] http=200 outbound=0`.
- Payment API webhook: HMAC over the raw body with `hash_equals`, a fresh read-back, and 503 on a
  failed or not-yet-paid read-back.
- Duplicate or second payment: a repeated `payment.success` returns `already_processed`. A
  different paid QR on a paid order records a double-payment dispute (`MarkOrderPaidFromKomerce.php:139-143`).
  The repo's QRISLY tests pass: `php -d memory_limit=1G vendor/bin/phpunit --filter Qrisly` gives
  `52 passed, 602 assertions`.
- Paid after cancel records a dispute with the verified amount, not the order total. The cpanel has
  a dispute inbox (`shopper.orders.disputes`).
- Expiry: `orders:expire-unpaid` reads QRISLY status before cancelling, refuses to cancel on a
  failed lookup, and holds the order a day when `expiry_time` is missing (probe: `after +2h
  status=new`).
- Provider switching: the QRISLY webhook gate checks keys only, not the active-provider selection
  (`AcknowledgeDisabledWebhook.php:51-64`), so QRs issued before a switch are still settled. The
  read-back runs with `verifyEvenIfUnentitled: true`.
- No customer surcharge on Payment API VA/QRIS: no payment fee is added at checkout (grep for
  `biaya layanan|admin_fee|payment_fee|surcharge` finds only courier `service_fee`).
- Mobile QR: live countdown, expired strip, polling on foreground.

## Evidence commands

```
cd /Users/apriansyahrs/Documents/Code/oceanmall-qa
php -d memory_limit=1G vendor/bin/phpunit --filter Qrisly                 # 52/52 passed
php -d memory_limit=1G vendor/bin/phpunit <audit2>/qrisly-probes/QrislyAuditProbeTest.php
php -d memory_limit=1G vendor/bin/phpunit <audit2>/qrisly-probes/WebhookThrottleProbeTest.php
php artisan providers:status
```

Probe output (verbatim):

```
[probe unique] order.price_amount=150000 instructions.amount=150123 initiate.amount=150000
[probe unique] after webhook payment_status=paid gateway_fee=0 net_settlement=150000 transactions=[{"type":"capture","status":"success","amount":150000,"reference":"QRIS-HIST-1"}]
[probe underpay] read-back final_amount=149001 price=150000 -> payment_status=paid disputes=0
[probe expired] after payment.expired webhook: status=new payment_status=pending
[probe expired] after orders:expire-unpaid at +20 min: status=cancelled payment_status=voided
[probe expired] late payment.success -> http=200 order.status=cancelled dispute={"type":"paid_after_cancellation","amount":150123,"expected_amount":150000,"status":"open"}
[probe no-expiry] instructions.expiry_date=NULL after +2h status=new
[probe unknown] http=200 outbound=0
[probe throttle] control from another IP qrisly=200
[probe throttle] 60 delivery posts -> {"200":60} then qrisly=429 payment=429
```

The first probe run reported "no dispute" for the late payment. The cause was the probe, not the
app: Laravel uses the first matching `Http::fake` stub, so the second fake never answered. The
corrected probe reads the answer from a property.

## Sources (BI rules)

- BI, MDR QRIS ditanggung merchant, tidak boleh dibebankan ke konsumen: https://www.bi.go.id/id/publikasi/ruang-media/cerita-bi/Pages/mdr-QRIS.aspx
- Larangan surcharge, PBI 23/6/PBI/2021 Pasal 52 (reported): https://katadata.co.id/amp/finansial/makro/6710a9787ef30/bank-indonesia-larang-pedagang-bebankan-biaya-qris-ke-konsumen-ini-sanksinya/
- Batas Rp10.000.000 per transaksi QRIS, FAQ PADG 24/1/PADG/2022: https://www.bi.go.id/id/publikasi/peraturan/PublishingImages/Pages/PADG_240122/FAQ_PADG_240122.pdf
- MDR 0% expansion from 1 Oct 2026: https://www.bi.go.id/id/publikasi/ruang-media/news-release/Pages/sp_2819126.aspx
