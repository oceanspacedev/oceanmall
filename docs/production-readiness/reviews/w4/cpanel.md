# /cpanel operator side: re-audit (A-CP)

Goal: check the /cpanel seller and operator side (Shopper plus `app/Livewire`, `app/Integrations/*/Livewire`) against best practice and what an Indonesian online store needs, and report only what the readiness run did not already record.

- Code: `/Users/apriansyahrs/Documents/Code/oceanmall-qa`, branch `qa/production-readiness`, HEAD `8a54584`. Inspect only. No tracked file changed (`git status --porcelain` shows the same 5 untracked Wayfinder files before and after).
- Known items read first and not repeated: `docs/production-readiness/REPORT.md`, `defects.tsv`, `lane-defects.tsv`, `scenarios.tsv` (L2, L3, L5 notes).
- `php artisan route:list --path=cpanel` lists 59 routes. Ten custom routes sit in the `web` group (`routes/web.php:185-218`), the rest in Shopper's group.
- Evidence tests live outside the repo: `audit2/cpanel-evidence/CpanelOperatorAuditTest.php`. Each test asserts the current (defective) behaviour, so green means the defect is real. Rerun from the hub:
  `php -d memory_limit=1G vendor/bin/phpunit --testdox <abs path>/cpanel-evidence/CpanelOperatorAuditTest.php`
  Result at `8a54584`: 11 tests, 48 assertions, all green (`audit2/cpanel-evidence/run-final.txt`).

## Summary

| id | sev | category | one line | proof |
|---|---|---|---|---|
| A-CP-07 | high | bug | Margin report books shipping fee and output PPN as gross profit | verified (test) |
| A-CP-06 | high | bug | Provider switch saves a family with no credentials, no warning, no trail | verified (test, tinker) |
| A-CP-01 | medium | bug | Refund can be booked on an order that was never paid | verified (test) |
| A-CP-02 | medium | bug | A dispute settled by refund can be flipped to "Ditutup" | verified (test) |
| A-CP-03 | medium | bug | A restocked return can be rejected, then approved again | verified (test) |
| A-CP-04 | medium | bug | One bank mutation reference settles two orders | verified (test) |
| A-CP-05 | medium | bug | AWB issuing follows `edit_orders`, not `orders.fulfill` | verified (test + trace) |
| A-CP-08 | medium | bug | Pick list prints goods of cancelled and unpaid orders, ignores warehouse | verified (test) |
| A-CP-09 | medium | bug | Read-only finance permission rewrites CSA posting config | verified (test) |
| A-CP-10 | medium | bug + owner | CSA posts 11 % PPN when unset, order PPN as "Biaya Lainnya", never posts refunds or returns | payload verified (test), ERP effect inferred |
| A-CP-11 | medium | best-practice | No audit trail for settings, roles, customer anonymize, price edits | verified (grep) |
| A-CP-12 | medium | missing-feature | Customer is never told about proof rejection, return decision, refund, cancel reason | verified (trace) |
| A-CP-13 | medium | missing-feature | No place to record the customer's refund bank account | verified (grep) |
| A-CP-14 | medium | missing-feature | RMA refund step is unreachable; return refunds are not linked to the RMA | verified (grep) |
| A-CP-15 | medium | owner | No customer block in /cpanel (only irreversible anonymize), no data export | verified (trace) |
| A-CP-16 | low | missing-feature | `security_stock` is stored but nothing reads it: no low-stock alert | verified (grep) |
| A-CP-17 | low | best-practice | Product weight optional, default unit kg, missing weight quoted as 1 kg | verified (trace) |
| A-CP-18 | low | best-practice | Stock adjustment reason is pre-filled, free text, unlocked check | verified (trace) |
| A-CP-19 | low | bug | Deleting a payment method strands unpaid orders and loses the method on old orders | inferred (trace) |
| A-CP-20 | low | owner | Vouchers: no free-shipping type, no cap on percentage discounts | verified (schema) |
| A-CP-21 | low | missing-feature | Order list: no AWB search, no payment-method / courier / warehouse filter, no export | verified (trace) |
| A-CP-22 | low | owner | Manual transfer: no unique code, no four-eyes rule on refunds, admin-set staff passwords | verified (grep) |

## Clear defects, safe to fix in code

### A-CP-07 (high, bug) Margin report counts shipping and PPN as profit

