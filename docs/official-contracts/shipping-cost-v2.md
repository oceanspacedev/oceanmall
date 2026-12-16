# RajaOngkir Shipping Cost API V2: contract reference

> **Last verified**: 14 Desember 2026, against the live pages listed below.\
> **Base URL**: `https://rajaongkir.komerce.id/api/v1/` (live; this product has no sandbox)\
> **Authentication**: header `key: <SHIPPING_COST_KEY>`

## How to read this file

- **Sections 1 to 8** hold only what the official pages state. Field names are exact. Example
  values are illustrative, not copied.
- **Section 9** lists places where the official pages disagree with each other, and which reading
  OceanMall follows.
- **Section 10** lists what the official pages do **not** define.
- **Section 11** holds OceanMall's own notes and observations. They are evidence, not contract.

### Official source pages

All under `https://rajaongkir.com/docs/shipping-cost/`:

| Page | Path |
|---|---|
| Introduction | `getting_started/about` |
| EndPoint | `getting_started/endpoint` |
| Authorization | `getting_started/apikey` |
| 3 PL Availability | `getting_started/courier_availability` |
| Postman Collection | `getting_started/postman_collection` |
| Step-by-Step Method: About | `endpoint-rajaongkir-for-form-base-calculate-cost/about` |
| Search Province | `endpoint-rajaongkir-for-form-base-calculate-cost/search_province` |
| Search City | `endpoint-rajaongkir-for-form-base-calculate-cost/search_city` |
| Search District | `endpoint-rajaongkir-for-form-base-calculate-cost/search_district` |
| Search Subdistrict | `endpoint-rajaongkir-for-form-base-calculate-cost/search_subdistrict` |
| District Calculate Cost | `endpoint-rajaongkir-for-form-base-calculate-cost/calculate-cost` |
| Direct Search Method: About | `endpoint-rajaongkir-for-search-base/about` |
| Search Domestics Destination | `endpoint-rajaongkir-for-search-base/search-destination-rajaongkir` |
| Search International Destination | `endpoint-rajaongkir-for-search-base/search-international-destination` |
| Calculate Domestic Cost | `endpoint-rajaongkir-for-search-base/calculate-domestic-cost` |
| Calculate International Cost | `endpoint-rajaongkir-for-search-base/calculate-international-cost` |
| Tracking AWB | `tracking` |

