# Storefront and customer account re-audit (web, Inertia/Vue)

Goal: re-check the web storefront and customer account against best practice and what a standard
Indonesian online store needs, and report only what the readiness run did not already record.

- Code: `/Users/apriansyahrs/Documents/Code/oceanmall-qa`, branch `qa/production-readiness`, HEAD `8a54584`.
- Inspect only. No tracked file changed (`git status --short` shows the same 5 pre-existing untracked
  Wayfinder paths before and after).
- Known items skipped: everything in `docs/production-readiness/REPORT.md`, `defects.tsv`,
  `lane-defects.tsv` (D-L1-008 parcel statuses, D-L2-006 return window, D-L3-008 cart update on
  deleted products, D-L4-002 search phrase, D-L5-7 enumeration, legal pages 404 until a support
  contact exists, QRISLY, PPN on shipping).
- Probes: one PHPUnit file outside the repo,
  `audit2/storefront-probe/StorefrontProbeTest.php`, 7 tests, all ran green on SQLite. Output in
  `audit2/storefront-probe/run.txt`. Rerun with
  `cd /Users/apriansyahrs/Documents/Code/oceanmall-qa && php -d memory_limit=1G vendor/bin/phpunit <abs path to the probe file>`.
- PostgreSQL is not installed on this machine, so the one PostgreSQL-only claim (A-SF-06) is inferred.

## Summary

| ID | Sev | Category | Finding | Evidence | Fix owner |
|---|---|---|---|---|---|
| A-SF-01 | high | bug | Place order charges the live price, not the total the buyer saw. No confirmation | verified (probe) | code |
| A-SF-02 | medium | bug | A product deleted in cpanel breaks the cart and checkout pages for every buyer who has it | verified props, inferred render | code |
| A-SF-03 | medium | bug | Web checkout accepts no phone, `+62 ...` or `abc`, which the courier booking refuses after payment | verified (probe) | code |
| A-SF-04 | medium | missing-feature | Terms, privacy, return policy and seller identity are linked nowhere on the storefront | verified (grep) | code + owner text |
| A-SF-05 | medium | missing-feature | No notification when a transfer proof is rejected, a return is decided, or a refund is recorded | verified (grep) | code |
| A-SF-06 | low | bug | Catalog pages sort on non-unique keys and `/search` has no ORDER BY | verified data, inferred PG effect | code |
| A-SF-07 | medium | best-practice | No meta description, Open Graph, JSON-LD, canonical or sitemap. SEO fields filled but unused | verified (probe) | code |
| A-SF-08 | medium | missing-feature | Order e-mails hold one sentence and a link. No items, amount, VA, deadline or address | verified (code) | code |
| A-SF-09 | low | bug | Customer sees English errors and raw English status codes | verified (probe, grep) | code |
| A-SF-10 | low | best-practice | Last name is mandatory everywhere. Many Indonesians have one name | verified (rules) | code |
| A-SF-11 | low | best-practice | Product page shows 20 reviews, highest rating first, no paging or star filter | verified (code) | code |
| A-SF-12 | medium | needs-owner-decision | Terms promise self-cancel of a paid, unshipped order. Code only lets unpaid orders cancel | verified (code vs text) | owner |
| A-SF-13 | medium | needs-owner-decision | Terms ask for unboxing video. The return form refuses video and evidence is optional | verified (code vs text) | owner |
| A-SF-14 | medium | needs-owner-decision | No auto-complete for orders tracking cannot finish. Blocks reviews and account deletion | verified (code) | owner |
| A-SF-15 | low | needs-owner-decision | UU PDP gaps: no data copy/export, policy text out of step with code | verified (code vs text) | owner + counsel |
| A-SF-16 | low | bug | PWA service worker cannot install | verified (build artifact) | code |

Changes to A-SF-01 and A-SF-03 touch checkout totals and fulfilment. Per AGENTS.md, a model from
another family should review those diffs.