- Evidence. `app/Support/FinanceReportService.php:52-58`: `gross = price_amount`, `netRevenue = gross - refunds`, `grossProfit = netRevenue - cogs - gatewayFee`. `price_amount` includes the shipping fee and exclusive PPN. Nothing subtracts courier cost or PPN keluaran. `gateway_fee` and `actual_shipping_cost` exist as columns (`2026_11_26_000200_*`) but no code writes them (grep), so `net_settlement = price_amount` for every order (`app/Listeners/RecordOrderPaidFinancials.php:47-49`).
- Scenario (test `test_margin_report_counts_shipping_and_output_ppn_as_profit`). Item Rp100.000, HPP Rp60.000, ongkir Rp15.000, PPN Rp11.000, paid Rp126.000. Report shows gross profit Rp66.000, margin 52,4 %. The goods earned Rp40.000 (40 %). The owner sees margin inflated by every rupiah of shipping and tax.
- Fix. Revenue = `price_amount - tax_amount - shipping collected - refunds` (or keep shipping as revenue and subtract the courier cost per shipment from `order_shipments.cost`). Show PPN keluaran as a liability line. Leave `gateway_fee` visible as "belum diisi" until a source exists.
- Not known before. L1-014 checked that rows match the order, not what the margin means.

### A-CP-06 (high, bug) Provider switch has no readiness check, no confirmation, no trail

- Evidence. `app/Livewire/Shopper/Pages/Settings/PaymentMethods.php:38-77` and `Settings/Carriers.php:39-79` build the options from `ActiveProvider::knownFamilies()`, which lists every registered driver. `php artisan tinker` at HEAD: payment known `[komerce, xendit, midtrans, stripe]`, configured `[komerce]`; shipping known `[komerce, biteship, kiriminaja, ups, fedex, usps]`, configured `[komerce]`. The action writes `sh_settings.active_*_provider` with `locked=true` and nothing else. AGENTS.md says an explicitly named provider without a key is not replaced, and once written the setting wins over env with no way back to auto.
- Scenario (test `test_provider_switch_saves_a_family_with_no_credentials`). Staff with `access_setting` picks "Usps" (or "Stripe") and presses save. `ActiveProvider::allows(SHIPPING, 'rajaongkir')` becomes false. Checkout offers no courier (or no online payment) at once. Nobody can tell who did it or when. `access_setting` is the same permission that edits legal pages, taxes and zones.
- Fix. Offer only `configuredFamilies()` plus "none". Require a confirmation that names the effect ("checkout akan berhenti menawarkan ..."). Write an audit row (see A-CP-11). Consider an admin-only gate for the switch.

### A-CP-01 (medium, bug) Refund booked on an unpaid order

- Evidence. `app/Actions/Orders/RecordOrderRefund.php:57-72` only caps the sum at `price_amount`. It never checks that money was received. The view hides the form unless paid (`order-finance-ops-panel.blade.php:255`), but `OrderFinanceOpsPanel::recordRefund()` (`app/Livewire/Shopper/OrderFinanceOpsPanel.php:140-170`) is callable regardless.
- Scenario (test `test_refund_can_be_recorded_on_an_order_that_was_never_paid`). Order New, Pending, no capture. A staff member with `orders.refund` posts `recordRefund` with Rp150.000. Result: one `OrderRefund`, one refund transaction, order `payment_status = refunded`. A "refund" of money never received is now on the books and can justify a bank transfer out.
- Fix. In `RecordOrderRefund::handle`, non-dispute path, refuse unless the locked order is `Paid` or `PartiallyRefunded` (or holds a successful capture).

### A-CP-02 (medium, bug) A settled dispute can be rewritten as dismissed

- Evidence. `OrderFinanceOpsPanel::dismissDispute()` (`:250-272`) has no status check and no lock. `PaymentDisputes::dismiss()` (`app/Livewire/Shopper/Pages/PaymentDisputes.php:195-207`) is a public Livewire method no view calls, also unguarded, and it works on any order's dispute. The order-panel close takes no reason. This is separate from REPORT item 7 (double refund); here the status and resolution note are overwritten.
- Scenario (tests `test_order_panel_dismiss_overwrites_a_dispute_resolved_by_refund`, `test_dispute_queue_public_dismiss_overwrites_a_resolved_dispute`). Staff A records the dispute refund. Staff B, on an order page opened earlier, presses "Tutup". The dispute becomes `dismissed` with note "Ditutup oleh staf." while `order_refund_id` still points at the booked refund. The dispute queue now files a refunded case under "Ditutup".
- Fix. Lock the dispute row and return unless `open` in both paths. Delete `PaymentDisputes::dismiss()`. Ask for a reason on the order-panel close as the queue already does.

