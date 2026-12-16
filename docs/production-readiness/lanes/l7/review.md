# L7 independent review (Grok 4.7)

Reviewed the commits already on `qa/l7-parity`. Gemini wrote 926be54, fc6051e, a32a416 and 02da10f. Claude wrote d04dd94 and the uncommitted measurement corrections on top of 56c620e. This review did not re-run the original 14-failure subset from a clean tree; evidence 01 and 02 are that run, and the full suite after the fixes is evidence 18.

## 926be54 fix(tests): remove SQLite-only assumptions (D-L7-001) — ACCEPT

Commit boundary: `926be54` only, seven test files. Concrete failure before it, evidence 01: `notifications.data` is TEXT so `data->>'type'` raises `operator does not exist: text ->> unknown` (9 tests); jsonb reorders keys so `assertSame` fails (3 tests); `sh_orders.number` varchar(32) rejects a 124-character fixture (1 test); `komerce:uat` returns PARTIAL on PostgreSQL where the test expected FAIL (1 test). The replacements still require one matching notification, the same metadata keys and values, the in-memory over-long order number for the driver cap, and FAIL on SQLite. On PostgreSQL the database gate must be PARTIAL and the detail must mention backup. Full suite is green on both databases (evidence 18).

## fc6051e ci(pgsql): PostgreSQL 17 job (D-L7-002) — ACCEPT

Commit boundary: `fc6051e`, `.github/workflows/ci.yml` only. Job `web-pgsql` runs `php -d memory_limit=1G vendor/bin/phpunit` with `DB_CONNECTION=pgsql` against `postgres:17`. `phpunit.xml` does not force SQLite, so the process environment wins: the SQLite pragma test was the only skip in evidence 18. The database password in the workflow is a committed fixture, not a production secret. `COMPOSER_AUTH` is the same optional secret the SQLite job already uses. GitHub Actions was not executed.

## a32a416 fix(shipping): order by id (D-L7-003) — ACCEPT

Commit boundary: `a32a416`. Evidence 02, still at 1438 tests so before this commit's new tests, failed `CodCompatibilityAndPaymentFilterTest` with COD amounts `[56667, 93333]` instead of `[93333, 56667]`, and `Iteration11AdversarialRemediationTest` bug 2 with 66 where 67 was required. Removing `sortBy('id')` on cart lines and re-running `PostgresDeterministicOrderingTest` on PostgreSQL 17 failed: expected inventory ids `[1, 2]`, actual `[2, 1]`. The line was restored and that test passed. Both ordering tests and the two formerly failing tests pass in the full PostgreSQL suite.

## 02da10f fix(komerce): UAT flags from config (D-L7-005) — ACCEPT

Commit boundary: `02da10f`. `KomerceUat.php` no longer calls `env()`. The flags are `komerce.uat.*` in `app/Integrations/Komerce/config/komerce.php`. Evidence 07b is the cached-config failure. Evidence 10, rerun with config cached and the indicator variables absent from the process, still reports `production_database_and_backup=PASS`. The only `env(` hit under `app/` outside a config directory is a comment in `OperatorSwitch.php`.

## d04dd94 fix(csa): scope CsaSettings (D-L7-006) — ACCEPT

Commit boundary: `d04dd94`, provider binding plus `CsaSyncFlowTest`. Evidence 13, before the fix: one `queue:work` process, instance 6167, job 2 still read `ppn_percent` 11 after another process saved 12. After the scoped binding and a worker restart, job 2 used a new instance and read 12. The test failed with `[11, 11]` when the fix was reverted (recorded in that evidence) and passes in both full suites.

## 56c620e sidebar and purchase specs — keep, with the measurement change

The committed sidebar spec counted every `/cpanel/orders` link on the page, including dashboard widgets, which is the 2, 2, 4 pattern in evidence 09. Evidence 11 restricted the count to `nav.sh-si-nav` and could not reproduce a leak on Octane 2.18 or 2.27. The uncommitted spec matches that measurement. Re-run on this turn against one FrankenPHP worker: restricted `[1, 1]`, administrator `[19, 19]`, then three more rounds in the spec, passed (evidence 19). The purchase spec passed the same run: each customer saw only their own cart and address, A placed `ORD-20261211-000053`, B received 403 on A's order page.

## Octane suspects that were not leaks

Evidence 12: two customers alternating on one worker kept their own identity, cart, payment-driver list and shipping capabilities across an ActiveProvider switch and a Komerce Delivery entitlement change. `CheckoutAllocationContext::set` is cleared in a `finally` in `CreateOrder`. `PaymentReturnUrl::remember` is cleared in a `finally` in `InitiateOrderPayment`. Neither was observed leaking. No code change.

## Review independen 3f0da7b (Grok, ditinjau Devin/GPT): ACCEPT

`git diff 3f0da7b^ 3f0da7b` hanya mengubah `OperationalAlerts::render` dan menambah `OperationalAlertsTest`. Shopper menyimpan `ShippingStatus::Unfulfilled` (`unfulfilled`), bukan `unshipped`. Filter `paid`, pengecualian `cancelled`, dan pengelompokan waktu pembayaran (fallback ke `created_at` hanya jika `paid_at` null) tidak berubah. Query ini menghitung **pesanan**, bukan paket, dan tidak mengubah status apa pun. Bukan alarm untuk sebagian paket yang belum dikirim.

- Regresi sebelum fix yang tersimpan di `storage/logs/qa/l7-alerts-red.out`: diharapkan 1, aktual 0. Setelah fix, suite kedua DB lulus (bukti 18); reviewer menjalankan `DB_CONNECTION=sqlite DB_DATABASE=:memory: php -d memory_limit=1G vendor/bin/phpunit tests/Feature/Cpanel/OperationalAlertsTest.php`: 1 lulus, 2 assertion. Tes Grok sendiri tidak menguji pesanan dibatalkan atau belum dibayar.
- Bukti independen PostgreSQL: `php docs/production-readiness/lanes/l7/evidence/23-alert-probe.php` memanggil `render()` aktual, membaca `overdueShipments` dari view. Tabel sementara per sesi, baseline kosong, rollback; tidak mengubah pesanan lane. Waktu dibekukan agar batas 24 jam tidak bergeser.
- Ekspektasi/aktual kumulatif sesuai pada setiap insert: paid/unfulfilled 30 jam **1/1**; tambah shipped **1/1**; cancelled/paid **1/1**; pending/unfulfilled **1/1**; paid 2 jam pada pesanan lama **1/1**; paid tepat 24 jam **1/1**; paid tanpa `paid_at` dibuat 30 jam lalu **2/2**; fallback baru 2 jam **2/2**. Exit 0. Tidak ditemukan false positive untuk kasus yang diminta.