## A. Clear defects, safe to fix in code

### A-SF-01 (high, bug, verified): place order silently charges a price the buyer never saw

Evidence.
- Cart lines keep the price from the moment of add (`vendor/shopper/cart/src/CartManager.php:60-66`).
  The cart and checkout pages total those stored prices (`CalculateLines`, called from
  `app/Http/Controllers/Shop/CheckoutController.php:92`). Nothing refreshes them on view.
- Place order sends only `payment_method_id` (`CheckoutController.php:634-636`). `CreateOrder`
  then rewrites each line to the live price (`app/Actions/CreateOrder.php:598-609`) and creates
  the order. There is no comparison with the total the buyer confirmed.
- A coupon that expired between the page and the click is removed without a word
  (`CreateOrder.php:663-675`: discount 0 and limit not reached, so the code is cleared and the order
  proceeds). Traced, not probed.
- The store's own terms say the opposite: "Harga dalam Rupiah dan mengikuti yang tampil saat kamu
  membuat pesanan" (`mobile/lib/legal-content.json`, Syarat & Ketentuan section 3).

Probe `test_price_raised_after_checkout_page_is_charged_silently`:
```
PROBE checkout page subtotal=100000 total=100000
PROBE order price_amount=165000      (150.000 new price + 15.000 shipping)
```

Failure scenario. A buyer adds a product at Rp100.000. Staff end a promo and set Rp150.000. Days
later the buyer opens checkout: the page still shows Rp100.000 and "Bayar sekarang" with
Rp115.000. The order is created at Rp165.000. For COD and manual transfer there is no later step
where the buyer sees the new figure before the order exists.

The live-price refresh itself is deliberate (Fase1 test
`test_unpriced_and_external_products_cannot_enter_cart_and_create_order_refuses_unpublished_and_refreshes_price`
stops selling at a stale low price). What is missing is the confirmation.

Smallest fix.
1. Extract the refresh in `CreateOrder::validateAndRefreshCartLines` into one action and run it in
   `CartController::index` and `CheckoutController::index` too, flashing "Harga {produk} berubah
   menjadi Rp…" when a line changed. The pages then show what will be charged.
2. Web and API place order send `expected_total` (the total on screen). Inside the `CreateOrder`
   transaction, after refresh and coupon sanitising, compute the payable total and `abort(422,
   'Harga atau promo berubah. Periksa lagi total pesananmu.')` on mismatch, before anything is
   written. The API checkout goes through the same `CreateOrder` (not probed; mobile owner should check).

### A-SF-02 (medium, bug, verified props / inferred render): deleted product breaks the cart and checkout

Evidence.
- Probe `test_cart_page_with_soft_deleted_product`: after `$product->delete()` the cart page answers
  200 with the line's `purchasable` null, `subtotal=100000`, `cart_count=1`. Checkout also answers 200.
- `resources/js/pages/shop/cart.vue:45` (`'slug' in purchasable`) and `:77`
  (`'thumbnail' in purchasable`), and `resources/js/pages/shop/checkout.vue:791`
  (`purchasable.thumbnail`), dereference it without a guard.
  `node -e "'slug' in null"` throws `TypeError: Cannot use 'in' operator to search for 'slug' in null`.
- D-L3-008 fixed the PATCH/DELETE endpoints only. Its test never GETs the cart page.

Failure scenario. Staff delete a product in `/cpanel`. Every customer with it in the cart opens
`/cart`: the page component throws during render, so the line list, the "Hapus" button and
"Kosongkan" never appear. The header badge still says 1. Checkout renders the same way, and place
order answers "Some products in your cart are no longer available." The buyer cannot clean the
cart from the web.

Smallest fix. In `CartController::index` and `CheckoutController::index`, remove lines for which
`CustomerCart::unavailableReason()` is non-null when the purchasable is gone (or return them in a
separate `unavailableLines` prop with a remove button), and flash an Indonesian notice. Null-guard
`productSlug`, `lineName`, `lineThumbnail` in both pages. Regression test: GET `/cart` and
`/checkout` after deleting a product in the cart.