Also used: the docs home page (https://rajaongkir.com/docs) and the Register page
(https://rajaongkir.com/docs/introduction/register).

The short URL `https://rajaongkir.com/docs/shipping-cost` answers 404. So does the address this
file named as its source before (`https://rajaongkir.komerce.id/docs/shipping-cost`).

---

## 1. Environment, authentication and endpoints

- There is one environment and it is live. The docs home page says the Sandbox/Live switch of the
  Collaborator dashboard does not affect Shipping Cost.
- The Register page says a new account starts on the Starter plan and can use Shipping Cost at
  once, with no document request.
- The key comes from the Collaborator dashboard: Developer → Settings → Api Key → Shipping Cost.
  Keys of other products must not be used.
- Every request carries the header `key: <key>`. The Authorization page says a request without it
  is rejected with 401.
- The Introduction says rate limits depend on the subscription tier. It gives no numbers.
- Every response uses the envelope `{ "meta": { "message", "code", "status" }, "data": … }`.

Two ways lead to a location id:

- **Direct Search**: one keyword search returns ids at sub-district level (sections 2 to 5).
- **Step-by-Step**: province → city → district → sub-district (section 7).

| Name | Method | Path |
|---|---|---|
| Search Domestic Destination | `GET` | `destination/domestic-destination` |
| Search International Destination | `GET` | `destination/international-destination` |
| Calculate Domestic | `POST` | `calculate/domestic-cost` |
| Calculate International | `POST` | `calculate/international-cost` |
| Tracking AWB | `POST` | `track/waybill` |
| Search Province | `GET` | `destination/province` |
| Search City | `GET` | `destination/city/{province_id}` |
| Search District | `GET` | `destination/district/{city_id}` |
| Search Subdistrict | `GET` | `destination/sub-district/{district_id}` |
| District Calculate Cost | `POST` | `calculate/district/domestic-cost` |

The first five rows are the EndPoint page's table. The last five come from the Step-by-Step pages.

## 2. Search domestic destination

| Query parameter | Required | Type | Meaning |
|---|---|---|---|
| `search` | yes | string | City, sub-district, village or postal code |
| `limit` | no | int | Maximum number of rows |
| `offset` | no | int | Rows to skip, for paging |

Response `data[]`: `id` (the id Calculate takes), `label`, `province_name`, `city_name`,
`district_name`, `subdistrict_name`, `zip_code`.

```json
{
  "meta": { "message": "Success Get Domestic Destinations", "code": 200, "status": "success" },
  "data": [
    { "id": 1234, "label": "…", "province_name": "…", "city_name": "…",
      "district_name": "…", "subdistrict_name": "…", "zip_code": "…" }
  ]
}
```

Errors: 404 "Domestic Destinations Data not found" with `data: null`; 422 when a required
parameter is missing; 500.

## 3. Calculate domestic cost

Body, `application/x-www-form-urlencoded`:

| Field | Required | Type | Meaning |
|---|---|---|---|
| `origin` | yes | int | Id from Search Domestic Destination |
| `destination` | yes | int | Id from Search Domestic Destination |
| `weight` | yes | int | Grams, above zero |
| `courier` | yes | string | Courier code from the courier list (section 8), e.g. `jne` |
| `price` | no | see section 9 | `lowest` or `highest` |

Response `data[]`: `name`, `code`, `service`, `description`, `cost`, `etd`. Success message
"Success Calculate Domestic Shipping cost".

| Code | Meaning |
|---|---|
| 400 | "Calculate Domestic Shipping Cost not found": the courier has no rate for the request. The page calls this unavoidable |
| 400 | A required parameter is missing |
| 422 | Invalid courier code |

## 4. Search international destination

| Query parameter | Required | Type | Meaning |
|---|---|---|---|
| `search` | yes | string | Country name only |
| `limit` | no | int | Maximum number of rows |
| `offset` | no | int | Rows to skip, for paging |

Response `data[]`: `country_id`, `country_name`. Success message "Success Get International
Destination".

Errors: 404 "International Destinations Data not found" with `data: null`; 422 when a required
parameter is missing; 500.

## 5. Calculate international cost

Body, `application/x-www-form-urlencoded`: `origin` (required), `destination` (required),
`weight` (required, grams, above zero), `courier` (required), `price` (optional, `lowest` or
`highest`).

Response `data[]`: `name`, `code`, `service`, `description`, `currency`, `cost`, `etd`,
`currency_updated_at`, `currency_value`. Success message "Success Calculate International Shipping
Cost".

| Code | Meaning |
|---|---|
| 400 | "Calculate International Shipping Cost not found": the courier has no rate for the request |
| 400 | A required parameter is missing |
| 422 | Invalid courier code |

The page notes that not every courier ships abroad (section 8).

## 6. Tracking AWB

`POST track/waybill`. The official cURL puts the parameters in the query string:
`track/waybill?awb=…&courier=…`.

| Parameter | Required | Type | Meaning |
|---|---|---|---|
| `awb` | yes | string | Airway bill number |
| `courier` | yes | string | Courier |
| `last_phone_number` | marked required | int | Last 5 digits of the recipient's phone number. The page says certain couriers, including JNE, need it |

Response `data`:

| Part | Fields |
|---|---|
| `delivered` | Boolean: the parcel has been delivered |
| `summary` | `courier_code`, `courier_name`, `waybill_number`, `service_code`, `waybill_date`, `shipper_name`, `receiver_name`, `origin`, `destination`, `status` |
| `details` | `waybill_number`, `waybill_date`, `waybill_time`, `weight`, `origin`, `destination`, `shipper_name`, `shipper_address1`, `shipper_address2`, `shipper_address3`, `shipper_city`, `receiver_name`, `receiver_address1`, `receiver_address2`, `receiver_address3`, `receiver_city` |
| `delivery_status` | `status` (the page's example value is `DELIVERED`), `pod_receiver`, `pod_date`, `pod_time` |
| `manifest[]` | `manifest_code`, `manifest_description`, `manifest_date`, `manifest_time`, `city_name` |

Status codes: 400 when a parameter is missing; 404 "Checking AWB not found". The tips add that an
unauthorized or expired key answers 401.

The page also says: a new AWB can take a few minutes before it can be tracked, couriers can be
late with updates (retry with a delay), and not every courier supports tracking (section 8).

## 7. Step-by-Step method

| Call | Response `data[]` | Success message |
|---|---|---|
| `GET destination/province` | `id`, `name` | "Success Get Province" |
| `GET destination/city/{province_id}` | `id`, `name`, `zip_code` | see section 9 |
| `GET destination/district/{city_id}` | `id`, `name`, `zip_code` | "Success Get District By City ID" |
| `GET destination/sub-district/{district_id}` | `id`, `name`, `zip_code` | "Success Get Sub District By District ID" |

`POST calculate/district/domestic-cost` takes the form fields of section 3 with district ids as
`origin` and `destination`. Its example sends several courier codes joined by colons
(`jne:sicepat:…`) and `price=lowest`. The response rows are those of section 3; `etd` can be an
empty string.

On these pages an invalid key answers HTTP 400 with message "Invalid Api key, key not found",
status "failed" and `data: null`.

The About page says the cost can be calculated by district id (fewer calls, less precise) or by
sub-district id (more precise).

## 8. Couriers

The 3 PL Availability page lists twelve couriers:

| Courier | Code | Domestic cost | International cost | AWB tracking |
|---|---|---|---|---|
| JNE | `jne` | yes | yes | yes |
| SiCepat | `sicepat` | yes | no | no |
| IDExpress | `ide` | yes | no | no |
| SAP Express | `sap` | yes | no | yes |
| J&T Express | `jnt` | yes | no | yes |
| TIKI | `tiki` | yes | yes | yes |
| Wahana Express | `wahana` | yes | no | yes |
| POS Indonesia | `pos` | yes | yes | yes |
| Sentral Cargo | `sentral` | yes | no | no |
| Lion Parcel | `lion` | yes | no | yes |
| Royal Express Asia | `rex` | yes | no | no |
| SPX | `spx` | yes | no | yes |

- The page warns that an answer can hold only part of what was asked, when the data is not
  available.
- The Authorization page says a `GET` on the base URL with the key returns the list of available
  couriers.

---

## 9. Where the official pages disagree

| Topic | Reading A | Reading B | OceanMall follows |
|---|---|---|---|
| Auth header | Authorization page and every parameter table: `key` | Tips on Calculate Domestic Cost: `Authorization: Bearer YOUR_API_KEY` | `key` |
| Method of the two searches | EndPoint table and cURL: `GET` | "How it Works" on both search pages: "POST request" | `GET` |
| Type of `price` | Parameter table: boolean | Same row, and the cURL: `lowest` or `highest` | Sends `lowest` or `highest`; no caller sets it today |
| `origin` of Calculate International | Parameter table: an id from Search International Destinations | Tips: an origin id from Search Destination, and a country for the destination | A domestic id as `origin`, a `country_id` as `destination` |
| Where the tracking parameters go | cURL: query string | Table heading: body, `x-www-form-urlencode` | Sends them in both places |
| `last_phone_number` | Marked required | Description: needed by certain couriers, including JNE | Sends it when the receiver's phone is known |
| Sandbox | Docs home page and EndPoint page: live only | Authorization best practices: "use sandbox for testing", "test key" | Live only |
| Answer to an invalid key | Authorization page: 401 | Step-by-Step examples: 400 "Invalid Api key, key not found" | Both are read as "this key has no access" |
| Courier list | 3 PL table: twelve couriers | District Calculate Cost cURL: sixteen codes, among them `anteraja`, `ncs`, `rpx`, `star` and `dse`, which the table does not have. The docs home page says "20+" | See section 11 |
| Search City example | The page documents `destination/city/{province_id}` | Its 200 example is the District page's (message "Success Get District By City ID", district rows) | Not used |

## 10. Not defined by the official pages

Checked on 14 Desember 2026.

- **Quota and rate-limit numbers.** The pages only say limits depend on the subscription tier.
- **Several couriers in one Calculate Domestic request.** That page describes one courier. Only the
  District Calculate Cost example joins codes with colons. OceanMall joins codes with colons on
  `calculate/domestic-cost`.
- **A calculate endpoint for sub-district ids of the Step-by-Step method.** The About page promises
  calculation by district or sub-district id; only the district endpoint is documented.
- **Status vocabularies.** No list exists for `summary.status`, `delivery_status.status` or
  `manifest_code`.
- **Which couriers need `last_phone_number`**, beyond the mention of JNE.
- **Dimensions.** The overview mentions package dimensions; no dimension parameter is documented.
- **A maximum for `limit`.**

## 11. OceanMall notes (not official)

| Topic | Detail |
|---|---|
| Endpoints in use | `ShippingCostClient` calls `destination/domestic-destination`, `calculate/domestic-cost` and `track/waybill`. It also implements `destination/province`, `destination/international-destination` and `calculate/international-cost`, which nothing calls today. The other Step-by-Step endpoints are not implemented. |
| Courier codes the API accepts | The API's own validation message listed seventeen codes on 13 Oktober 2026: `jne`, `sicepat`, `ide`, `sap`, `jnt`, `ninja`, `tiki`, `lion`, `anteraja`, `pos`, `ncs`, `rex`, `rpx`, `sentral`, `star`, `wahana`, `spx` (comment in `RajaOngkirCouriers`). The official table has twelve. |
| Several couriers at once | `shipping:sync-carriers` sent all seventeen codes in one `calculate/domestic-cost` request and synced 17 catalog entries. Twelve had Cost services, six were enabled using Delivery (`docs/production-readiness/lanes/l1/evidence/L1-003-sync-carriers.txt`, 11 Desember 2026). |
| Live sample, 14 December 2026 | The same 17 codes returned services from 11 couriers for 17248 → 17601, 1,000 g. A JNE quote to Singapore (`country_id=152`) used IDR and omitted both currency conversion fields. A fabricated JNE AWB returned 404 with `Invalid Awb`. Check the status and fields, not the exact wording. |
| Daily quota | `config/komerce.php` holds 100 requests a day for Starter and 20.000 for Pro as the plans' published quotas. These numbers are not on the docs pages. `KomerceCapabilities` counts requests per day and reads a 429 or a "limit" message as quota exhausted. |
| `limit` | `ShippingCostClient` sends a `limit` between 1 and 99. |
| Tracking coverage | The official table says SiCepat, IDExpress, Sentral Cargo and Royal Express Asia cannot be tracked here. `RajaOngkirDriver` does not consult that table before it calls `track/waybill`. |
