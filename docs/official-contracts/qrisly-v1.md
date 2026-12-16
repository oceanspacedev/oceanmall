# Komerce QRISLY API V1: contract reference

> **Last verified**: 14 Desember 2026, against the live pages listed below.\
> **Production base URL**: `https://api.collaborator.komerce.id/user`\
> **Sandbox base URL**: `https://api-sandbox.collaborator.komerce.id/user`\
> **Authentication**: header `X-API-Key: <QRISLY_KEY>`

## How to read this file

- **Sections 1 to 7** hold only what the official pages state. Field names are exact. Example
  values are illustrative, not copied.
- **Section 8** lists places where the official pages disagree with each other, and which reading
  OceanMall follows.
- **Section 9** lists what the official pages do **not** define.
- **Section 10** holds OceanMall's own notes. They are not contract.

### Official source pages

All under `https://rajaongkir.com/docs/qrisly/getting-started/`:

| Page | Path |
|---|---|
| Introduction | `getting-started` |
| Authentication | `authentication` |
| Flow Overview | `flow-overview-page` |
| Pricing | `pricing` |
| Available Endpoints | `available-endpoints` |
| Webhook | `webhook` |
| Mobile App Listener (Download) | `mobile-application` |
| Error Handling | `error-handling` |

Also used: the Register page (https://rajaongkir.com/docs/introduction/register).

The short URL `https://rajaongkir.com/docs/qrisly` answers 404.

---

## 1. Environments and authentication

- Every request carries the header `X-API-Key: <key>`, over HTTPS.
- The key is generated in the Collaborator dashboard: Developer menu → API Settings.
- The Register page says Payment and QRIS start in Sandbox mode, and that Live mode needs a
  document request.
- Requests are limited by subscription tier. Responses carry `X-RateLimit-Limit`,
  `X-RateLimit-Remaining` and `X-RateLimit-Reset`. On a 429 the Error Handling page points to the
  `Retry-After` header. No numbers are given.

| Name | Method | Path |
|---|---|---|
| Upload QRIS | `POST` | `/api/v1/qrisly/upload-qris` |
| Generate QRIS | `POST` | `/api/v1/qrisly/generate-qris` |
| Check Payment Status | `GET` | `/api/v1/qrisly/payment-status/{history_id}` |
| Webhook | `POST` | The merchant's own webhook URL (QRISLY calls it) |

## 2. Upload QRIS

Done once: the merchant's QRIS image is uploaded and its `qris_id` is used for every later
payment. Body, `multipart/form-data`:

| Field | Required | Type | Rule |
|---|---|---|---|
| `name` | yes | string | Name for this QRIS, at most 100 characters |
| `qris_image` | yes | file | PNG or JPG, at most 5 MB. Validated on upload |

Response (HTTP 200):

```json
{
  "success": true,
  "message": "QRIS successfully uploaded and validated",
  "data": {
    "qris_id": "<id>",
    "provider": "DANA",
    "name": "<name>",
    "merchant_name": "<merchant name>",
    "created_at": "2026-12-14 10:00:00"
  }
}
```

Errors (HTTP 400, body `{ "message", "code", "status": "error" }`): a wrong file type, or
"file size must be less than 5MB".

## 3. Generate QRIS

Body, `application/json`:

| Field | Required | Type | Rule |
|---|---|---|---|
| `qris_id` | yes | number | The id from Upload QRIS |
| `amount` | yes | number | Rupiah, at least 1000 |
| `output_type` | yes | string | `string` or `image` |
| `unique_amount` | yes | boolean | Adds a unique identifier to the amount. Default `true` |

Response (HTTP 200): `success`, `message`, and `data` with `history_id`, `qris_string`,
`original_amount`, `final_amount`, `payment_status` (`unpaid`), `expiry_time`.

- Keep `history_id`: the status call takes it. The Flow Overview says to save it for tracking.
- **Unique amount.** With `unique_amount: true` the amount to pay is raised by a small unique
  number, so that two payments of the same amount can be told apart. The page's example turns
  10.000 into 10.001, then 10.002, then 10.003 for later requests of the same amount.
- The QRIS expires 15 minutes after it is generated, by default.
- Each generation costs IDR 100, charged at once.

Errors:

- HTTP 400 `{ "message": "amount must be between 1000 and 100000000", "code": 400, "status": "error" }`.
- Unknown QRIS: `{ "success": false, "message": "QRIS not found", "error_code": "QRIS_NOT_FOUND", "details": { "suggestion": … } }`.

## 4. Check payment status

`history_id` (integer) goes in the path.

```json
{
  "meta": { "message": "QRIS payment status successfully retrieved", "code": 200, "status": "success" },
  "data": {
    "history_id": 2720,
    "payment_status": "unpaid",
    "amount": 1003,
    "name": "<QRIS name>",
    "paid_at": null,
    "created_at": "2026-12-14T10:00:00+07:00",
    "updated_at": "2026-12-14T10:00:00+07:00"
  }
}
```

| `payment_status` | Meaning |
|---|---|
| `unpaid` | Generated, waiting for payment |
| `paid` | Payment received |
| `expired` | Expired; a new QRIS has to be generated |
| `cancelled` | Cancelled by the user |

- Unknown id: HTTP 404, `meta.message` "Payment history not found", `data: null`.
- The page recommends this call as the fallback when no webhook arrives. Calling it is free and
  can be repeated.
- A record is kept for 90 days after the transaction.

## 5. Webhook

- Registered in the dashboard: Webhook → QRISLY → Outbound Webhook. The page says the "APK
  Webhook configuration" must have been added first (see section 6).
- QRISLY sends a `POST` when a payment status changes.

Event `payment.success`:

```json
{
  "event": "payment.success",
  "timestamp": "2026-12-14T03:05:00Z",
  "data": {
    "qris_history_id": "<history id>",
    "qris_id": "<qris id>",
    "amount": 100001,
    "original_amount": 100000,
    "status": "paid",
    "paid_at": "2026-12-14T03:05:00Z",
    "payment_method": "Bank Transfer",
    "payment_provider": "Bank BCA",
    "created_at": "2026-12-14T03:00:00Z"
  }
}
```

Event `payment.expired`: the same envelope with `data` holding `qris_history_id`, `qris_id`,
`amount`, `status` (`expired`), `created_at`, `expired_at`.

- The merchant answers HTTP 200 with a JSON body of the form
  `{ "success": true, "message": "Webhook received and processed" }` in the example. The page does not specify whether the message is compared literally.
- When the merchant fails to process a webhook, QRISLY retries three times: after 1 minute,
  5 minutes and 15 minutes.

## 6. The listener app

Several pages refer to an Android app, the "QRISLY Payment Listener", where they describe how a
payment is noticed:

- Mobile App Listener page: the app shows payment notifications on the phone, is installed from an
  APK (Android only), needs notification, internet and battery permissions, and is given a webhook
  URL and a "webhook secret key" in its settings. The page presents it as a local webhook
  receiver for testing without a backend.
- Available Endpoints page: the listener reads the paid amount to confirm a transaction, which is
  why `unique_amount` exists.
- Webhook page: the "APK Webhook configuration" has to be added before the outbound webhook.
- Error Handling page, best practices: set up webhooks and install the listener application.

## 7. Pricing and error codes

| Item | Cost |
|---|---|
| API access | Free |
| Each QRIS generation | IDR 100, deducted from the wallet balance |
| Failed transactions | Free |
| Webhook notifications | Free |
| QRIS management | Free |

HTTP codes named on the Error Handling page: 200, 201, 400, 401, 403, 404, 429, 500, 503.

| Error code | Meaning |
|---|---|
| `INVALID_API_KEY` | The key is invalid or expired |
| `RATE_LIMIT_EXCEEDED` | Too many requests |
| `INVALID_QRIS_FORMAT` | The QRIS data is not valid |
| `QRIS_NOT_FOUND` | The QRIS id does not exist |
| `PAYMENT_EXPIRED` | The payment window has passed |
| `VALIDATION_ERROR` | Invalid request parameters |

---

## 8. Where the official pages disagree

| Topic | Reading A | Reading B | OceanMall follows |
|---|---|---|---|
| Type of `qris_id` | Upload response, Flow Overview and webhook example: a UUID string | Generate parameter table: number; examples `123` and `18` | Sends a number when the configured id is numeric, otherwise the string |
| Type of the history id | Generate and Status: integer `history_id` | Webhook example: a UUID string in `qris_history_id` | Treats it as an opaque string |
| Webhook payload | Webhook page: `event`, `timestamp`, `data{ qris_history_id, status, … }` | Flow Overview: flat `{ qris_history_id, transaction_id, payment_status, amount, paid_amount, paid_at, expired_at }` | Reads both shapes |
| Response envelope | Upload and Generate: `{ success, message, data }` | Status: `{ meta, data }`. Validation errors: `{ message, code, status }` | Checks `success`, `meta.status` and `meta.code`, and treats every HTTP error status as a failure |
| `unique_amount` | Parameter table: required | Same row: "default: true"; the Authentication page's example omits it | Always sends it |
| Timestamps | Generate `expiry_time` and Upload `created_at`: `YYYY-MM-DD HH:MM:SS`, no time zone | Status: ISO 8601 with `+07:00`. Webhook page: ISO 8601 with `Z` | Stores `expiry_time` as received |
| Number of endpoints | Introduction: "4 main endpoints" | Available Endpoints: three | The three |
| Expiry | Generate: 15 minutes by default | Webhook `payment.expired` example: `expired_at` more than a day after `created_at` | The `expiry_time` returned |

## 9. Not defined by the official pages

Checked on 14 Desember 2026.

- **Webhook authentication.** The Webhook page defines no signature and no secret header. The
  listener app's settings ask for a "webhook secret key"; no page says how it is used.
- **A merchant reference.** Generate QRIS takes no order id. A payment can be matched to an order
  only through `history_id`. The Flow Overview payload has a `transaction_id` that no page explains.
- **A cancel endpoint.** `cancelled` is a status; no endpoint cancels a payment. OceanMall
  therefore never opens a second charge next to a QR that can still be paid. "Pay again"
  (retry) is refused while a QR reads `unpaid`. It is also refused while a QR's status cannot
  be read (401, 403, 5xx, timeout, or `KOMERCE_QRISLY_API_KEY` removed). A new charge, from
  QRISLY or from the Payment API, opens only when every earlier charge of the order reads
  `expired`, `failed` or `cancelled` at the product that issued it (`payment-api-v1.md`
  section 9).
- **A way to set the expiry.** Generate QRIS has no expiry parameter.
- **The time zone of `expiry_time`.** The value carries none.
- **How large the unique number can get.** The examples add 1, 2 and 3. OceanMall permits a positive increment of up to 999 for unique amounts. It requires an exact match to the generated amount when stored. For legacy attempts without that amount the allowed range is the order total through total + 999.
- **What `output_type: "image"` returns.** Only the `string` response is shown.
- **How a sandbox payment is completed.**
- **Rate-limit numbers.**

## 10. OceanMall notes (not official)

| Topic | Detail |
|---|---|
| Not exercised | QRISLY is optional: it sells only with `KOMERCE_QRISLY_API_KEY` and `KOMERCE_QRISLY_QRIS_ID` set. The sandbox run of 11 Desember 2026 had no QRIS id, so QRIS went through the Payment API (`docs/production-readiness/lanes/l1/komerce-coverage.md`). No QRISLY call of OceanMall has been checked against the live service in that run. |
| Generate | `KomerceDriver::createViaQrisly()` sends `output_type: "string"` and `unique_amount` from `KOMERCE_QRISLY_UNIQUE_AMOUNT` (default true). It refuses amounts below Rp 1.000. Its cap is Rp 9.999.001 with unique amounts on and Rp 10.000.000 with them off. Above the first cap the driver may route to Payment API QRIS if available and eligible. The official QRISLY error text mentions 100.000.000. |
| QR id cleared, key kept | `KOMERCE_QRISLY_QRIS_ID` is needed only to generate QRs. With it cleared and `KOMERCE_QRISLY_API_KEY` still set, no new QRISLY QR is made (QRIS goes through the Payment API when configured). The QRs already issued are still served: the webhook, the status check, cancellation, `orders:expire-unpaid` and "pay again" read them through Check payment status (`Komerce::qrislyStatusConfigured()`). Removing the key as well leaves those QRs unreadable. Their callbacks are acknowledged with `status: disabled`, "pay again" is refused, and a cancel is local. The expiry run cancels them locally 24 hours after their stored expiry. |
| Webhook | `KomerceQrislyWebhookController` answers 200 `{ "success": true, "message": "Webhook received and processed" }`. It treats the payload as a signal: on a paid event it reads the status back through the API before the order changes. When that read-back fails it answers 503, which relies on the retries of section 5. |
| Fields read | The history id is read from `data.history_id`, `history_id`, `data.qris_history_id` or `qris_history_id`; the status from `data.status`, `data.payment_status` or `payment_status`. From the status call OceanMall reads `payment_status` and the paid amount from `data.amount`. If that field is absent, legacy aliases are accepted. `original_amount` alone cannot confirm payment. |
| Reconciliation | The event ID must match the stored reference exactly. Parsing both field names does not map a UUID to a numeric ID. With no matching transaction or order the app acknowledges without a status lookup. |
| Sandbox, 14 December 2026 | Status for the synthetic ID 0 returned HTTP 404 with `data: null`. No merchant QRIS ID was available for a positive test. |
| Listener app | Nothing in this repository installs or checks the listener app of section 6. |