### A-SF-03 (medium, bug, verified): checkout accepts a phone the courier booking refuses

Evidence.
- Web checkout address: `'phone_number' => ['nullable', 'string', 'max:20']`
  (`CheckoutController.php:354`), `postal_code` any string. The API checkout requires the phone
  (`app/Http/Controllers/Api/V1/CheckoutController.php:193`), so web and app disagree.
- Komerce Delivery booking requires the receiver phone and matches
  `/^(?:0|62)[0-9]{7,14}$/` after stripping spaces, dots, dashes and brackets, but not `+`
  (`app/Integrations/Komerce/Services/KomerceDeliveryFulfillment.php:418-421, 1378-1386`).
- Checkout falls back to the first saved address of any type when no default shipping address
  exists (`CheckoutController.php:114-118`), and a billing address may have no phone
  (`AddressController.php:170`).

Probe `test_checkout_address_accepts_phone_the_courier_booking_refuses`:
```
phone="+62 812-3456-7890" postal=45153 -> 302, no errors
phone=null                postal=45153 -> 302, no errors
phone="abc"               postal=abc   -> 302, no errors
```

Failure scenario. A buyer types the common format `+62 812-3456-7890`, pays by VA, and
`shipping:fulfill-paid` throws "Order receiver phone must start with 0 or 62". The paid order is
not booked until staff edit it. The 5-digit postal code that `secondaryDestination()` matches on
(AGENTS.md) is also never checked.

Smallest fix. One shared rule used by web checkout, API checkout, web and API address books:
required for shipping, normalise `+62`/`62`/`0` and separators to `08…`, then require
`/^08[1-9][0-9]{6,11}$/`. `postal_code` `digits:5` when the country is ID. Store the normalised
value so the booking regex always passes.

### A-SF-06 (low, bug, verified data / inferred effect): catalog pagination can repeat or skip products on PostgreSQL

Evidence.
- `Product::applyCatalogSort` orders by `created_at` only for "Terbaru" and by `name` only for
  "Nama A–Z" (`app/Models/Product.php:44, 77`). Shop, category and collection pages paginate on it.
- `/search` paginates with no ORDER BY at all (`app/Http/Controllers/Shop/SearchController.php:42`).
- The QA catalog has 115 visible products and only 3 distinct `created_at` values. One second holds
  89 of them (`sqlite3 database/database.sqlite "select created_at, count(*) ..."`).
- The home page already adds `orderByDesc('id')` as a tie-breaker (`HomeController.php:30, 40`).

Failure scenario. On PostgreSQL, LIMIT/OFFSET over tied rows has no defined order, so page 2 of
"Terbaru" can show items from page 1 and never show others. Any bulk import produces such ties.

Smallest fix. Append `->orderBy("{$productsTable}.id")` in `applyCatalogSort` and give `/search`
an order (name match first, then id).

### A-SF-07 (medium, best-practice, verified): products cannot be found or shared with a preview

Evidence. Probe `test_product_page_html_head` on a product with `seo_title` and `seo_description`
set:
```
title="OceanMall" og=0 meta_description=0 ldjson=0 seo_title_in_head=0 canonical=0
sitemap status=404
```
- All 115 products have `seo_title` and `seo_description` filled. No Vue file reads them.
- `config/inertia.php:20` enables SSR, but there is no SSR entry or `bootstrap/ssr` bundle and no
  deploy step runs `inertia:start-ssr`, so the server HTML is the empty shell.
- `public/robots.txt` allows everything, including `/cart`, `/checkout`, `/account`.

Failure scenario. A buyer shares a product link on WhatsApp. The preview has no product name,
image or price. Crawlers that do not run JavaScript index every page as "OceanMall".

