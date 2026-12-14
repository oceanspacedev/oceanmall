# Lane L1 Komerce coverage (2026-12-11)

Every Komerce call the prepaid lifecycle makes, as exercised on this lane's environment. Hosts:
Payment and Delivery `api-sandbox.collaborator.komerce.id` (sandbox), Shipping Cost
`rajaongkir.komerce.id` (no sandbox, shared daily quota). No key or secret is recorded here; the app
sends `key` for Shipping Cost and `x-api-key` for Delivery and Payment, using separate credentials.

**Real** = the request went to Komerce and the answer is Komerce's. **Simulated** = the provider side
was replaced, and the line says how.

## Payment API (`/user` base)

| Call | Request shape (app → Komerce) | Result on the sandbox | Real / simulated | Evidence |
|---|---|---|---|---|
| `GET /api/v1/user/methods` | none | 200, 10 VA banks + QRIS, min 10.000 (VA) / 1.000 (QRIS), max 9.999.999 (QRIS) | real | `evidence/L1-002-payment-catalogue.txt` |
| `POST /api/v1/user/payment/create` VA | `order_id` (order number), `amount` (IDR integer, order total), `customer{name,email,phone}`, `items[{name,quantity,price}]`, `payment_type=bank_transfer`, `channel_code` (catalogue `bank_code`) | 200, `status=PENDING`, `va_number`, `expired_at` +24 h, for BCA, BRI, Mandiri, Permata, BSI, CIMB, Danamon, BNC, SMBC | real | `evidence/L1-007-va-order.txt`, `evidence/L1-016-va-banks*.txt` |
| same, `channel_code=BNI` | as above | **500** "Payment service is temporarily unavailable. Please try again later", 3 of 3 attempts (ORD-20261211-000056, …066, …073) | real | `evidence/L1-016-va-banks*.txt` |
| `POST /api/v1/user/payment/create` QRIS | as above, `payment_type=qris`, no `channel_code` | 200, `PENDING`, `qr_string` "dummy-qr-openapi-…", **expires after 5 minutes** | real | `evidence/L1-015-qris.txt`, `evidence/L1-021-retry.txt` |
| same, Payment API unreachable | as above | connection error (host pointed at a `.invalid` name in `.env` for one request) | simulated outage | `evidence/L1-027-payment-provider-down.txt` |
| `GET /api/v1/user/payment/status/{payment_id}` | payment id URL-encoded (it contains `/`) | 200 `PENDING` (sync, cancel and expiry re-checks); 200 `EXPIRED` read as failed after the real QRIS expiry; **429** after about 6 calls in a few seconds | real | `evidence/L1-022` screenshots, `evidence/L1-019-va-cancel-probe.txt` |
| `GET /api/v1/user/payment/status/{payment_id}` answering `PAID` | as above | stubbed `PAID` by `komerce:simulate-payment` (the sandbox payment page could not be completed on this run) | simulated | `evidence/L1-008-simulate-payment.txt` |
| `POST /api/v1/user/payment/cancel` | `{payment_id, reason}` | **404 "404 page not found"** (router level), also for 3 path variants; not in the published endpoint list | real | `evidence/L1-019-va-cancel-probe.txt` (D-L1-005) |
| Payment callback → `POST /webhooks/komerce/payment` | `{payment_id, status, amount}`, header `X-Callback-Api-Key` = HMAC-SHA256(raw body, secret) | app answers 401 bad signature, 503 `not_paid` when Komerce still says PENDING, 200 for duplicate / stale / cancelled-order callbacks | simulated: locally signed replays; Komerce cannot reach a laptop | `evidence/L1-023-026-webhooks.txt` |

## Delivery API

