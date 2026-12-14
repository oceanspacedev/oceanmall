# OceanMall same-order role handoff QA
Extract into the root of a qa/<name> branch based on staging.
Replace the previous oceanmall-transaction-full.yml and add the new PHP test.
Keep the other two workflows unchanged.
The full-order-lifecycle job now includes RoleHandoffLifecycleTest (MySQL only).
It tests actual Laravel HTTP/Livewire entry points with separate synthetic actors
and one order, while Komerce payment/delivery responses and callbacks are mocked.
No actual payment, AWB, pickup or external label PDF is generated.
Inspect the full-transaction-full-order-lifecycle artifact for JUnit,
handoff-progress.json, handoff.json (created only after the full path passes),
and synthetic invoice, finance CSV, pick list, packing slip and thermal label HTML.
A redirect to the mock provider PDF checks the link, not the remote PDF content.
This is application-level integration testing, not a browser recording.
The new test was linted and discovered by PHPUnit, not executed in MySQL locally.
Run CI before making readiness claims.

Label v2 also verifies before-payment blocking, exact order/shipment IDs, AWB, barcode, recipient, address, phone, service, warehouse, quantity, and zero COD on the prepaid order; see warehouse-label-match.json.