Smallest fix. Put title, description (from `seo_*`), `og:title`, `og:image`, `og:type=product`,
canonical and Product JSON-LD in the server-rendered head (Blade root reading `$page['props']`, or
build and run Inertia SSR). Add `/sitemap.xml` for published products and categories, and disallow
cart, checkout and account in robots.txt.

### A-SF-05 (medium, missing-feature, verified): no notice for proof rejection, return decision or refund

Evidence. The only customer notifications are `OrderNotificationType` cases awaiting_payment,
order_placed, paid, shipped, delivered, cancelled (`app/Enums/OrderNotificationType.php:9-14`).
`grep -n -i "notif\|notify\|mail"` finds nothing in `app/Actions/Cpanel/VerifyPaymentProof.php`
(reject path), `app/Actions/Cpanel/ProcessReturnRequest.php`, `app/Actions/Orders/RecordOrderRefund.php`.

Failure scenario. Finance rejects a blurry transfer proof. The buyer gets no message, the order
page shows `Status: rejected`, and the unpaid order expires. A refund recorded after a return
reaches the buyer only if they reopen the order.

Smallest fix. Add `ProofRejected`, `ReturnApproved`, `ReturnRejected`, `Refunded` types to
`OrderNotificationType` and call `NotifyOrderCustomer` from those three actions after commit, with
the reason and amount in the body.

### A-SF-08 (medium, missing-feature, verified): order e-mails carry no order content

Evidence. `app/Notifications/OrderStatusMail.php:47-57` sends a subject, "Halo,", one sentence from
`OrderNotificationType::body()` and a "Lihat pesanan" button. The awaiting-payment mail does not
include the amount, VA number or deadline. The shipped mail does not include the courier or AWB.

Failure scenario. The buyer has no e-mail record of what they bought, for how much, from whom, or
how to pay. Indonesian stores send that summary as the transaction confirmation, and it is the
buyer's copy of the electronic contract (items, price, payment, delivery, seller identity).

Smallest fix. A Markdown mail per type with the item table, totals with PPN, shipping address, and
for awaiting payment the method, VA or QRIS reference, amount and deadline. Add the AWB and courier
to shipped. Add the seller name and address from `shopper_setting` in the footer.

### A-SF-04 (medium, missing-feature, verified): legal pages and seller identity are unreachable

Evidence.
- `resources/js/layouts/storefront/store-footer.vue` has shop links, categories, payment and courier
  logos and "© OceanMall". No link to `legal.show` (Syarat & Ketentuan, Kebijakan Privasi),
  `legal.support` or `legal.account-deletion`, no seller name, address, phone or e-mail.
- `grep -rn "legal\|syarat\|privasi"` over pages, components and layouts finds only the header
  "Bantuan" link (`store-header.vue:116`).
- `resources/js/pages/auth/register.vue` has no link or consent line, although the terms say
  "Dengan memakai aplikasi ini atau mendaftar akun, kamu menyetujui syarat dan ketentuan".
- Checkout has no "Dengan membuat pesanan kamu menyetujui…" line and no link to the return policy.
- The seller identity (CV Top Selular, Jl. Tuparev No. 109F, Cirebon) exists only inside the
  unlinked terms. The invoice already prints store identity from `shopper_setting`
  (`OrderInvoiceController.php:107-115`), so the data is there.

Failure scenario. A buyer cannot find who the seller is, the return rules, or a complaint channel
before paying. PP 80/2019 asks an online seller to give its identity, terms and a complaint channel
up front (article numbers to be confirmed by counsel).

Smallest fix. Footer column "Informasi": Syarat & Ketentuan, Kebijakan Privasi, Pengembalian
(anchor to section 6), Bantuan, plus seller name, address and contact from `shopper_setting`. One
consent sentence with links under the register button and the place-order button. Owner still has
to approve the text and set the support contact (already in REPORT.md).

### A-SF-09 (low, bug, verified): English and raw codes shown to Indonesian buyers