### A-CP-03 (medium, bug) Return status can move backwards

- Evidence. `ProcessReturnRequest::approve()` and `::reject()` (`app/Actions/Cpanel/ProcessReturnRequest.php:26-62`) write the status with no lock and no "must be requested" check. Callers that skip the Filament `visible()` guard: `OrderFinanceOpsPanel::approveReturn/rejectReturn` (`:172-203`, reachable from a stale order page) and the unused public `OrderReturns::approve/restock/reject` (`app/Livewire/Shopper/Pages/OrderReturns.php:195-225`). `rejectReturn` also hardcodes the reason "Ditolak oleh tim CS.".
- Scenario (test `test_reject_return_overwrites_a_restocked_return`). Warehouse restocks the return. CS on a stale order page presses "Tolak". Status becomes `rejected` while `restocked_at` is set and the goods are back on sale. A second call to `OrderReturns::approve` flips it to `approved`.
- Fix. Lock the row and allow only `requested -> approved|rejected`, `approved -> restocked`. Delete the three unused public methods. Ask for the rejection reason on the order panel.

### A-CP-04 (medium, bug) One bank transfer settles two orders

- Evidence. `MarkOrderPaid` looks up the reference only within the same order (`app/Actions/Orders/MarkOrderPaid.php:71-79`). `VerifyPaymentProof::approve` takes any reference and defaults it to `proof-<id>-<number>` when blank (`app/Actions/Cpanel/VerifyPaymentProof.php:56-59`). The queue labels the reference "Opsional" (`ManualPaymentProofs.php:123-124`) and the order panel approves with the customer's own `transfer_amount` (`OrderFinanceOpsPanel.php:79-84`). No proof file hash is stored (grep finds none).
- Scenario (test `test_one_bank_mutation_reference_settles_two_orders`). A buyer places two Rp150.000 orders and uploads the same screenshot to both. Staff approves both with mutation reference `MUTASI-BCA-777`. Both orders become paid and two captures share one reference. The store ships twice for one transfer. L2-008 only covered a second proof on the same order.
- Fix. Refuse approval when a successful manual capture with the same reference exists on another order. Make the mutation reference required for manual approval. Store a SHA-256 of each proof and warn on reuse.

### A-CP-05 (medium, bug) AWB permissions contradict the fulfilment role

