# Komerce Shipping Delivery API V1: contract reference

> **Last verified**: 14 Desember 2026, against the live pages and the UAT sheet listed below.\
> **Production base URL**: `https://api.collaborator.komerce.id/`\
> **Sandbox base URL**: `https://api-sandbox.collaborator.komerce.id/`\
> **Authentication**: header `x-api-key: <SHIPPING_DELIVERY_KEY>`

## How to read this file

- **Sections 1 to 11** hold only what the official pages state. Field names are exact. Example
  values are illustrative, not copied. A rule that comes from the UAT sheet is in section 12.
- **Section 12** summarises the official UAT sheet.
- **Section 13** lists places where the official material disagrees with itself, and which reading
  OceanMall follows.
- **Section 14** lists what the official pages do **not** define.
- **Section 15** holds OceanMall's own sandbox observations. They are evidence, not contract.

### Official source pages

All under `https://rajaongkir.com/docs/delivery-order-api/`:

| Page | Path |
|---|---|
| Getting Started | `getting_started/Getting-Started` |
| Authorization | `getting_started/api-key` |
| Endpoint (base URL and endpoint table) | `getting_started/base-url` |
| 3PL Availability | `getting_started/3pl` |
| Postman Collection | `getting_started/postman_collection` |
| Search Destination | `search-destination` |
| Calculate | `calculate` |
| Create Order | `Store_order/store_order` |
| About Insurance | `Store_order/about_insurance` |
| About Commodity | `Store_order/about_commodity` |
| Gosend Pricing | `Store_order/gosend_pricing` |
| Detail Order | `detail_order` |
| Pickup Order | `pickup_order` |
| Label Order | `label_order` |
| Cancel Order | `cancel_order` |
| History AWB Order | `history_awb` |
| Webhook | `webhook` |

The short URL `https://rajaongkir.com/docs/delivery-order-api` answers 404.

The UAT sheet is a Google Doc linked from
https://rajaongkir.com/docs/introduction/reference/how-to-input-uat
(`https://docs.google.com/document/d/1G0kbWeHuMU-iwQLZ1vOxlx_ScD9K3UzJ0iMPHF-4km4/`).