Evidence.
- Probe `test_place_order_with_unpublished_product_message` answers
  `"Some products in your cart are no longer published. Please update your cart."`. That key, "Some
  products in your cart are no longer available. Please update your cart." (`CreateOrder.php:571-587`)
  and "Please select a delivery option first." (`CheckoutController.php:585`) are missing from
  `lang/id.json` (script over all `__('…')` keys in app/ and views).
- `resources/js/pages/account/order-show.vue:784` prints `Status: {{ proof.status }}` (pending,
  approved, rejected) and `:812` prints `({{ ret.status }})` (requested, approved, rejected,
  received, restocked, refunded).
- The cart page shows an unpublished product as a normal line (probe: `purchasable.is_visible=false`,
  no flag in `cart.vue`), so the first sign is the English 422 at place order.
- Smaller copy issues: "kadaluarsa" in `OrderNotificationType.php:31` while the reset mail uses the
  KBBI form "kedaluwarsa"; storefront "kamu" against "Anda" and "surel" in auth mails and errors;
  "Sudah direfund", "dapet promo member".

Smallest fix. Add the three keys to `lang/id.json`. Map proof and return statuses to Indonesian
labels server-side (as D-L1-008 did for parcels). Mark unpublished lines in the cart with "Tidak
tersedia" and exclude them from the subtotal. Pick one voice (kamu) for customer copy.

### A-SF-10 (low, best-practice, verified): single-name customers must invent a last name

Evidence. `last_name` is `required` in registration and profile
(`app/Concerns/ProfileValidationRules.php:22`), the address book (`AddressController.php:164`) and
checkout (`CheckoutController.php:348`). The register button stays disabled until both names are
filled (`register.vue` `canSubmit`).

Failure scenario. Many Indonesians have one name on their KTP. They type a dot or repeat the name,
and that ends up on the courier label and the invoice.

Smallest fix. Make "Nama belakang" optional in UI and rules. `users.last_name` is NOT NULL, so store
`''` and build display names with `trim()`.

### A-SF-11 (low, best-practice, verified): reviews are capped at 20, best first

Evidence. `ProductController.php:133-138` loads approved reviews `orderByDesc('rating')->latest()
->limit(20)`. No pagination, no star filter, while the breakdown counts every rating.

Failure scenario. A product with 25 five-star and 3 one-star reviews shows the 3 in the breakdown
but never shows their text.

Smallest fix. Default to newest, add paging and a star filter.

### A-SF-16 (low, bug, verified artifact): the PWA service worker cannot install

Evidence. `public/build/sw.js` calls `createHandlerBoundToURL("/")`, but its precache list holds
only assets and `manifest.webmanifest`. Workbox throws `non-precached-url` in that case (string
present in `public/build/workbox-*.js`). The app registers `/build/sw.js`, whose default scope is
`/build/`, so it could not control storefront pages anyway.

Smallest fix. Drop `navigateFallback` (the app needs the network for every page) or remove the PWA
plugin until offline support is designed.

## B. Needs a business decision by the owner

### A-SF-12 (medium, verified): terms promise a cancel the code does not offer

Terms section 6: "Selama paket belum dikirim oleh gudang, kamu juga dapat mengajukan pembatalan
langsung lewat tombol Batalkan pesanan". Code: `CancelCustomerOrder::canCancel` requires
`payment_status === Pending` (`app/Actions/Account/CancelCustomerOrder.php:27-29`), so a paid,
unpacked VA or QRIS order has no cancel button and the buyer must contact support.

Decision. Either add "Ajukan pembatalan" for paid, unshipped orders (staff approve, then the
existing refund path), which marketplaces offer, or change the terms to "pesanan yang belum dibayar".

### A-SF-13 (medium, verified): return evidence and reasons do not match the terms

Terms section 6 asks for "foto/video saat membuka paket" within 2x24 hours and excludes change of
mind. The form takes free-text reason (`OrderActionController.php:42`, `max:64`), marks evidence
optional, and accepts only `jpg,jpeg,png,webp,pdf` up to 5 MB (`:48`, `order-show.vue:829-834`).