- Evidence. `GranularPermissionsSeeder` describes `orders.fulfill` as "Memproses pesanan, menerbitkan resi, & memperbarui pelacakan gudang". Yet `CreateShippingLabel` mount and save authorize `edit_orders` only (`app/Livewire/Shopper/SlideOvers/CreateShippingLabel.php:38,203`), and `IssueOrderFulfillment` has no gate. The same holds for the shipments page print and refresh actions (`OrderShipments.php:67,97`) and manual tracking events (`ShipmentAddEvent.php:29` plus Shopper's `save()`), which can mark a parcel Delivered and complete the order. The Komerce card and `OrderFulfillment` use `manage-order-fulfillment`.
- Scenario (test `test_awb_form_follows_edit_orders_not_the_fulfilment_permission`). A "Gudang" role with `orders.fulfill` gets 403 on the AWB form. A "CS" role with `edit_orders` and no `orders.fulfill` opens it, and its save books a paid courier at Komerce for a provider order.
- Fix. Authorize `CreateShippingLabel`, the two shipments-page actions and `ShipmentAddEvent::save` with `manage-order-fulfillment`.

### A-CP-08 (medium, bug) Pick list includes orders that must not ship

- Evidence. `WarehouseDocsController::pickList()` (`app/Http/Controllers/Cpanel/WarehouseDocsController.php:20-53`) loads `whereIn('id', $ids)` and sums every item. No payment, cancel or warehouse filter. Bulk labels do filter by printable shipment.
- Scenario (test `test_pick_list_prints_items_of_a_cancelled_unpaid_order`). Staff select a page of orders in the list and print "Cetak Pick List". Cancelled and unpaid orders are counted, and with two warehouses each picker sees the other warehouse's lines.
- Fix. Keep only orders that are paid (or COD) and not cancelled, and list `order_shipment_lines` grouped by `order_shipments.inventory_id`.

### A-CP-09 (medium, bug) CSA config writable with a read-only finance permission

- Evidence. `CsaIntegrationPage::canManageSettings()` returns `isAdmin() || Gate::allows('finance-dashboard')` (`app/Integrations/Csa/Livewire/CsaIntegrationPage.php:540-545`). `finance.view_dashboard` is described as "Lihat Metrik Keuangan & Laporan". `canManageSync()` also admits `orders.fulfill`.
- Scenario (test `test_finance_viewer_rewrites_csa_posting_settings`). A finance viewer sets `default_customer_id`, turns off `auto_cancel` and sets PPN 0. Every later ERP posting follows. No trail.
- Fix. Gate settings on admin (or `access_setting`). Keep finance viewers read-only.

### A-CP-10 (medium, bug plus owner decision) CSA tax and refund posting

- Evidence. `CsaPayloadBuilder::buildBsoAdd()` uses `ppnPercent() ?? 11.0` (`app/Integrations/Csa/Support/CsaPayloadBuilder.php:164`) and divides item totals by 1,11 as if prices include PPN. `buildBjualAdd` omits PPN when unset. The order's `tax_amount` is never sent; the difference between `price_amount` and items plus shipping goes to `nadj2` "Biaya Lainnya" (`:312-326`). CSA listens only to `OrderPaid`, `OrderCompleted`, `OrderCancelled` (`CsaServiceProvider.php:82-84`); partial refunds and restocked returns never reach the ERP. The first internal staff note is copied into `orders.notes` (`app/Livewire/Shopper/OrderNotes.php:48-49`) and sent as `cjlfoot3`.
- Scenario (test `test_csa_bso_payload_defaults_to_11_percent_and_posts_order_ppn_as_other_fee`). Store with exclusive PPN, no CSA PPN set, api_type `bso_x`. Payload carries `npctppn = 11`, `nadj = 15.000` ongkir, `nadj2 = 11.000` "Biaya Lainnya". If CSA computes PPN from `npctppn` the ERP books PPN twice (inferred; no CSA spec in the repo). A Rp50.000 partial refund leaves the ERP sale at full value.
- Fix. Take PPN from the store tax settings, send it as PPN, not as a fee. Add a CSA queue entry (or at least a "needs manual ERP adjustment" flag) for refunds and restocked returns. Stop copying internal notes into `orders.notes`. Owner decision: which CSA document represents a refund or return.

## Needs a business decision by the owner (or missing feature)

### A-CP-11 (medium, best-practice) No audit trail outside orders

Only `OrderNote` (per order) and `AllocationOverrideLog` exist (grep for `Log::`, `activity(`, audit tables in `app/Livewire`, `app/Http/Controllers/Cpanel`, `app/Integrations/Csa/Livewire` finds nothing else). Unrecorded: provider switch, payment method and carrier toggle/edit/delete, taxes, general settings (NPWP/PKP, invoice prefix), legal pages, role permission changes, staff suspend, customer anonymize, product price and cost edits, discount edits, CSA config. For a store that moves money and holds personal data (UU PDP), each of these needs who, when, old value, new value. Smallest fix: one `audit_logs` table written from model `updated` observers on `Setting`, `PaymentMethod`, `Carrier`, `Role` permission sync, `Price`, `Discount`, `User` (suspend/anonymize), plus the CSA save.

### A-CP-12 (medium, missing-feature) Customer is not told about staff decisions

`OrderNotificationType` has six cases only (`app/Enums/OrderNotificationType.php`). `VerifyPaymentProof::reject`, `ProcessReturnRequest::approve/reject`, `RecordOrderRefund` and the cancel reason notify nobody. A buyer whose proof is rejected learns it only by opening the order, while the order keeps ageing toward expiry. The cancel message says "telah dibatalkan" with no reason (reason lives only in an audit note, `CancelOrderWithProviders.php:129,192`). Fix: add `ProofRejected`, `ReturnApproved`, `ReturnRejected`, `Refunded` and pass the reason.

### A-CP-13 (medium, missing-feature) Refund destination is never captured

Komerce, Xendit and Midtrans drivers all return `supportsRefunds() = false`, so every refund is a manual transfer. `RecordOrderRefund` accepts `bankDetails` but no caller passes it (grep), the refund form has no bank, account number or holder field, and the storefront has no refund-account form. Staff must collect the account by chat and the system never records where money went. The "API Gateway" refund option always fails for this store. Owner decision: ask the buyer for the account in the cancel/return flow, or let staff enter it; hide the gateway option when no driver supports refunds.

### A-CP-14 (medium, missing-feature) RMA refund step is unreachable

`ProcessReturnRequest::refund()` has no caller (grep), so `STATUS_REFUNDED` and the "Selesai Refund" tab are never reached and refunds for returns are booked through the generic form without `return_request_id`. Finance cannot tell which refund paid which RMA, and the RMA lifecycle ends at "Sudah Restock". Fix: a "Refund retur" action on approved or restocked returns that calls `refund()` with the amount for the returned lines.

### A-CP-15 (medium, owner) Customer blocking and data rights

- Staff can suspend staff (`TeamIndex`, which excludes the customer role) but there is no customer suspend in /cpanel. `User::suspend()` exists and the D-FV-002 work enforces it, yet only tests and tinker call it for customers. The only customer action is Shopper's irreversible anonymize (`vendor/shopper/framework/src/Livewire/Pages/Customers/Show.php:50-87`).
- Anonymize has no check for open orders (a paid order in transit loses its customer e-mail) and leaves order addresses, phone numbers and payment-proof sender names. Retention for tax records is legitimate, but it must be a decision.
- No customer data export (UU PDP right of access).
- Decision: add a reversible "Blokir pelanggan" action, an open-order guard on anonymize, a data export, and a written retention rule.

### A-CP-16 (low, missing-feature) No low-stock alert

Shopper stores `security_stock` from the product form; nothing in `app/` or `resources/` reads it (grep). `OperationalAlerts` counts proofs, disputes, returns and overdue shipments only. Reserved versus available stock is not shown. Fix: a dashboard count and list of variants at or below `security_stock` per warehouse.

### A-CP-17 (low, best-practice) Product weight

`ShippingField` makes weight optional with default unit kg (`vendor/shopper/framework/src/Components/Form/ShippingField.php:39-47`). `BuildShippingPackages::packageWeight()` quotes a missing weight as 1 kg (`app/Actions/Checkout/BuildShippingPackages.php:98-101`). A seller typing "250" meaning grams gets a 250 kg parcel quote; a product without weight is quoted at 1 kg and the courier bills the difference. Seed data is clean (115 visible products, 0 without weight). Fix: require weight before publish and default the unit to gram.

### A-CP-18 (low, best-practice) Stock adjustment reason

The "reason required" check is satisfied by the pre-filled default "Penyesuaian stok manual" / "Penyesuaian stok varian" (`app/Livewire/Shopper/Products/Inventory.php:84`, `VariantStock.php:47`). Reasons are free text, so stock opname, damage and PO receipts cannot be reported apart. The negative-stock check reads then writes without a lock. Fix: empty default, a reason-code select, and the check inside a locked transaction.

### A-CP-19 (low, bug, inferred) Deleting a payment method

`PaymentMethods` offers delete (`:186-190`). `sh_orders.payment_method_id` is `nullOnDelete` and `PaymentMethod` has no soft delete. A never-initiated unpaid order then matches neither `pendingOrders()` nor `neverInitiated()` in `ExpireUnpaidOrders` and keeps its stock reserved; paid orders lose the method name in exports and the CSA bank map throws "tanpa metode". Fix: refuse delete while orders reference the method and offer disable instead.

### A-CP-20 (low, owner) Voucher types

`sh_discounts` has `percentage` and `fixed_amount` only, no maximum discount for percentages, no budget in rupiah, and per-user limit is a boolean. Indonesian shoppers expect "Gratis Ongkir" vouchers and "diskon 10 % maks Rp20.000". Decision on which to support.

### A-CP-21 (low, missing-feature) Order list operations

Shopper's index filters payment status, shipping status, date, customer, zone, channel, currency (`vendor/shopper/framework/src/Livewire/Pages/Order/Index.php:210-276`). There is no search by AWB/resi (CS answers courier calls by resi), no filter by payment method, courier or warehouse, and no order CSV export (only the finance export).

### A-CP-22 (low, owner) Manual transfer and staff controls

- Manual transfer has no unique code (kode unik) to match mutations (grep finds none). It pairs with A-CP-04.
- No four-eyes rule: one person can approve proofs and book refunds of any size.
- `CreateTeamMember` sets a password the admin chooses; no invite link and no forced change at first login.

## Checked, nothing new beyond known items

- Staff 2FA and /cpanel login (D-L3-004/005/006/009, D-L5-1, D-FV-002 residuals): not re-tested.
- Allocation override, multi-warehouse allocation, Komerce card actions, manual AWB on Starter, COD remittance (L1, L2, L3-016/017).
- Proof approval amount checks, second proof after settlement or partial refund (D-L2-005, D-L2-011).
- Finance export CSV/XLSX, PPN report on shipping (D-L1-004), settlement without refund column, COD deductions (REPORT open decisions).
- Cost price never reaching customers (L3-013, D-L5-4). Customer anonymize session revocation (D-FV-002).
- Discount lifecycle and limits (L3-018..022).