Two Introduction pages add to this product. The docs home page (https://rajaongkir.com/docs) and
the Register page (https://rajaongkir.com/docs/introduction/register) say Shipping Delivery needs
the Enterprise plan: its key does not appear after registration until the account is upgraded. The
Check Balance page (https://rajaongkir.com/docs/introduction/reference/check-balance) documents
`GET https://api.collaborator.komerce.id/user/api/v1/wallet/balance` (header `X-Api-Key`) for
checking the wallet balance before shipping requests or label printing; OceanMall does not call it.

---

## 1. Environments, authentication and endpoints

- The key comes from the Collaborator dashboard: Developer → Settings → API Key → Shipping
  Delivery. Keys of other services must not be used (the page names RajaOngkir and Shipping Cost).
- A sandbox key does not work in production until Komerce's administrator approves the access.

| Name | Method | Path |
|---|---|---|
| Search Destination | `GET` | `/tariff/api/v1/destination/search` |
| Calculate | `GET` | `/tariff/api/v1/calculate` |
| Store Order | `POST` | `/order/api/v1/orders/store` |
| Detail Order | `GET` | `/order/api/v1/orders/detail` |
| Cancel Order | `PUT` | `/order/api/v1/orders/cancel` |
| Pickup Order | `POST` | `/order/api/v1/pickup/request` |
| Label Order | `POST` | `/order/api/v1/orders/print-label` |
| History AWB | `GET` | `/order/api/v1/orders/history-airway-bill` |
| Webhook | `PUT` | The merchant's own webhook URL (Komerce calls it) |

Every response uses the envelope `{ "meta": { "message", "code", "status" }, "data": … }`.

## 2. Search destination

- **Query**: `keyword` (city, district, sub-district or postal code).
- **Response `data[]`**: `id`, `label`, `subdistrict_name`, `district_name`, `city_name`, `zip_code`.
- The `id` is the destination id used by Calculate and Store Order.

```json
{
  "meta": { "message": "Sucessfully Get Destination Data", "code": 200, "status": "success" },
  "data": [
    { "id": 72910, "label": "KEDUNGWULUH, PURWOKERTO BARAT, BANYUMAS, 53131",
      "subdistrict_name": "KEDUNGWULUH", "district_name": "PURWOKERTO BARAT",
      "city_name": "BANYUMAS", "zip_code": "53131" }
  ]
}
```

## 3. Calculate

| Query parameter | Required | Type | Meaning |
|---|---|---|---|
| `shipper_destination_id` | yes | int | Origin id from Search Destination |
| `receiver_destination_id` | yes | int | Destination id from Search Destination |
| `origin_pin_point` | yes | string | `latitude,longitude` of the origin |
| `destination_pin_point` | yes | string | `latitude,longitude` of the destination |
| `weight` | yes | float | Kilograms, dot as decimal separator |
| `item_value` | yes | int | Value of the goods in IDR |
| `cod` | no | `yes` / `no` | With `yes`, each row says whether COD is possible |

Pin points are what makes instant couriers (GoSend) quotable.

Response `data` has three lists: `calculate_reguler`, `calculate_cargo`, `calculate_instant`.
Each row:

| Field | Meaning |
|---|---|
| `shipping_name` | Courier, e.g. `JNE`, `JNT`, `SICEPAT`, `IDEXPRESS`, `SAP`, `LION`, `GOSEND` |
| `service_name` | Courier service, e.g. `REG23`, `EZ`, `JTR23` |
| `weight` | Weight from the request |
| `is_cod` | Boolean: COD possible on this route |
| `shipping_cost` | Original shipping price |
| `shipping_cashback` | Discount on the shipping price |
| `shipping_cost_net` | Shipping price after the discount |
| `grandtotal` | Total payment amount |
| `service_fee` | 2,8% of the grand total when the parcel is COD |
| `net_income` | Seller's net income |
| `etd` | Estimated delivery time (free text, may be empty) |

In the official example the numbers relate as `grandtotal = item_value + shipping_cost`,
`service_fee = 2,8% × grandtotal` and `net_income = grandtotal − shipping_cost_net − service_fee`.

Errors: the page says a request without the ids and pin points answers 200 with three empty
lists; other missing parameters answer 422 with a validation message; 400 and 401 as usual.

## 4. Store order

| Field | Required | Rule |
|---|---|---|
| `order_date` | yes | Date of the order |
| `brand_name` | yes | Shown on the label |
| `shipper_name`, `shipper_phone`, `shipper_address`, `shipper_email` | yes | |
| `shipper_destination_id` | yes | Pickup location id |
| `origin_pin_point` | no | `latitude, longitude` of the pickup address |
| `receiver_name`, `receiver_phone`, `receiver_address` | yes | |
| `receiver_destination_id` | yes | Delivery location id |
| `destination_pin_point` | no | `latitude, longitude` of the delivery address |
| `receiver_email` | no | |
| `shipping` | yes | Courier, as returned by Calculate |
| `shipping_type` | yes | Service, as returned by Calculate |
| `shipping_cost` | yes | From Calculate |
| `shipping_cashback` | yes | From Calculate |
| `payment_method` | yes | `COD` or `BANK TRANSFER` |
| `service_fee` | yes | From Calculate for COD; `0` for `BANK TRANSFER` |
| `additional_cost` | yes | Extra costs, e.g. packaging |
| `grand_total` | yes | Product total + shipping cost + additional cost |
| `cod_value` | yes | COD amount; must equal `grand_total` (`0` for `BANK TRANSFER` in the examples) |
| `insurance_value` | yes | Insurance amount (float), see Insurance below; the examples send `0` when not insured |
| `notes` | no | Note for the courier |
| `commodity_code` | no | LION only; defaults to `ABR036` |
| `order_details[].product_name`, `.product_variant_name` | yes | |
| `order_details[].product_price` | yes | Unit price |
| `order_details[].product_weight` | yes | Grams |
| `order_details[].product_width`, `.product_height`, `.product_length` | yes | Centimetres |
| `order_details[].qty` | yes | |
| `order_details[].subtotal` | yes | `product_price × qty` |

Rules stated on the page:

- Phone numbers start with `0` or `62`, never `+62`.
- With `BANK TRANSFER` the shipping cost is deducted from the Collaborator balance when the order
  is created. If the balance is too low the order is not processed.
- Pin points are used when the courier is GoSend.

Response (HTTP 201): `data.order_id`, `data.order_no`. Keep `order_no`: every later call uses it.

Errors: 400 (a value does not match), 401, 422 (a required field is missing), 500.

### Insurance

`insurance_value` is the insurance cost, computed by the merchant:

| Courier | Formula |
|---|---|
| JNE | 0,2% × product total + Rp 5.000 |
| SiCepat | 0,3% × `grand_total`, only when `grand_total` is above Rp 500.000 |
| IDExpress | 0,2% × product total |
| SAP | 0,3% × product total + Rp 2.000 per AWB |
| J&T | 0,2% × product total |
| Lion | 0,3% × product total |
| SPX | 0,2% × product total |
| GoSend | Rp 1.000 (Silver), Rp 2.000 (Gold) or Rp 5.000 (Platinum) |

- The minimum order value eligible for insurance is Rp 300.000.
- The page says some couriers require insurance above a value threshold, and gives SiCepat above
  Rp 500.000 as the example.
- To charge the buyer for it, add the same amount to `additional_cost`.

### GoSend

GoSend prices change within minutes. The price at Calculate and Store Order is an estimate; a
difference at pickup is deducted from the Collaborator balance in the monthly reconciliation. The
provider recommends a short gap between Store Order and the pickup request, and a notice to the
buyer that instant rates can change.

## 5. Detail order

- **Query**: `order_no`.
- **Response `data`**: the Store Order fields (without the email addresses), plus `order_no`,
  `awb`, `order_status`, `booking_id`, `driver_name`, `driver_phone`, `cancelation_reason`,
  `live_tracking_url`, `commodity_code`.
- Errors: 400 "Get Order detail failed" with `data.errors` "Data not found"; 401; 422.

## 6. Cancel order

- **Body**: `{ "order_no": "…" }`.
- An order can be cancelled while it is created or being packed, not once it is shipped, in
  transit or delivered.
- For `BANK TRANSFER` orders the deducted shipping cost is returned to the balance automatically.
- Success: HTTP 200, `data: null`.
- Refused: HTTP 422 "cancel order failed", `data.errors` "Failed Cancel order, order status …".
- Other errors: 400 (`order_no` not found), 401.

## 7. Pickup order

| Field | Required | Rule |
|---|---|---|
| `pickup_date` | yes | `YYYY-MM-DD`, not before today |
| `pickup_time` | yes | `HH:MM` |
| `pickup_vehicle` | yes | `Motor`, `Mobil` or `Truk` |
| `orders[].order_no` | yes | One or more orders in one request |

- The pickup time must be at least 90 minutes after now, or after the order was created,
  whichever is later.
- Vehicle guideline: `Motor` for orders up to 5 kg each; `Mobil` for several or medium parcels;
  `Truk` is required from 10 kg.
- The provider notes that in the sandbox only JNE is available for pickup.

Response (HTTP 201): `data[]` with `status` (`success` or `failed`), `order_no`, `awb`.
A pickup that failed for one order still arrives inside a 201 "Success Request Pickup" envelope,
with `status: "failed"` and an empty `awb` for that order.

Errors: 400 (pickup date before today), 401, 500.

## 8. Label order

- **Query**: `order_no` (several separated by commas) and `page`.
- The pickup must be scheduled first.

| `page` | Format |
|---|---|
| `page_1` | A4, 1 label per page |
| `page_2` | A4, 2 labels per page |
| `page_4` | A4, 4 labels per page (A6) |
| `page_5` | Thermal 10 cm × 10 cm |
| `page_6` | Thermal 10 cm × 15 cm |

Response (HTTP 200): `data.path` (for example `/storage/label-….pdf`) and `data.base_64` (the
same PDF). To download, put `/order` in front of the path:
`{base_url}/order/storage/label-….pdf`.

Errors: 500 "Generate Print Label failed" with `data` "order_no not found"; 401; 422.

## 9. History AWB

- **Query**: `shipping` (courier name) and `airway_bill`.
- **Response `data`**: `airway_bill`, `last_status`, `history[]` with `desc`, `date`
  (`YYYY-MM-DD HH:MM:SS`), `code`, `status`.
- The history can be empty until the courier has scanned the parcel.
- Errors: 400 "invalid cnote/airway bill" with `data: {}`; 422 "failed get data" with a list of
  validation errors.

## 10. Webhook

- Komerce calls the merchant's webhook URL with `PUT` and a JSON body:

```json
{ "order_no": "KOM…", "cnote": "<awb>", "status": "Dikirim" }
```

- `status` values named on the page: `Diajukan`, `Dijemput`, `Dikirim`, `Dibatalkan`, `Selesai`.
  The page ends the list with "etc.", so it is not complete.
- The merchant must answer HTTP 200. The page warns that other answers may lead to retries or to
  the webhook being deactivated.
- The page asks for an HTTPS URL.

## 11. Couriers

| Courier | Regular | Cargo | Instant | COD | Regular discount |
|---|---|---|---|---|---|
| JNE | yes | yes | no | yes | 25% |
| SAP | yes | yes | no | yes | 30% |
| IDExpress | yes | yes | no | yes | 25% |
| SiCepat | yes | yes | no | yes | 20% |
| J&T | yes | no | no | yes | 25% |
| Lion | yes | yes | no | no | 20% |
| GoSend | no | no | yes | no | none |
| SPX | yes | no | no | yes | 25% |

Payment methods towards Komerce are `COD` and `BANK TRANSFER` only.

---

## 12. The official UAT sheet

21 cases, all Shipping Delivery, each with a cURL and the expected answer.

| Area | Case | Expected |
|---|---|---|
| Destination | Search by keyword | 200, list of destinations |
| Calculate | No required fields | 422, validation message |
| Calculate | Regular parcel (weight 4) | 200, regular list |
| Calculate | Cargo parcel (weight 10) | 200, regular and cargo lists |
| Calculate | COD coverage (`cod=yes`) | 200, `is_cod` per courier |
| Store order | Order date before today | 422 "Create Order failed, date order can't be before today" |
| Store order | Valid COD order | 201, `order_id` and `order_no` |
| Store order | A required field left empty | 422, validation message |
| Store order | Several products, regular weight | 201 |
| Store order | Several products, cargo weight (5,1 kg) | 201 |
| Store order | `cod_value` / `grand_total` below the shipping cost | 400 "minimum grand_total equals shipping_cost" |
| Store order | `cod_value` different from `grand_total` | 400 "cod_value must be equal to grand_total" |
| Store order | With insurance (`BANK TRANSFER`) | 201 |
| Detail | Get order detail | 200 |
| Cancel | Cancel an order | 200 |
| Cancel | Cancel an order already sent | 422 "Failed Cancel order, order status Dikirim" |
| Pickup | Pickup date in the past | 400 "Pickup request failed, date pickup is cannot before today" |
| Pickup | Valid pickup | 201, `status: success` with an AWB |
| Label | Generate label | 200, `path`; download with the `/order` prefix |
| Tracking | Unknown AWB | 400 "invalid cnote/airway bill" |
| Tracking | Known AWB | 200, history |

Details the sheet adds to the pages:

- An order is moved to "sent" for the cancel case through the Collaborator dashboard's Simulator
  menu (paste the order number and AWB, set the delivery action to Sent).
- `order_date` is sent as `YYYY-MM-DD HH:MM:SS`.
- The detail sample shows `order_status` "Dipacking".
- The tracking sample shows `last_status` "Process", history `status` values "Pickup" and
  "Process", and `code` values such as `PU0`, `RC1`, `OP1`, `OP2`, `TP1`, `TP4`, `IP1`, `OP3`.
- The Calculate cases are sent without pin points and still answer regular and cargo rates.

`php artisan komerce:uat` is OceanMall's own readiness report. It is not this sheet, and passing it
says nothing about these 21 cases.

## 13. Where the official material disagrees

| Topic | Reading A | Reading B | OceanMall follows |
|---|---|---|---|
| Calculate `weight` unit | Parameter table: kilograms | Tips on the same page: grams | Kilograms (the UAT sheet agrees) |
| Pin points on Calculate | Parameter table: required | UAT sheet: omitted, rates still returned | Always sends both |
| `order_date` format | Page example: `YYYY-MM-DD` (type "date-time") | UAT sheet: `YYYY-MM-DD HH:MM:SS` | `YYYY-MM-DD` |
| Example totals | The Create Order cURL omits a comma after `notes` and uses 516,000 for goods of 315,555 plus shipping of 16,000 | The multi-product and insured examples on the UAT sheet also differ from the formula (89,500 vs 109,500 and 31,600 vs 316,000) | Generate valid JSON and calculate the amount from the actual lines and quote. Do not copy the example totals. |
| `grand_total` | Store Order: product + shipping + additional | Detail Order: the same minus cashback | Without subtracting cashback |
| Search path | Endpoint table: `/tariff/api/v1/destination/` | Search page cURL: `…/destination/search` | `…/destination/search` |
| Webhook method | Endpoint table and cURL: `PUT` | Tips: "incoming POST requests" | The route accepts both |
| Webhook URL registration | Webhook page: a `PUT` to `/webhook` | No such endpoint in the endpoint table | Registered in the Collaborator dashboard |
| Pickup success code | Example: 201 | Tips: 200 | Reads the envelope and each item's `status` |
| Cancel body | Body table: `order_no` only | Tips: a cancellation reason is "required" | `order_no` only |
| J&T courier name | Store Order field text: "J&T" | Calculate example and UAT sheet: `JNT` | The `shipping_name` Calculate returned |
| Couriers | 3PL table: no Ninja | UAT sheet: uses `NINJA` | Whatever Calculate returns |

## 14. Not defined by the official pages

Checked on 14 Desember 2026.

- **Webhook authentication.** No signature or secret is defined. The page only suggests validating
  the data, and signature validation "if supported". OceanMall treats the payload as a signal and
  reads the order and its tracking back through the authenticated API before changing anything.
- **The complete status vocabulary**, for the webhook, for `order_status` and for the tracking
  history. Only the five webhook values of section 10 are named.
- **Webhook redelivery**: how many retries, at what interval, and when a webhook is deactivated.
  OceanMall answers 503 when its own read-back fails, which the page warns against.
- **Looking an order up by the merchant's own reference.** Detail Order needs Komerce's `order_no`,
  so a Store Order whose answer was lost cannot be found again. OceanMall never repeats a Store
  Order that got no definite answer.
- **Rate limits or quotas** for these endpoints.
- **Idempotency** of Store Order and Pickup.

## 15. OceanMall sandbox observations (not official)

Source: `docs/production-readiness/lanes/l1/komerce-coverage.md` and its evidence folder (run of
11 Desember 2026), the curl run against the sandbox of 14 December 2026 (pickup branches, pickup
cutoff, tracking), and comments in `app/Integrations/Komerce/` where noted. Sandbox behaviour may
differ in production.

| Observation | Detail |
|---|---|
| `grand_total` check | Store Order answers 400 "grand_total not match with calculated price" unless `grand_total` equals the undiscounted lines plus `shipping_cost` (defect D-L1-003). Section 4 also adds `additional_cost`; every observed order sent 0. `KomerceDeliveryFulfillment` sends lines + `shipping_cost` + `additional_cost` (a COD order sends `cod_value`, whose lines are scaled to the same sum). |
| `item_value` | Calculate rejects `item_value` of 0 or less ("Item value is required and must be greater than 0"). Checkout sends at least 1. The client also applies that minimum to zero-valued carrier sync and fulfillment quotes. |
| `payment_method` | Store Order rejects `QRIS` ("Please fill correct payment method"). Prepaid orders are sent as `BANK TRANSFER`. |
| COD `service_fee` | A COD Store Order with `service_fee` 0 is rejected ("service fee is invalid"). OceanMall quotes again with `cod=yes` first. |
| `pickup_time` with seconds | `HH:MM:SS` made J&T return an empty AWB and Lion return `failed` (code comment in `KomerceDeliveryFulfillment`). Send `HH:MM`. |
| Pickup cutoff | Select the first configured time at least 90 minutes away. At 23:50 WIB a 00:10 pickup skips the next calendar day. On 14 December 2026 a pickup 30 minutes ahead answered 400 "Pickup request failed, pickup time at least 90 minutes before pickup"; the same order 100 minutes ahead answered 201 `success`. |
| Sandbox pickup | The official note lists only JNE for sandbox pickup, and the JNE result depends on the pickup location (`shipper_destination_id`). On 14 December 2026, JNE pickups (`JNEFlat` and `REG23` alike) from 17536, 17601 and 73555 succeeded. From 17248, 15994, 72910, 69236, 65031, 8246 and 31597 they answered HTTP 201 with item `status: "failed"` and `awb: ""`. The 11 December run (JNEFlat `failed`, J&T EZ `success` with an AWB matching the order detail) used one of the failing locations. Run sandbox JNE pickups from 17601 (the `komerce.sync.destination_id` default), 17536 or 73555. |
| Label before AWB | Print label answers 500 "awb not found" until the courier has issued an AWB. |
| Tracking | The sandbox has no tracking data for the AWBs it issues. On 14 December 2026, fresh AWBs of JNT, JNE, IDEXPRESS, LION and NINJA stayed `Dipacking` and History AWB answered 400 "invalid cnote/airway bill" for each. That held after print label answered 200, and with every courier spelling tried (`JNT`/`jnt`/`J&T`, upper and lower case). The simulator AWB of the official Postman collection, `KOMERKOM43173202505221320`, answered 200 with 10 history events with `shipping` `NINJA` or `ninja`, and 400 with any other courier. An empty `shipping` or `airway_bill` answered 422 "failed get data". Test tracking with that simulator AWB; a 400 for a fresh sandbox AWB is not a client defect. |
| `order_status` after cancel | "Batal" (the webhook page names "Dibatalkan"). |
| Response differences on 14 December 2026 | Sandbox Search also returned `province_name`. With J&T EZ the order and pickup returned 201, label POST returned a PDF, and tracking the newly issued AWB returned 400 (see Tracking). Cancellation returned 200 and the next detail was `Batal`. |
| Key without the product | Calls answer "Invalid API key" when the plan does not include Shipping Delivery (`KomerceCapabilities` reads that as not entitled). |
| Webhook from Komerce | Never received: the sandbox cannot reach a laptop. The webhook path is tested only with local replays. |
| Insurance | Store Order sends the stored rate row's `insurance_value`, defaulting to 0. The rows OceanMall stores carry 0 or no such field, and the official Calculate response has none, so 0 is what gets sent. It does not calculate mandatory premiums such as the SiCepat threshold in section 4. No insured order has been created, so the UAT case "with insurance" is not covered. |