Decision. Accept short videos (mp4/mov/webm, a size limit you choose) or tell buyers to send video
through support. Replace the free text with fixed reasons (rusak, salah kirim, tidak sesuai
deskripsi, kurang) plus a note. Decide whether evidence is required.

### A-SF-14 (medium, verified): orders that tracking cannot finish never complete

- An order becomes Completed only when tracking reports delivered
  (`app/Actions/Shipping/SyncOrderShippingFromShipments.php:118-124`), when the buyer taps "Tandai
  sudah diterima", when COD is remitted, or when staff mark it.
- Manual carriers have no tracker (`app/Shipping/ShippingCapabilities.php:563`), and on the Starter
  plan AWBs are typed by hand. No scheduled command completes old shipped orders
  (`routes/console.php` schedules only fulfil, tracking, carrier sync, expiry, cart prune).
- Reviews need a Completed order (`app/Actions/Product/CustomerPurchasedProduct.php:24`).
  Account deletion refuses while any order is not Completed, Cancelled or Archived
  (`app/Actions/Account/DeleteCustomerAccount.php:46-55`).

Failure scenario. A buyer receives a parcel sent with the store's own courier and never taps the
button. The order stays open forever, the buyer can never review, and "Hapus akun" keeps answering
"masih ada pesanan aktif". That last part also touches the UU PDP deletion right.

Decision. Pick N days after shipped (or after delivered) for an automatic "Pesanan selesai",
as Indonesian marketplaces do, and say it in the terms. Then a scheduled command implements it.

### A-SF-15 (low, verified code vs text): UU PDP and privacy text

- No self-service copy or export of personal data. The policy does not mention the right to get a
  copy, to withdraw consent, or how fast requests are answered.
- The policy says approved reviews show "nama depan dan nama belakangmu". The code shows first
  name plus last initial (`ProductController.php:188`). The code is the more private one, so fix the text.
- The list of recipients names payment providers and couriers only. The CSA module sends name,
  e-mail, phone and address (`app/Integrations/Csa/Support/CsaPayloadBuilder.php:365-412`). If the
  CSA system belongs to another legal entity or a processor, the policy should name it.

Decision. Confirm with counsel. A minimal code step is a "Unduh data saya" JSON export of profile,
addresses and orders on the security page.

## C. Standard features absent (low, list only)

Each is common on Indonesian marketplaces. None is a defect. The owner decides which matter.

- "Beli sekarang" next to "Tambah ke keranjang" (`product.vue` has only the cart button).
- Out-of-stock badge in product cards (`product-card.vue` shows no stock state, listings do not
  load stock). Stock count on the product page ("Stok: 12").
- Filters for price range and rating, sort by best-selling (`allowedSorts` has latest, name, price).
- Wishlist, "Beli lagi" on a finished order, "Hubungi penjual" from the order page.
- A "Subtotal" row in the checkout summary (it lists Pajak, Ongkir, Diskon, Total).
- `/shop?search=` matches name only while `/search?q=` also matches SKU, brand and category.

## Checked and found sound

- Double submit of place order: the second POST returns to the page with the session-expired
  message and only one order exists (probe `test_double_place_order_creates_one_order`). The
  button is disabled while processing and `CreateOrder` holds a per-cart lock.
- Payment instructions: VA and QRIS copy buttons, expiry time, per-method steps
  (`payment-instructions-panel.vue`).
- Courier ETA shown per option, coupon field on cart and checkout, PPN line on checkout and order.
- Invoice prints store legal name, address and NPWP for a PKP store.
- Account deletion removes tokens, notifications, reviews, carts, reset tokens and sessions; coupon
  redemptions keep only an HMAC of the e-mail.
- `lang="id"` on the root, labelled icon buttons and quantity stepper, `alt` on product images.
- User serialisation hides password, remember token and both 2FA secrets.