| Call | Request shape | Result on the sandbox | Real / simulated | Evidence |
|---|---|---|---|---|
| `GET /tariff/api/v1/destination/search` | `keyword` | 200, 10 destinations ("Kebayoran Baru"), cached 30 days | real | `evidence/screens/L1-006-rates.png` |
| `GET /tariff/api/v1/calculate` | `shipper_destination_id`, `receiver_destination_id`, `origin_pin_point`, `destination_pin_point`, `weight` (kg), `item_value`, `cod` | 200; JNE, SAP, SPX, J&T, Lion, IDExpress; `grandtotal = item_value + shipping_cost`, COD `service_fee` separate | real | `evidence/D-L1-003-store-order-experiment.txt` |
| `POST /order/api/v1/orders/store` | shipper/receiver ids, addresses, pin points, `shipping`, `shipping_type`, `shipping_cost`, `shipping_cashback`, `payment_method=BANK TRANSFER`, `service_fee=0`, `grand_total`, `cod_value=0`, `insurance_value`, `order_details[{product_name, product_variant_name, product_price, product_weight, dimensions, qty, subtotal}]` | before D-L1-003 on a couponed order: **400 "grand_total not match with calculated price"**; after: 201 `order_no` KOM… Accepted only with `grand_total` = undiscounted lines + `shipping_cost` (10 payload variants tried) | real | `evidence/D-L1-003-store-order-experiment.txt`, `evidence/L1-009-automatic-booking.txt` |
| `POST /order/api/v1/pickup/request` | `pickup_date`, `pickup_time` 10:00, `pickup_vehicle` Motor, `orders[{order_no}]` | 201, `status=success` and an AWB (J&T EZ: JO900…) — **changed** since October (no AWB then) | real | `evidence/L1-009-probe-after-booking.json` |
| `POST /order/api/v1/orders/print-label` | `order_no`, `page` (query string) | 200, `path` + base64 PDF; cpanel serves it as `application/pdf` | real | `evidence/L1-010-cpanel.txt` |
| `GET /order/api/v1/orders/history-airway-bill` | `shipping`, `airway_bill` | **400 "invalid cnote/airway bill"** for the sandbox's own AWB | real | `evidence/L1-011-tracking.txt` |
| `GET /order/api/v1/orders/detail` | `order_no` | 200; `order_status` "Batal" after cancel | real | `evidence/L1-020-komerce-delivery-after-cancel.txt` |
| `PUT /order/api/v1/orders/cancel` | `{order_no}` | 200 "success cancel order" (experiments and the staff cancel of a paid order) | real | `evidence/D-L1-003-store-order-experiment.txt`, `evidence/L1-020-*` |
| Delivery callback → `PUT/POST /webhooks/komerce/delivery` | `{order_no, cnote, status}` (no signature; a refresh signal only) | app re-reads the parcel, tracking fails on the sandbox AWB, answers 503 `lookup_failed`, expecting a redelivery (the official webhook page asks for 200 and warns that other answers may lead to retries or to the webhook being deactivated) | simulated: local replay | `evidence/L1-011-tracking.txt` |
| Courier movement (pickup scan, delivered) | none | the sandbox courier never moves a parcel; the cpanel courier simulator (local/testing only) marked pickup and delivery | simulated | `evidence/screens/L1-011-cpanel-delivered.png` |

## Shipping Cost (RajaOngkir, production host)

| Call | Use in L1 | Result | Evidence |
|---|---|---|---|
| `POST /api/v1/calculate/domestic-cost` | `shipping:sync-carriers` probes the warehouse → reference route with 17 codes in one form request | 200, 12 couriers with Cost services, 17 catalog entries synced, 6 enabled via Delivery | `evidence/L1-003-sync-carriers.txt` |

Checkout quotes went to Delivery `calculate`, never to Cost, while Delivery was entitled.

## Not reached

- A real payment callback from Komerce (needs a public HTTPS URL registered in Collaborator).
- A real PAID status (the sandbox payment page could not be completed on this run; Komerce's docs describe a "Simulate Payment" button on it).
- The Collaborator dashboard's Simulator menu, which the official UAT sheet uses to move a delivery order to "sent".
- Real courier tracking events and a real delivered status (sandbox track rejects sandbox AWBs).
- QRISLY (no QRIS id configured; QRIS went through the Payment API).

## Corrections (2026-12-14)

Made after comparing this file with the live official pages (`docs/official-contracts/`). The run
itself and its evidence are unchanged.

- Print label was listed as `GET`; the app sends `POST`, as the official endpoint table says.
- "So Komerce would redeliver" was an expectation, not a documented behaviour: no official page
  promises a redelivery of a payment callback, and the Delivery webhook page asks for a 200 (other
  answers "may lead to retries or webhook deactivation").
- "Sandbox payment pages cannot be completed" is what this run saw. The official introduction says
  the sandbox payment page offers a simulated payment; that was not re-checked.
- The callback shape `{payment_id, status, amount}` in the Payment table is the shape the app
  expects and was replayed locally. The official pages do not define the callback payload.
