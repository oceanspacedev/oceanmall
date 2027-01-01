# AGENTS.md

## T3 Code coordination

When t3-pstack is available, the main thread owns the user's request through verification. Infer acceptance criteria from the request and use the installed model sheet for delegated roles. Choose the workflow directly without requiring the user to name a skill or assign agents.

- Handle small, obvious edits directly. For substantive implementation, delegate to the configured feature or bug-fix worker. Run independent investigations concurrently when their results can change the implementation. Give concurrent writers separate worktrees.
- For changes to checkout totals, payment state, stock allocation, account access, or provider switching, request independent review of the actual diff by a model family other than the implementer's. Use the configured interrogate panel when the change spans multiple such areas. Give reviewers the acceptance criteria and ask for concrete failure cases.
- Integrate accepted fixes, rerun the relevant checks through the affected entry points, and resolve recoverable failures. If a required provider is unavailable, identify the missing check and continue independent work.
- Return one report covering the resulting behavior, verification evidence, contributing agents, and any unresolved decision. Ask the user only when a material product choice, missing access, or an irreversible action requires their input.

## Cursor Cloud specific instructions

OceanMall is a single Laravel 13 + Shopper e-commerce app (no monorepo). Two surfaces of the
same app: the Inertia/Vue 3 storefront + customer account, and the Shopper (Filament/Livewire)
admin panel at `/cpanel`. Standard commands live in `README.md`, `composer.json` (`scripts`),
and `package.json` (`scripts`) — use those; only the non-obvious notes below are documented here.

### Runtime / stack facts
- **PHP 8.4 is required** (not just 8.3). The committed `composer.lock` pins
  `roave/better-reflection`, which requires `~8.4`, so `composer install` fails platform checks
  on PHP 8.3. PHP 8.4 satisfies the app's `^8.3` constraint.
- DB is SQLite (`database/database.sqlite`); sessions/cache/queue are database-backed. No external
  datastore is needed for local dev.
- The dev env (`.env`, migrated `database/database.sqlite`, `vendor/`, `node_modules/`,
  `public/build`) is created during setup and persists in the VM snapshot; it is gitignored, so it
  is NOT recreated by pulling the repo. If a truly fresh env is ever needed, replay `README.md`
  setup: `cp .env.example .env`, `php artisan key:generate`, `touch database/database.sqlite`,
  `php artisan migrate`.

### Running the app
- `composer run dev` runs `php artisan serve` (:8000), `queue:listen`, `pail`, and `npm run dev`
  (Vite HMR, :5173) together. App: `http://localhost:8000` · Admin: `http://localhost:8000/cpanel`.
- Admin login created during setup: `admin@oceanmall.test` / `password123` (role `administrator`).
  **That password is seeded on a local development host only** (`App\Support\DemoAccounts::allowedHere()`:
  outside production AND `APP_URL` on localhost, a loopback address, `*.localhost` or `*.test`). A shared
  host (staging runs with `APP_ENV=local`) gets its admin from `ADMIN_EMAIL` / `ADMIN_PASSWORD` like
  production, `TestCustomerSeeder` creates nothing there, and `php artisan accounts:demo-passwords
  [--rotate]` reports / replaces the documented password on a host seeded earlier (the two demo addresses
  and every staff account; rotating also removes the account's second factor, ends its sessions and
  deletes its tokens). The check reads `APP_URL`, not who can reach the host: a shared host must set it.
  Never give an account a fixed password outside that check; tests that seed pin `app.url`
  (`DevelopmentSeedTest`, `SharedHostSeedTest`, `DemoAccountPasswordsTest`).
  The admin dashboard is `/cpanel/dashboard`. Roles/permissions and base domain data were seeded
  via `Shopper\Database\Seeders\AuthTableSeeder` and `Shopper\Core\Database\Seeders\ShopperSeeder`.

### Non-obvious gotchas
- **Case-sensitivity (repo was developed on macOS; Linux is case-sensitive).**
  - The Vite build imports must match on-disk file casing exactly. A fix was needed for
    `resources/js/components/shop/announcement-bar.vue` (imported `./Container.vue`; file is
    `container.vue`). Watch for similar casing mismatches when the build says "Module not found".
  - Laravel Wayfinder regenerates `Index.ts` (PascalCase) alongside the committed `index.ts`
    (lowercase) under `resources/js/actions/**` and `resources/js/routes/**` on Linux. These are
    generated build artifacts — do NOT commit the regenerated case-variant duplicates (or the
    `package-lock.json` churn) that appear after `npm install` / `npm run build`.
- **Do NOT run `php artisan shopper:link` when serving via `php artisan serve`.** It creates a real
  `public/cpanel` symlink that shadows the `/cpanel` admin route (PHP's built-in server serves the
  physical directory, so `/cpanel` 404s). The repo intentionally ships a dangling `public/cpanel`
  symlink so `/cpanel` routes to the panel; leave it dangling. The only side effect is that a few
  cosmetic `/cpanel/images/*` favicons 404.
- **Tests need built assets.** Feature tests render Inertia views and fail with "Vite manifest not
  found" unless `npm run build` has been run (or the Vite dev server is up). Run `npm run build`
  before `composer test`.
- **Production is PostgreSQL; MySQL (InnoDB) is supported as well; local dev and the default test run
  are SQLite.** MySQL was run in full on 9.6 only; the CI job `web-mysql` targets 8.4. CI has a job for
  each of the three (`web`, `web-pgsql`, `web-mysql`), so write portable SQL: never query a JSON
  path on a TEXT column (`notifications.data` is TEXT: filter in PHP, see
  `NotifyOrderCustomer::alreadySent()`), never use a select alias in HAVING (`havingRaw` with the
  aggregate), use `lower(col) like ?` for case-insensitive search, and constrain uuid route parameters
  (`whereUuid`). The pgsql and mysql connections set the session time zone to the app's (`DB_TIMEZONE`).
- **MySQL (InnoDB) rules; MariaDB shares the code paths but is untested.**
  - `config/database.php` pins `isolation_level` to READ COMMITTED (not an env setting). The locks read a
    row again once its lock was waited for (`CartOwner::writeOnce()`: find, hold, refresh) and need the
    committed row; at InnoDB's default REPEATABLE READ that read comes from the snapshot taken before the
    wait and a cart ordered meanwhile reads as open (`MysqlIsolationLevelTest`).
  - MySQL has no transaction-scoped advisory lock and no `FOR NO KEY UPDATE`. `CartLock::holdOwnerKey()`
    and `holdCustomer()` lock a row of `cart_owner_locks` `FOR UPDATE` instead (`CartLock::holdRow()`:
    the customer id modulo `OWNER_LOCK_ROWS`, or that many rows further on the owner key's CRC-32 modulo
    it, like PostgreSQL's `hashtext`; two owners sharing a row only wait for each other), and
    `holdCustomer()` then READS the users row without a lock (a customer deleted while it waited is
    gone by then: `DeleteCustomerAccount` holds the same row). **Never hold a lock on the users row,
    exclusive or shared, in a transaction that then waits for a cart on MySQL.** InnoDB checks a foreign
    key with a shared lock on the parent row, so an order that holds its cart and writes a row for the
    customer deadlocked (1213) with a cart write holding users `FOR UPDATE`; with users held shared the
    same circle closed through any account update queued in between (cart write waits for the cart,
    the update for the shared lock, the order's foreign key behind the update;
    `test_an_account_update_passes_while_a_cart_write_waits_for_the_order`). What MySQL therefore does
    not wait for, unlike PostgreSQL: an update of the account during a cart transaction, and a customer
    deletion that does not go through `CartLock::holdCustomer()` (there is none).
    **The rows are inserted by the migration (131,072) and only ever locked:** a transaction that
    inserts its lock row and rolls back leaves the transactions waiting for that row in a deadlock
    (1213), which is why the rows are not created on demand, per owner. A missing row is inserted all
    the same (never leave an owner unlocked); never empty the table, and a `schema:dump` would have to
    carry its rows. Raise `OWNER_LOCK_ROWS` only with a migration that inserts the rows added.
    `GET_LOCK()` is not used: it outlives the transaction (and leaks in an Octane worker) and InnoDB's
    deadlock detection does not see it (`OwnerLockRowsTest`, MySQL only).
  - **The same foreign-key lock makes "insert a child, then update its parent" a deadlock on MySQL**
    when two transactions do it for one parent (each holds the parent shared, each waits for the other;
    PostgreSQL's KEY SHARE does not block a plain update). Lock the parent `FOR UPDATE` first, as the
    order, payment and stock paths do; the review reports did not (`ReviewReportController`,
    `ProductReviewController::report()`, `test_a_report_locks_the_review_before_it_writes`).
  - READ COMMITTED needs row-based binary logging (`binlog_format=ROW`, the default since MySQL 5.7.7;
    with `STATEMENT` every write fails with error 1665).
  - `CartOwner::snapshot()` sets REPEATABLE READ for its one transaction before it begins (MySQL scopes
    `SET TRANSACTION` to the next transaction and refuses it inside one); PostgreSQL sets it inside.
  - Rows that share a `created_at` come back in any order (notifications have UUID keys, and two
    written in one second swapped places in half the runs): a test matches such rows by what they name,
    never by position (`StaffDecisionNotificationTest`).
  - A JSON column comes back with its object keys reordered: tests compare with `assertSameJson()`,
    and a checkout hash (`CheckoutPurchase`) is taken of the checkout as read from the database, never
    of an array just written in the same request.
  - Tests read executed SQL with identifiers in double quotes on every database (`tests/TestCase.php`
    rewrites MySQL's backticks); `Tests\Support\OwnerLocks` recognises the owner statements as the
    database of the run writes them (PostgreSQL: users `FOR NO KEY UPDATE`, never `FOR UPDATE`, and the
    advisory lock; MySQL: the `cart_owner_locks` row, customers' half or owner keys' half) in
    lock-order tests.
  - The race replays (`Tests\PostgresRaceTestCase`, name kept) run on MySQL too with the same opt-in and
    disposable-database guard (`cart_owner_locks` is kept through the truncation; a MySQL socket is
    refused: the second session connects by host and port); lock waits are read from
    `performance_schema.data_lock_waits` (the test user needs PROCESS and SELECT on
    `performance_schema`; CI uses root). Use `self::customerHeld()`, `assertWaitedAtCustomer()`,
    `assertWaitedAtOwnerKey()` and `assertNoDeadlock()` (40P01 on PostgreSQL, 40001 on MySQL) instead of
    PostgreSQL statement text. The `web-mysql` CI job runs them; `web-pgsql` does not set the opt-in,
    so nothing in CI replays the races on PostgreSQL.
- **Checkout state is voided when what it was quoted for changes.** Where a cart's order ships lives in
  `cart_checkouts` (`App\Models\CartCheckout`, one row per cart, shared by web and app): the address,
  the picked rates and the allocation plan. An address save and the default address checkout applies
  lock the cart row, then this row (`lockForUpdate`), then write the cart's own address row (tax, order
  address) in the same transaction, in that order; every other write (a pick, a stale pick dropped) is a compare-and-set on
  `revision`, so a page or session that read an older checkout changes nothing. The web session keeps
  only the payment method, bound to the `CartCheckout::version()` (`cart_id:revision`) it was picked
  for: once the delivery changes on either surface it is not shown. App place order sends its method
  with the submit only, so a refused submit (total, revision, COD, amount range) changes nothing;
  `CustomerCheckoutState` only echoes and voids methods the previous release remembered (2 h expiry).
  Saving another receiver (web and API), changing the cart (a coupon applied or removed included, web
  and API), and absorbing / adopting a guest cart forget the picked delivery option, allocation plan
  and payment (the same receiver saved again keeps them, and so does the coupon the cart has applied
  again for the same discount: `CouponOutcome::Unchanged`; a login merge that adds no line and carries
  no coupon keeps them too). A split delivery stores its package sum as
  both `price` (web, order) and `amount` (app) (`SelectedRate::splitSummary()`); the API echoes
  `amount` also for picks stored with `price` only (`SelectedRate::priced()`).
  **Global lock order (PostgreSQL deadlocks): users → owner key (guest token / browser session) → carts →
  discounts → cart-owned rows → stock → order / payment.** Every cart write, and every cart read that
  answers with a cart's content, goes through `App\Support\CartOwner::write()` / `read()`: owner held,
  cart resolved or created, held, checked again as the owner's and open, then written or serialized, in
  ONE transaction (`CartLock`'s class doc lists every path). `read()` skips the cart lock for the
  signed-in customer's own cart (it never changes hands, and a page load must wait for no order:
  `PagePricingAndLoginMergePostgresTest`); a read that writes nothing (app `read_only`, header badge) uses
  `snapshot()`: one REPEATABLE READ snapshot on PostgreSQL, no lock, owner checked before and after. The owner key (`CartLock::holdGuestToken()`
  for an X-Cart-Token, `holdBrowserSession()` for a web guest, key `session:` + a keyed hash of the
  session id; a transaction-scoped `pg_advisory_xact_lock`, none on SQLite) is held before any cart
  wherever a guest's cart is looked up to be written or created, so two first writes never each create
  one (`GuestCartTokenPostgresTest`, `WebGuestFirstAddPostgresTest`). A web guest cart stores that hash
  as `metadata.session_key` (never the session id) so a second first add finds it before the session is
  saved. **The browser session key counts only while its session is a live guest session in the session
  store** (`App\Support\BrowserSession::isLiveGuest()`, checked in `CartOwner::hold()` right after the key
  is held): `database` driver = the row exists, `last_activity` within `session.lifetime`, `user_id` null;
  every other driver (production: Redis) = the handler's `read()` (its own TTL / file age) returns a
  payload with no `login_*` key; a session this request opened, and any code outside the web middleware,
  counts as live. A login destroys the session the browser sent before its merge holds that key, so a
  guest write that reaches the key afterwards writes nothing and answers `CartChanged::sessionEnded()`
  (409 JSON; web: back with a `cart` error, "Coba lagi"); the login merge holds and searches
  `CartOwner::loadedSessionKey()` (the session its request LOADED from the store, before
  `SessionGuard` gave it a new id; null when the store held none) (`WebLoginMergePostgresTest`,
  `BrowserSessionCartKeyTest`). `App\Http\Middleware\StartSession` (bound in place of Laravel's in
  `AppServiceProvider::register()`, so the web group, Shopper's `/cpanel` routes and Livewire all use it)
  gives the session a new id when the cookie names one the store does not hold (expired, evicted, never
  issued): Laravel would take it up and write it back, and an expired guest session's id would name
  its guest's cart for the next shopper of the browser. Tests that send a session cookie store that
  session first (`InteractsWithBrowserSession`). The cookie session driver has no server store: the
  check sees only what the request carried, so it is not supported for the storefront.
  A `CartOwner::write()` callback refuses with `CartOwner::refuse($answer)` (it throws; `write()` returns
  `$answer` once its transaction rolled back), never by returning an error answer: the app's absorbed
  guest cart (`absorbing()`) and a cart created for the write must roll back with the refusal
  (`GuestCartOwnershipTest`). An owner key or the users row asked for once a cart is held throws a LogicException
  (`CartLockOrderGuardTest`). It is a lock, not a unique index, because carts the old race left may
  already share a token. The customer's `users` row comes first only where a
  transaction picks, creates or deletes the
  customer's carts (`CartLock::holdCustomer()`, `FOR NO KEY UPDATE`, which an order's foreign key on the
  customer never waits for): `CustomerCart` (login merge, `current()`) and `DeleteCustomerAccount` (which
  then holds every cart of the customer in id order, `CartLock::holdCustomerCarts()`, before it deletes
  any row a cart owns, deletes only those carts' rows, takes the user `FOR UPDATE` to wait for any order
  still being written, and checks again for an active order before the user row goes). A customer row
  gone when it is held (deleted meanwhile) throws `App\Support\CustomerGone`, an `AuthenticationException`
  (401 in the API, the login page on web): nothing is adopted or created for it, a guest cart stays the guest's. Every transaction that writes a cart's coupon, its line
  adjustments, its `cart_checkouts` row or its address takes the cart row next (`App\Support\CartLock::hold()`,
  `FOR UPDATE`), then discount rows (`CreateOrder::lockCoupon()` `FOR UPDATE`, `ApplyCartCoupon` `FOR SHARE`),
  then the cart's own rows (checkout, lines, adjustments, tax lines, addresses), then stock rows, then order /
  payment rows. **Stock rows have one order: products by id, then variants by id**
  (`App\Support\StockLock::hold()`, all of a transaction's rows in one go before it reads or writes stock):
  `CreateOrder::holdStockRows()` before Shopper reserves in cart order, and `OverrideAllocation` (staff
  move: its order row and shipments first, then every moved row) before it moves lines in the order staff
  listed them. Two orders of A,B and B,A, and an order against a staff move of B,A or of a product then a
  variant, deadlocked before. Stock release, restock and the staff stock forms lock no stock row (they only
  insert stock history). Web and app share ONE open cart: `BindCustomerWebCart` (web group, before
  Inertia) binds a signed-in session to the customer's open cart (`App\Support\WebCart`, read only, never
  creates; a guest cart the session holds stays) before any page, the badge or a cart action reads
  `CartSessionManager`; the first add creates it (`cartSession()` → `CustomerCart::current()` in the
  session's zone and currency; an existing cart keeps its own until the buyer switches zone); a
  refused first add leaves no cart, and a refused web place order remembers no payment. **A session
  holding a cart shows the cart's zone and currency:** `BindCustomerWebCart` also calls
  `ZoneSessionManager::followCart()` (guests too), which points the session at an enabled country of the
  cart's zone + currency (the session's own country if it is one, else the store country, else the
  first) and never writes the cart; browsing without a cart keeps the selected zone, and so does a cart in
  a zone no longer sold in. Reads (`followCart()`, `ensureSession()`) never move or reprice a cart; only
  the explicit switch (`setSessionForCountryCode()`) does, also when the country picked is the one shown
  but the cart is held elsewhere. `cart.vue` / `checkout.vue` / the Stripe form format cart money with
  `cart.currency_code`, order pages with the order's; `shop.currency` is the catalogue's currency
  (`CartCurrencyDisplayTest`). **Cart-wide web writes act only on the cart the page showed:** clearing
  the cart, coupon apply / remove, the shipping address, prepare-payment and the country switch send
  `cart_id` (null when the page showed none; the switch reads the shared `shop.cart_id`) and
  `WebCart::shown()` checks it before anything is written: a mismatch, or a line id of another cart,
  throws `App\Support\CartChanged` (409 JSON, a `cart` error + toast on web), and a request WITHOUT
  `cart_id` (a page loaded before it) is refused with a reload prompt (`CartChanged::outdatedPage()`;
  `StaleCartPageWriteTest`). Web tests send `$this->shownCartId()`; the deploy / UAT scripts read
  `shop.cart_id` first. The app's shipping address save and saved-address pick accept an optional
  `cart_id` (`CartChanged::unlessShownBy()`, 409 on a mismatch, `StaleAppCartWriteTest`; `null` accepts
  no cart or an empty one, never a cart with lines: `ShownCart::names()`, the rule below). The app's
  DELETE `/cart`, coupon apply / remove (`POST` / `DELETE /cart/coupon`) and `POST /cart/buy-now` go
  through `App\Support\ShownCart`: they find the cart read-only (`CustomerCart::open()` for an
  account, `findGuest()` for a guest token: nothing is created or merged), compare it with the
  `cart_id` the screen showed (null = no cart with lines), and the writer checks again once it holds
  the cart row (`ShownCart::heldCheck()`: still that owner's, not ordered, still the shown one); a
  mismatch is 409 and changes nothing (`AppCartWritePreconditionTest`). Buy now (`AppBuyNowTest`)
  REQUIRES `cart_id` (an explicit null is refused while an open cart with lines exists) and also
  takes `cart_revision`, the content revision the screen showed (lines and coupon; every cart payload
  carries it as `revision`, computed from exactly the lines and coupon it serializes,
  `ShownCart::revisionOf()`, never from a second read; the held write compares it with the cart read
  again under the lock, `ShownCart::revision()`): lines added since, also to a cart shown empty,
  are refused (409); builds without it compare the cart only. After a 409 the app reloads through
  `GET /cart?read_only=1` (`ShownCart::find()`: the cart buy now acts on, nothing merged, created or
  cleaned) and after a 422 not at all, so a refusal changes nothing (`buyNowRefusalReloadsCart()`).
  `App\Actions\Cart\BuyNow` runs ONE transaction: users (signed in) → the guest token → the shown cart
  (or a new one
  for a screen that showed none) and the device's guest cart (X-Cart-Token), lower id first → the
  guest cart is absorbed (deleted: the next cart read would have merged it in, and buy now replaces
  those lines anyway) → `ChangeCartLines::replaceWith()` once the product, its price in the cart
  currency and its stock pass. A refusal rolls back all of it: the cart, the guest cart, and a cart
  created for it (`BuyNowGuestAbsorbPostgresTest` replays it against place order and a login merge).
  The app sends `cart_id` on every one of these via `withShownCart()` / `buyNowBody()` in
  `mobile/lib/checkout-helpers.ts` (always, `null` when no cart was shown; `buyNowBody()` adds
  `cart_revision` when the cart read carried one). App builds without
  `cart_id` act on the account's open cart, as before (their `replace` flag on `POST /cart/items`
  still works). The address book and the cart's checkout are written in one
  transaction holding users → carts (`SaveCheckoutAddress`): a refused save changes neither, and a
  cart ordered meanwhile (checked once held) is refused with `CartGone::ordered()` (409 JSON; web
  redirects to the cart; `AddressSaveOnOrderedCartTest`). Every address write checks the held cart
  in `CartCheckout::holdOpen()` (the app's saved-address pick too), and the app's `cart_id` is
  compared again there (`CartChanged::heldCheck()`): a line added while a `cart_id: null` save
  waited is refused (409). Courier picks and place order are covered by `checkout_revision`. **A cart
  deleted meanwhile** (pruned, account deleted) makes `CartLock::hold()` throw `App\Support\CartGone`
  (409 JSON; web redirects to the cart with a `cart` error), never an FK 500; the login merge, the zone
  sync and the prune use `CartLock::holdIfPresent()` and carry on (`CartGoneTest`). **An order takes a
  guest cart for the signed-in buyer only inside its transaction** (`CreateOrder::hold()`: the users row,
  then the cart; `takeForBuyer()`): a refused order leaves the cart the guest's, and a buyer who already
  has another open cart is refused (409) — web place order and prepare-payment first merge the guest cart
  through the login merge and send the buyer back to the cart (`GuestCartOrderOwnershipTest`). Place
  order checks `checkout_revision` before that merge, and the merge checks it again once it holds both
  carts (`App\Support\CheckoutChanged`, rolled back): a stale submit merges nothing. No cart line is
  stored without a price in its cart's currency (`ChangeCartLines` add / set throw
  `App\Support\NoPriceInCartCurrency`); the merge leaves such a guest line on the guest cart and names
  it in the web notice / login toast (`CustomerCart::unpricedNotice()`; the app login merge has no notice;
  `UnpricedLineTest`). The
  checkout page builds its parcels from the cart it renders (`BuildShippingPackages::handle($cart)`): a
  read never creates a cart. Two lines of one product reserve the plan once:
  `AllocationPlanStockAllocator` takes each call's quantity from what earlier calls left of the plan
  entries (`CheckoutAllocationContext::taken()`; `SameProductStockReservationTest`). The nightly
  prune is `carts:prune` (one abandoned cart per transaction, holding only it), not Shopper's bulk
  `shopper:prune-carts`; a cart counts as active by its own `updated_at` (line changes and coupon
  apply / remove touch it) and its `cart_checkouts.updated_at` (an address saved or a courier picked). Holders: `ApplyCartCoupon`, `RemoveCartCoupon`, `CreateOrder` (its transaction, and the web
  confirm-first transaction around it), `CartCheckout::saveAddress()` / `applyDefaultAddress()`, the
  country switch (`ZoneSessionManager::syncCartToZone()`: an ordered cart, or one a login merged away, is left alone),
  `App\Actions\Cart\ChangeCartLines` (every line add, buy-now set, quantity change, removal and clear,
  web and API, with the delivery it voids; a cart ordered meanwhile throws `CartCompletedException`:
  409 in the API, a toast on web), `RefreshCartLines` (the page-load cleanup locks only when a line,
  price or the coupon is outdated, then reloads and decides on the cart as stored: a coupon another tab
  applied since stays, an ordered cart is left alone; `dropLapsedCoupon()` locks too) and the login merge
  (`CustomerCart::merge()`, app token and web session alike: the customer first, then the customer's
  open cart is picked, then both carts, the LOWER id first, re-read once held; emptiness is decided
  there, never from the cart the login read; a customer cart ordered meanwhile makes the merge start
  over and pick the customer's open cart again, adopting the guest cart only when there is none;
  `current()` creates a cart only under the customer lock, so one open cart results; lines are copied
  through `ChangeCartLines` and the coupon through `ApplyCartCoupon`, which void the delivery when they
  change the cart, and a guest line that was not copied stays in the guest cart). Never call
  Shopper's `CartManager::add()` / `update()` / `remove()` from storefront code: its cascades reach the
  adjustments without the cart lock. A second writer on the same cart then waits at its first statement
  holding nothing (Shopper's own cart lock in `CreateOrderFromCartAction` re-locks a row already held).
  **Page pricing is read-only.** Never call Shopper's `CartManager::calculate()` outside
  `CreateOrderFromCartAction`: it deletes and inserts the line adjustments (and tax lines) for the cart
  model it is handed, and taxes a cart without a valid coupon with whatever adjustments are stored. Pages,
  amount-range checks and frozen purchases call `App\Support\CartPricing::quote()` (the configured
  `shopper.cart.pipelines.cart` steps, in their order, each by a read-only copy, on the cart as stored
  now, nothing read from or written to adjustments / tax lines; a step it has no copy of, or a pipeline
  that does not start with `CalculateLines` and end with `Calculate` (each step once: a tax step after
  the total records PPN the order never charged), throws `LogicException` (`CartPricing::refusal()`), so
  add a copy to `CartPricing` with any new step);
  the writers above call `persistAdjustments()` on the cart they hold (coupon apply, line changes, the
  cleanup, and `CreateOrder` right before Shopper writes the order). `CartPricingParityTest` pins the copy
  to Shopper's pipeline as the order runs it (after `persistAdjustments()`), in the default pipeline and
  with the tax step removed or before the coupon; `ConfiguredCartPipelineCheckoutTest` places those orders.
  **An order's tax records all come from that pricing:** `CreateOrder` writes the order's `tax_amount`, each
  item's `tax_amount` and its `sh_order_tax_lines` from the cart line `CartPricing` taxed that the item was
  written from (matched by purchasable, quantity and unit price: two lines of one product keep their own
  tax), and refuses (422) an order whose stored item tax or tax lines do not add up to its tax (Shopper's
  `CreateOrderTaxLinesAction` re-taxes items by the country zone before the coupon; its rows are replaced),
  and `metadata.checkout_totals.tax_inclusive` from the tax zone. `OrderTotals` (order page, API, mails,
  invoice) reads that flag and infers it from the sums only for orders placed before it was recorded; its
  shipping is the freight the total charged (`OrderTotalSplit`), not what the parcels cost now: a staff
  move of a paid order re-costs the parcels and keeps the total (`MovedOrderTotalsTest`); an older order with neither
  parcel nor shipping option reads the total less the goods (`LegacyOrderFreightTest`). `CreateOrder` also refuses (422) an order whose items differ from the plan it
  checked: nothing may change the lines once the cart is held. Place order prices the lines at today's
  catalog prices in memory before the lock (for the provider quote) and saves them only in its
  transaction, so a refused order changes nothing.
  Stock history rows are locked only after their product / variant row (`LockingStockReserver`, the
  rows held first by `StockLock`):
  `SuggestAllocation` reads stock without a lock (Shopper's `stockInventory()` locks history rows inside
  a transaction), so a plan suggested in the confirm-first return locks nothing early; a web courier pick
  for a cart no warehouse can ship now is refused, as in the API, and never stored without a plan.
  Before this, a coupon replacement or a line removal and an order deadlocked (40P01). New writers follow
  the same order; `CartLockOrderTest` / `LoginMergeTest` / `SuggestedPlanTest` / `StockLockOrderTest` /
  `OverrideAllocationLockOrderTest` / `AccountDeletionLockOrderTest` pin it and
  `CartChangesDuringOrderPostgresTest` / `PagePricingAndLoginMergePostgresTest` /
  `StockLockOrderPostgresTest` / `CustomerCartPostgresTest` / `StaffMoveDuringOrderPostgresTest` /
  `AccountDeletionDuringLoginPostgresTest` / `AccountDeletionDuringAddressSavePostgresTest` /
  `BuyNowGuestAbsorbPostgresTest` /
  `LoginMergeAfterAccountDeletionPostgresTest` / `AddressSaveAfterAccountDeletionPostgresTest` /
  `GuestCartOrderDuringAccountDeletionPostgresTest` replay the races with a
  second PHP runtime (`tests/Feature/Checkout/cart-race-actor.php`; lock waits are sampled from an
  autocommit observer session and attributed only when `pg_blocking_pids()` names the order). The replays
  EMPTY every table: `Tests\PostgresRaceTestCase` runs them only with `OCEANMALL_PG_CONCURRENCY_TEST=1`,
  `DB_CONNECTION=pgsql` or `mysql`, a loopback host and a database named `*_phpunit` or `*_test` (`DB_URL`
  resolved), checked before any trait touches the database; otherwise they skip and nothing is
  truncated (`PostgresRaceGuardTest`). New row-lock race tests extend that class.
  **Place order orders only the checkout the buyer confirmed.** The web page (`checkoutRevision` prop)
  and the app (`checkout_revision` of `GET /api/v1/checkout`) send back the version they showed as
  `checkout_revision`; a submit for another version is refused (422 "Data checkout berubah...")
  before anything is reserved, and `CreateOrder` checks it again under the lock. Web always requires
  it (a submit without it is refused). Old-app compatibility: an API submit WITHOUT `checkout_revision`
  (app builds released before it) orders the checkout stored at the submit, as before, still guarded
  by `expected_total` when sent, by the under-lock delivery check and by the plan's bundles (below). The courier pick follows the same
  rule: web sends the page's `checkout_revision` (required), the app sends it when it has one (an API
  pick without it, from old builds, picks for the stored address); a pick for another version is
  refused. The web payment step shows the stored receiver, address and couriers (`confirmation` prop)
  next to the pay button, and both clients take the shown courier and payment method from the
  checkout answer and its revision, never from the tap. A coupon refused as a replacement
  (`ApplyCartCoupon`: one that takes nothing off) is rolled back: the previous coupon and the checkout
  stay. Only a pre-versioning card form (`ConfirmFirstAttempts::adoptLegacyForm()`) may match a payment
  method picked without a version (`CheckoutSession::unversionedPayment()`).
  `CreateOrder::planMatchesCart()` is the backstop: an order is refused (422 "Your cart
  changed...") unless the plan lists exactly the cart's products and quantities. Place order also
  refreshes unit prices, then asks the providers for every package (`FetchDeliveryRates::askForPlan()`,
  before the order lock; a fresh cached answer is reused). Under the lock it refuses (422) a checkout
  whose stored address or picks changed meanwhile, or whose web session ended meanwhile ("Data
  checkout berubah...": `CartCheckout::lockedFor()`, `CheckoutSession::ended()`) or whose goods were repriced
  meanwhile ("Harga di keranjangmu berubah..."), and sells a pick only when those answers, on the
  store's carrier / zone / zone-option terms read again (`FetchDeliveryRates::offer()`, no provider
  call), hold it with the same driver, carrier, COD terms and price (`SelectedShipmentRates::offeredNow()`):
  otherwise "Opsi pengiriman ... sudah tidak tersedia" or, for a price change, "Ongkos kirim ... berubah".
  **Freight is only ever in the cart's currency:** `FetchDeliveryRates` offers a rate only when its
  currency (`SelectedRate::currencyOf()`, IDR when unset) is the cart's, and web / app place order,
  prepare-payment and `offeredNow()` refuse a pick in another currency ("Opsi pengiriman tidak tersedia
  untuk mata uang keranjang ini", `FreightCurrencyTest`); amounts of two currencies are never added.
  Rates in another currency are dropped BEFORE a quote chain counts as answered and before the zone
  fallback is decided, so a provider answering only in a foreign currency falls back like one
  answering nothing (`RateCurrencyBeforeFallbackTest`).
  **Owner decision (2026-12-13, revisit before selling abroad): OceanMall checks out in IDR only.**
  `App\Support\CheckoutCurrency` reads `shopper.cart.checkout_currency` (`config/shopper/cart.php`,
  default `IDR`, no env var) and is the one check: web and API courier pick, prepare-payment and place
  order, and `CreateOrder` (again under the cart lock) refuse a cart in another currency with 422
  "Checkout hanya tersedia dalam mata uang IDR. Ganti wilayah belanja ...". Such a cart gets no
  courier and no payment method on either checkout page; the hint carries the same text (API
  `shipping_rates_failure.reason = checkout_currency`) and a stored pick is dropped. Browsing and
  adding to the cart stay allowed in every zone (`IdrOnlyCheckoutTest`). Money display keeps each
  currency's minor units: web `resources/js/lib/money.ts` (re-exported by `lib/format.ts`; node tests
  `npm run test:js`), app `mobile/lib/format.ts` `formatMoney(amount, currency)` /
  `currencyMinorUnits()`: IDR and Shopper's zero-decimal currencies print whole units, others two
  decimals (USD 649 → "USD 6.49").
  The shipment stores the fresh quote row (`asQuoted()`: today's cashback / fees for Store Order).
  The order's address is written from the stored checkout, never from the request or the session. A
  web session the store lost while a web request ran (signed in or out in another tab, expired) is not
  stored again, and the answer carries no session or XSRF cookie, so the browser keeps the one it has
  now (possibly a sign-in another tab made meanwhile): `KeepEndedSessionEnded` (every web route, in the
  web group, prioritised before `StartSession`) wraps the session handler in `App\Support\SessionLossGuard`,
  which records whether StartSession's own load found the session and skips the final write once the
  store no longer holds it. Residual window: a loss between that write-time re-read and the write (on
  Redis, a guest session a login ended in exactly that window is stored again, and its cart key counts
  again until the session expires).
  `NotifyOrderCustomer` is best effort and runs after commit: it never throws into its caller.
  A confirm-first card attempt (`App\Payment\ConfirmFirstAttempt`) freezes its `CheckoutPurchase`
  (cart id, lines, unit prices, what each bundle line holds, coupon, address, rates, total, payment method) when prepared; the method
  is remembered in the session only once that preparation succeeded. The return holds the frozen cart
  by its id (never the session's cart, never a new one) and checks the frozen purchase again under that
  hold: a cart ordered, changed or deleted meanwhile is refused and the card paid back. Its return writes
  the order from that frozen checkout only while the session's purchase hash is the same and the
  written order holds exactly the frozen lines; otherwise it is reversed and the buyer told. The
  session is not the record of what a return decided: `confirm_first_outcomes` (unique driver +
  reference, `App\Models\ConfirmFirstOutcome`) is, read under the per-reference lock before the
  provider is asked. The order transaction inserts its row; a reversal claims its row before the
  refund call, so an unanswered refund is never retried and no order follows it (a row with neither
  `order_id` nor `reversed_at` is a payment staff check by hand). A return while the card is still
  processing (Pending) and cannot become the order keeps the attempt open and claims nothing, so a
  later return settles it. Dropping its form never drops it
  (`ConfirmFirstAttempts`, at most 10 open per session, none evicted; a pre-deploy `confirm_payment`
  form is kept too).
  The deploy / UAT scripts (`scripts/deploy-*.php`, `scripts/live-customer-uat.php`) take the order id
  only from their own place-order redirect (`/checkout/success/{id}`, `/account/orders/{id}`) and fail
  otherwise: the newest order may be another session's.
- **Storefront pages pass Eloquent models to Inertia as-is: every serialised attribute is public.**
  `App\Models\Price` hides `cost_amount` (returned by `HasProductPricing::prices()` on Product and
  ProductVariant); read the attribute directly in staff code. Do not load prices for a storefront page
  through `Shopper\Core\Models\Price` directly, and scope related / nested products to `publish`.
- **Rate limits count a guest per browser or phone, not per address (`App\Support\RateLimitClient`).** Many
  visitors can reach the store from one address (a mobile carrier, an office, a proxy). `RateLimitClient::key()`
  names who a request is: `user:{id}`, else `session:` + the keyed hash of a session the store held when the
  request began (`CartOwner::loadedSessionKey()`), else `device:` + the `X-Cart-Token` (the app sends it on
  every request, login and search too), else `ip:{ip}`; the prefixes keep a value a client picks from naming
  another kind's counter. A limiter a guest reaches uses `RateLimitClient::limits()`, which adds a ceiling
  shared by every guest behind the address (`guests:{ip}`, the tables in
  `AppServiceProvider::configureRateLimits()` and `FortifyServiceProvider`; none for a signed-in user): a
  session or a token costs nothing to replace, so the ceiling caps what all guests behind one address get
  together. It is no defence against somebody who rotates sessions on purpose: they still get the whole ceiling
  and can use it up for everyone behind that address. Guesses at one account stop at its own budget, keyed by
  `RateLimitClient::account()`: MySQL's collation finds an account for countless spellings outside ASCII, which
  therefore share one budget; never key it by the email as typed. Mail links (`web-verify-email`,
  `web-signed-invoice`) count per signature (`RateLimitClient::link()`; `throttle` runs before `signed`, which
  refuses a changed signature before the controller). A new limiter uses the helper, never `$request->ip()`;
  only the reset mail's bucket per email counts per address. A webhook limiter picks its counter by whether the
  endpoint's own check (shared with the endpoint, never copied) accepts the call, `RateLimitClient::webhook()`
  (`genuine:` or `unverified:` per address; the unsigned Komerce Delivery and QRISLY webhooks give a call naming
  one of the store's records a small counter per record and one for all records, `webhookRecord()`), and a new
  provider must do the same. The `/cpanel` login counts per client, per account and against such a ceiling (300,
  as the app's login), and clears Shopper's own per-address counter in `Login::authenticate()`, found by the
  line of the closure that calls `rateLimit()` (`RateLimitPerClientTest` fails if that counter comes back).
- **Account security rules.** API login asks for the two-step code when the account has 2FA (per-account
  attempt limit `api-two-factor:{id}`); `User::booted()` deletes Sanctum tokens whenever the password
  changes (the API change-password request keeps its own token); `AuthenticateSession` signs out other
  web sessions; confirming 2FA deletes tokens; tokens expire after `sanctum.expiration` (90 days).
  A suspended or anonymized account resolves to no user in the `users` provider
  (`App\Auth\ActiveAccountUserProvider`, driver `active-eloquent`), so its open web sessions and
  remember-me cookies stop signing in on any session driver (production runs Redis).
  `EndRevokedSession` (web group, ahead of `auth` via the priority list) then invalidates such a
  session, including a pending two-factor challenge (`login.id`), and expires the remember-me cookie,
  so the old cookie no longer reaches the session cart. Web and API login refuse it (an anonymized
  account fails like a wrong password, even while also suspended), and Sanctum rejects a token whose
  owner is revoked. It also ends a guest session that holds a customer's cart. Shopper's `/cpanel`
  login signs in before it asks the app, so `App\Livewire\Shopper\RefusePanelLoginEarly` (a Livewire
  `call` hook on its `authenticate`) answers first for an account `CpanelStaffLoginResponse::refusal()`
  turns away: no `Login` (the cart merge), no recovery code spent. The hook also owns the panel's
  attempt limit (per client and per account, `RateLimitClient`) and clears Shopper's own per-address one.
  Staff suspend a customer on the customer page (`App\Livewire\Shopper\Pages\CustomerShow`, permission
  `edit_customers`): never an anonymized account and never one with a staff role, suspended or not
  (`EnsureCpanelIsStaffOnly::hasStaffRole()`; staff are suspended on the team page, by an administrator)
  (`CustomerSuspensionTest`).
  The customer's track endpoints go through `RefreshShipmentTracking::handleForCustomer()` (15 min
  cooldown per shipment, final statuses never re-asked) plus the `shipment-track` limiter; staff,
  webhooks and the schedule call `handle()`.
- **Returns restock where the units shipped from.** `ProcessReturnRequest::restock()` without a
  warehouse credits each product to the warehouses whose received parcels shipped it, less earlier
  `rma_restock` credits of the order; when part of a product shipped from several warehouses comes back
  it refuses ("Pilih gudang penerima...") and staff split it on the Returns page (one number per
  warehouse, `restock(..., split: [order item id => [inventory id => units]])`, each at most what that
  warehouse shipped and has not had back, adding up to the units returned; `ProcessReturnRequest::splittable()`
  lists the products to split) or pick one warehouse (the order panel button never picks one;
  `ReturnRestockOriginTest`). A split entered for a product counts with any field filled, 0 included:
  it must add up (the Returns page shows a form error and does nothing); only fields left empty let the
  restock place the units itself. A picked warehouse that did not ship a product's units is refused,
  unless staff split another product of the return: that product then goes back where it shipped from.
  **Only received units come back:** `App\Support\DeliveredUnits` counts a
  product's units on received parcels, per warehouse: live (not cancelled, not superseded by a reship)
  AND delivered, or on a Completed order any live parcel that did not fail or go back to the store
  (staff complete manual / "Ambil di toko" orders with parcels as they stand). On an order not
  completed, units still pending or in transit are not returnable; failed or sent-back units and units
  a cancelled parcel released never are.
  The customer request (web and API, under the order row lock), staff approval (other approved or later
  returns counted) and restock cap a product at those units less what was already returned / restocked,
  and an explicit warehouse is capped at what IT shipped and has not had back. An order whose parcels
  list no lines (legacy) falls back to the ordered quantity (`ReturnableQuantityTest`).
- **A bundle SKU has no stock of its own: it sells what its components make up** (`bundle_components`,
  written only by `App\Actions\Product\SaveBundle`, which holds the SKU and every component through `StockLock`,
  reads the components only once held (one deleted while it waited is refused like one deleted before),
  refuses a bundle in a bundle either way, and books the SKU's own units out per warehouse above zero with event
  `bundle_own_stock_cleared` (a warehouse below zero keeps what backorder orders owe it, hidden while it is a bundle:
  their cancels bring it back to 0). Given what a form opened with (`SaveBundle::held()`), it stores nothing when the
  bundle holds something else once held ("Isi paket ... baru saja diubah orang lain"): the edit form, unlink and
  "Tambah bundle" pass it. `ImportBundles` compares what it checked with the store again once every row is held
  (an order that took own units meanwhile: nothing stored, the summary shown again), lists every SKU whose own units
  it clears, a bundle's too, names each bundle it changes with its contents now and from the file (the first
  `BundleImport::LISTED`), and drops the links of all bundles a file changes before saving each, so a file is judged
  as it leaves the store (nesting is still refused); SKUs are text ("0", "001", "1E3"). A variant whose product is in
  the trash stays a bundle: listed and unlinkable, not editable until the product is restored, left out of the
  export; a product put in the trash loses its links (`HasBundleStock`). Its stock is, per warehouse, the lowest
  `intdiv(component stock, quantity)`, added up
  over warehouses (one warehouse never lends to another; a deleted component counts 0, and so does a variant whose
  product is trashed, which `SaveBundle` refuses as a component like a deleted one). A bundle with a component gone
  (`StockLevels::incomplete()`) is never sold without stock: the cart calls it short, courier pick and place order
  refuse it, product pages, lists and the API show it sold out. So does a component the store does not show (hidden or
  not yet published: `StockLevels::sellable()`, to the second as `Product::isPublished()` and the order's line check
  read it, never Shopper's date-only `scopePublish()`, so a part scheduled for later today is not sold), named to
  buyers as "Barang yang tidak tersedia" (`BuyerBundleItems::forBuyer()`, web and app alike; the product page caches
  each part's own name, `contents()`, and masks it when served, as it reads the stock, so a part published since the
  page was cached is named at once); cancels, returns,
  restocks and staff moves of orders already placed still move it (`StockPool::load(..., forSale: false)` for the move;
  `BundleHiddenComponentTest`). Either way the component keeps its own stock, also read in one batch with the bundle
  (`StockPool::in()` reads the bundle as 0 by `incomplete()`, never by zeroing the component's units, which showed a
  hidden part at 0 on the product list). Read stock only through the
  model (`HasBundleStock` on Product and ProductVariant: `getStock()`, `stockInventory()`, `loadCurrentStock()`) or
  `App\Stock\StockLevels` / `StockPool` (several SKUs, one recipe query plus one sums query per batch), never with a
  `SUM(quantity)` of a SKU's own history rows; a page or an order reads the recipes once, not per product or line
  (`BundleRecipeReadsTest`; our `Product::variantsStock()` adds up only when read). A stored type is read through
  `Relation::getMorphAlias()` (`StockRecipe::key()`): a class name and its alias are one SKU. An order's movement of a bundle (`createStockMutation()` with the order as
  reference, so Shopper's reserver, `ReleaseOrderShipmentStock` and staff moves alike) writes a bundle row (quantity 0,
  `bundle_units` ±N) and a component row per component (quantity ±N×q, `bundle_units` ±N, `bundle_type` / `bundle_id`
  naming the bundle); any other mutation of a bundle throws a LogicException (a bundle's stock is never typed in).
  **The order line says what it was made of:** `sh_order_items.bundle_contents` (JSON list of `App\Stock\BundleItem`:
  type, id, name and SKU as sold, quantity; null = sold as the SKU itself) is written when the item is created
  (`BundleContents::stamp()`, an `OrderItem::creating` listener; a value given is kept), inside the order transaction
  that holds the SKU and its components, right before Shopper reserves its stock. It is the order's recipe
  (`StockRecipes::forOrder()` / `ofOrder()`; only a SKU the order has no item of moves with today's recipe) and what
  orders show (`BundleContents::ofOrders()`), never the stock rows (Shopper deletes a deleted SKU's rows) nor today's
  links: cancel, return restock and staff moves move what the order took, also after the recipe changed, the SKU went
  back to plain or a SKU was deleted. A component deleted for good gets no row; a trashed product, or a variant of
  one, does (staff may restore it); a staff move of a bundle whose component is gone is refused like a deleted SKU's. The account order
  pages hide the column (buyers read `bundle_items`). `HasBundleStock::clearStock()` keeps a deleted SKU's bundle rows
  (quantity 0), so its returns and finance still count. A SKU's own units, returned / restocked / sold counts and
  finance included, are its rows with `bundle_id` null summed as `StockMovements::OWN_UNITS` (`coalesce(bundle_units,
  quantity)`): a glass sold inside a bundle is not a glass sold. A cart's lines take from the stock in
  `StockPool::servingOrder()` (the most constrained first: bundles of several components, then one component × 2 or
  more, then plain SKUs and one component × 1 together, and last every line sold without stock; each group by line id)
  and from the warehouses `StockPool::draw()` takes from (the default first, then the fullest, one alone when it can; what
  one warehouse owes is never taken off another), in the
  plan (`SuggestAllocation`, which still lists its lines in cart order) and the cart check (`CartStock`) alike: keep both
  on these two methods, or the cart and the courier pick disagree again. A line sold without stock (backorder) is never
  short and leaves the other lines every unit that is there: a glass sold alone next to a backorder bundle gets the last
  glass, and the bundle's own go below zero. Place order checks the whole plan once against the stock under the held
  rows before Shopper reserves anything (`AllocationPlanStockAllocator::check()`, `InsufficientStockException` as
  before; a backorder SKU is not asked and takes nothing there, so the order of the lines never matters), and the
  allocator then hands out the plan's quantities without reading
  stock; the recipes `StockLock` held stay in the order's scoped `CheckoutAllocationContext` for the item stamp, the
  reservation and its movements, and nowhere outside that transaction. Exact with at most one bundle among lines
  sharing a component; several such bundles over nearly empty warehouses may be refused, never oversold.
  `StockLock::hold($rows, $order)` takes the
  components' rows in the same ordered pass and reads the recipes again once held (and returns them): a recipe changed
  meanwhile throws `App\Stock\BundleChanged` (422 at place order, a `stock` error on a staff move). The plan keeps what
  each bundle among the lines held at the courier pick (`AllocationPlan::$bundles`, `StockRecipes::fingerprint()`),
  recorded for every checkout, a cart without a bundle included (the fingerprint of no bundle is a value too):
  `CreateOrder` refuses a bundle relinked since, and a SKU sold on its own at the pick that staff made a bundle since
  ("Data checkout berubah..."), with or without `checkout_revision`, the confirm-first card return included (its
  card is paid back). `bundles` null means only a plan stored by a release before plans recorded it (no key in the
  stored JSON; also no stored plan at all): it is not checked, and the checkout reads keep its courier
  (`AllocationPlan::sameBundlesAs()`; the rate checks still guard it), which is why `docs/deployment.md` 7.D forgets
  such picks once every worker runs this release and before the first bundle is linked. The web and app checkout
  reads drop a pick whose bundles changed, and a pick for a cart no warehouse can ship now (no plan:
  `SuggestAllocation` threw `InsufficientStockException`, a bundle relinked to a part out of stock, say). Any other
  failure to plan the cart (a query or a provider failing) says nothing about it: it is reported and the reads keep
  the pick and the payment, so a confirm-first card is not paid back for a cart that did not change
  (`PlanReadFailureTest`). The web page then shows the freight the stored confirmation carries
  (`CheckoutController::confirmation()` `shipping_total`, the split sum for a split cart) when its live
  courier options are empty, so the shown total and the `expected_total` it submits still include shipping
  (`checkout.vue` `total`). The courier step's hint then tells the buyer to try again (web
  `shippingRatesHint`, app `shipping_rates_failure.reason = unavailable`), not that stock cannot be
  fulfilled, since a read that failed says nothing about stock and the courier stays; a real shortage
  still reads `no_allocation` (`PlanReadFailureTest`). `SaveBundle` never touches a cart (lock order; `BundleRelinkedAfterCourierPickTest`,
  `BundleCardPaymentTest`). The pick list, the packing slip and the order page word contents alike, per bundle with
  the total beside it (`BundleContentsText`: "2 × Case Clear (SET-19), total 4"); on the two papers a row taller
  than a page runs onto the next one between components (`OrderDocumentPdf::row()`), never below the page's edge,
  and no row's border (its stroke included) reaches into the 40 pt bottom margin. The bundle
  migrations change one table each (`2026_12_30_000100`–`000300`); link the first bundle only once every worker of
  every copy runs this release (`docs/deployment.md` 7.D, also how to roll back) (`tests/Feature/Bundles/*`,
  `tests/Feature/Cpanel/Bundle*`, `StockLockOrderTest`, race replays `BundleLastGlassPostgresTest`,
  `BundleImportDuringOrderPostgresTest`).
- **Order money rules added by the QA fixes.** `orders:expire-unpaid` also cancels (a day after
  creation) unpaid orders with NO payment transaction whose method belongs to an expiring driver;
  `PaymentMethodCatalog::amountOutOfRange()` is checked by web and API before an order exists;
  `ReleaseDiscountOnOrderCancelled` gives an unpaid cancelled order's coupon use back and clears
  `orders.discount_id` (kept in `metadata.released_discount_id`); the signed Komerce payment webhook
  answers 503 when the payment cannot be verified (Komerce's Payment docs do not say that a callback
  is sent again after a non-200 answer, so a redelivery is not guaranteed: the customer's status
  check and the re-check in `orders:expire-unpaid` are what settle the order then;
  `docs/official-contracts/payment-api-v1.md` §9); `ConfirmOrderReceived`
  needs every non-cancelled parcel shipped: it has a resi, and a parcel booked with a provider
  (`external_reference`; its resi exists from the booking on) has been collected by its courier
  (`ParcelHandover::awaitsPickup()`, sent to web and app as `awaiting_pickup`); a resi staff typed in needs
  no scan, as none may ever come. Staff confirming a bank transfer (proof approval, the order
  page's mark-paid) must enter the mutation reference and claim it, plus the proof file's SHA-256, in
  `payment_claims` (unique; a reference is claimed as the SHA-256 of its canonical form, letters and
  digits only, upper case, plus the spaces-only form releases before `2026_12_25_000100` claimed; new input
  is capped at 120 characters) through `ClaimBankTransfer`, inside the capture transaction after
  locking the order; a COD remittance (its capture's `metadata.cod_remittance`, never the order's
  current payment method) claims nothing. The `2026_12_12_000200` migration claims what staff confirmed
  before, logging and skipping rows it cannot reconcile, so this release deploys stop-the-world: stop
  every HTTP and queue worker of the previous release, migrate, then start the new ones (README
  "Upgrading: klaim mutasi bank"). Order mails (`OrderStatusMail`) and the verification mail
  (`QueuedVerifyEmail`) are QUEUED: a worker must run everywhere; `OrderStatusNotification` is the
  in-app (database) notification only.
- **An order refunded in part is a paid order.** Ask `App\Support\OrderRefunds`, never
  `payment_status === Paid`: `holdsMoney()` (Paid, PartiallyRefunded: it ships, is received, completed,
  returned) and `tookPayment()` (Refunded too: accounting). Automation books no courier for it
  (`OrderShipmentObserver`, `shipping:fulfill-paid`), as the refunded goods may be in the parcel: staff do.
  Money a cancelled order still owes is `OrderRefunds::owed()` / `owing()`: the dashboard lists it and the
  buyer reads it until the refund is recorded. "Cancelled" there is the status OR `cancelled_at`: archiving
  a cancelled order keeps what it owes, so a report or export that leaves cancelled orders out must check
  `cancelled_at` as well. Money an order could not take (`OrderRefunds::unusablePayments()`) is listed per
  currency, never added to the order's; a dispute's refund books the provider's amount only in the order's
  currency (`PaymentDispute::refundAmount()`), else staff enter what they sent back (`ForeignCurrencyPaymentTest`).
  The invoice states "Net Dibayar" only when `tookPayment()` (`InvoiceNetPaidTest`).
  `RecordOrderRefund` takes one transfer reference once per order, except for two
  different returns or a payment dispute. Cancelling an order whose parcel a courier has
  (`ParcelHandover::onTheRoad()`) needs staff to tick that the parcel is lost or recalled; its goods stay
  out of stock until staff add them back (`PartlyRefundedOrderTest`, `CancelRefundTicketTest`). **A cancelled
  order's units go back one way only: a parcel cancelled before a courier collected it**
  (`ShipmentMetadata::WITHDRAWN_BEFORE_PICKUP_AT`) gives the units it holds back, once, to the warehouses they
  were reserved in (`ReturnWithdrawnParcelStock` → `ReleaseOrderShipmentStock::handle($order, $parcels)`,
  recorded per parcel in `released_shipment_ids`; `stock_released_at` only once every parcel holding units
  is back). The cancel closes the parcels no courier and no provider has (their save marks them withdrawn),
  each read again under its lock (`OrderShipment::closeUnbooked()`: a booking may land meanwhile), and leaves
  every provider booking, with or without its resi, to its driver, also while that driver is switched off (a
  note then sends staff to the provider's dashboard); a parcel is booked or withdrawn by one
  process at a time, under one lock: book through `ShipmentFulfillment::run()` and ask a provider to cancel through
  `ShipmentFulfillment::withdraw()`, never a driver directly. A cancel that finds the parcel being booked leaves it to
  the queue (`CancelShipmentBooking`, which waits for the lock and reads the parcel again). A booking that lands on a
  parcel the cancel already closed opens it again (`OrderShipment::save()`): cancelled means that no provider holds it.
  What staff read about it comes from the parcels as they stand (`NoteStockStillOut`), never from which process did what,
  and a scan that finds the parcel with its courier long after the cancel is told too (`OrderShipmentObserver::updated`).
  A staff move holds the same locks (`ShipmentFulfillment::whileIdle()`), as it may delete the parcel, and is refused while a
  provider never answered for certain whether it booked the parcel (`ShipmentMetadata::BOOKING_UNANSWERED_AT`, written by
  each driver before it asks and removed by a definite refusal) until staff tick that its dashboard shows none
  (which also lets what stays in the parcel be booked again; the tick names that try,
  `ShipmentMetadata::unansweredBooking()`, so it says nothing about a later one). **Every save of a parcel goes onto the row as
  stored** (`OrderShipment::save()`): only what this copy changed is written, `metadata` key by key; a status never
  goes back or out of a final one, so an answer older than a webhook or a scan takes nothing back (a pickup's answer also
  keeps a resi stored since it was asked for); a test that needs an earlier status writes the row with a query. A cancelled order's buyer gets no notice about a parcel (`NotifyOrderCustomer`). A booking's units come back once the provider confirms, by any driver, retry, webhook or tracking sync (`OrderShipmentObserver::updated`):
  write a parcel's status with a model save, never a query `update()`, or that confirmation is missed
  (`WithdrawnParcelStockTest`). **Only `OrderShipment::save()` writes the pickup marks**, from the row as
  stored under its lock (a pickup scan written while a provider's cancel call was in flight counts); every
  other save keeps the stored marks, so a copy read earlier cannot drop them. A parcel withdrawn while its
  order is still open comes back at the order's cancel, whatever its other parcels do. A parcel cancelled
  while its courier had it (`CANCELLED_AFTER_PICKUP_AT`) gives nothing back, alone or next to others, and gets
  a note; one with neither mark (an older release, or a cancel from delivered, failed or returned) never
  comes back by itself: its note asks staff to look. **Which parcel stands for which reserved unit, and in
  which warehouse, is `App\Shipping\ReservedUnits::heldBy()`:** a reship takes over the units of the parcel
  it replaces (those of an earlier reship only when it was withdrawn before pickup) and holds next to them what
  staff moved into it since, in its own warehouse; the parcel made for a label staff type once every parcel was
  cancelled (`MirrorManualShopperShipping`) takes over only units of parcels withdrawn before pickup (the ones in the
  store); making either reserves nothing, so never release a parcel's lines or its own warehouse directly.
- **The address book and the open checkout change together.** `cart_checkouts` keeps a copy of the address
  with its `saved_address_id`: edit or delete a saved address only through
  `App\Actions\Account\ChangeSavedAddress` (users → cart, like every address write), or the next order still
  ships to the old one (`SavedAddressChangeTest`).
- **A driver whose provider cannot withdraw a charge says so** with `App\Payment\Contracts\CannotWithdrawCharges`
  (Komerce: neither API documents a cancel). The VA or QR of a cancelled order then takes money until it
  expires; the buyer reads that on web, in the app and in the notice (`PaymentActions::openChargeUntil()`),
  and money that lands is a payment dispute (`CancelledOrderOpenChargeTest`).
- **"Dikirim" for the buyer starts at the courier's pickup.** The order's `shipping_status` is `shipped` from the
  booked resi on; what the buyer reads asks `ParcelHandover::allAwaitPickup()` first (`awaiting_pickup`). The
  notice sent at booking says the resi is out (stored with ref `booked`); "Pesanan dikirim" follows once, when a
  sync finds a booked parcel collected, and no "resi is out" comes after it (`ParcelAwaitingPickupTextTest`).
  `NotifyOrderCustomer` claims each notice for a minute in the cache, so two overlapping syncs send one.
- **What the cart says before checkout.** `App\Support\CartStock::shortages()` lists the lines that ask for
  more than is in stock (web prop `shortages`, app `stock_left` per line, null when fine); it reads stock on
  copies, so the figure never travels on the product model. A coupon refused says why through
  `App\Support\CouponRefusal` on web and app alike, in the order of Shopper's `DiscountValidator`.
  An Inertia form over a rate limit goes back with a toast and a `throttle` error (`bootstrap/app.php`),
  every other request answers 429.
- **Every product search goes through `App\Support\ProductSearch`** (search page, `/shop?search=`, the app's API): each
  word must be found in the name, SKU, brand or a category, in any order. Change it there, never per page, or web and app
  find different products again (`ProductSearchTest`).
- **The admin's stylesheet is built here: `resources/css/cpanel.css`** (`registerViteTheme()` in `OceanMallStoreAddon`),
  from Shopper's and Filament's sources as installed. Shopper's own `dist/shopper.css` was built against an older
  Filament and lacked 261 of its classes: a hidden spinner kept its room in every button, chips fell out of their
  field. `PanelStylesTest` fails when a class of the installed Filament has no style; run `npm run build` after an
  update of Shopper or Filament. A button in the panel is `primary`, `gray` or `danger`: Filament writes black on
  success, warning and info, so those colours are for badges. Dates without a format of their own read "17 Des 2026"
  (`writeDatesInIndonesianOrder()`), and a table without a match is not an empty store
  (`resources/views/vendor/shopper/components/empty-state.blade.php`). Our copies of Shopper views
  (`resources/views/vendor/shopper`, `resources/views/livewire/shopper`) do not follow its updates: compare them then.
- **Where the panel differs from Shopper's on purpose.** `App\Livewire\Shopper\InitializationWizard` replaces the setup at
  `/cpanel/initialize`: Shopper's wrote the store's name and address over the default warehouse; ours makes a warehouse only
  for a store without one and stores nothing before the last button. `SlideOvers\GenerateVariants` replaces Shopper's save: that one
  wrote every row back (stock of all warehouses moved to the default one, history, cost and compare price gone) and deleted
  every variant no row held. Ours writes only what staff changed, never takes a stock for a
  variant that exists (it is changed on its page, per warehouse), deletes a variant only when staff removed its row, and saves
  nothing when the variants, their options or the store's currency changed since the panel opened (`GenerateVariantsTest`).
  `SlideOvers\CategoryForm` never offers a category or its own branch as its parent. `ExampleTextInput` is bound in place of
  Filament's `TextInput` and writes Shopper's foreign examples in Indonesian: add new ones there. A column, filter or field
  without a label gets its name looked up in `lang/id.json` ("Is enabled"). Never search or sort a table by `full_name`: it is
  no column, SQLite answers all the same (it reads the quoted name as text) and MySQL and PostgreSQL answer 500
  (`ReviewIndex`). A `@blaze` component drawn with `view()` comes out empty: our copy has to be without it. Fields inside a
  repeater are copied while `SchemaFields::named()` looks for them: clear them after a change
  (`clearCachedDefaultChildSchemas()`, `CollectionRules`). Staff read a provider's error through `StaffErrorText::provider()`,
  and an empty table through `NoMatch` (a search without a match is no empty list). The legal pages setting is switched off:
  the shop and the app read their policies from `mobile/lib/legal-content.json`. The PPN tab of the finance report uses the
  invoice's formula (11/111 of the total, freight included), the margin tab the PPN recorded at checkout (goods only): they
  differ until the owner decides which is right (`PanelListsAndFormsTest`).
- **`public/css/cpanel-addon.css` is linked with its content hash** (`OceanMallStoreAddon`): a changed
  stylesheet reaches browsers without a build step.
- **The storefront and the app share one look, and a test keeps it.** `npm run test:js` (`tests/js/ui-rules.test.mjs`)
  refuses text sizes outside `text-2xs/xs/sm/base/xl/2xl`, weights above `font-semibold`, uppercase, italic or tracked
  text, colours that are not tokens, `transition-all`, hover movement and a `fontWeight` in the app, in
  `resources/js/**/*.vue`, `mobile/app`, `mobile/components` and `mobile/lib`. The tokens live in `resources/css/app.css`, `mobile/tailwind.config.js` and `mobile/global.css`:
  change them in all three. What the test cannot see: navy marks links, prices, the selection and the amount to pay
  only; cards are flat with one hairline and never sit inside a card; the dashed receipt line stands above an amount to
  pay and nowhere else (`.om-receipt-total` on web, `SummaryRow strong` in the app); web main buttons are `size="xl"`
  (44 px), actions inside a card the default size (36 px). Copy says "kamu", "kata sandi", "merek" and "verifikasi dua
  langkah", without exclamation marks, greetings, arrow or tick characters, or claims nobody can check.
  Both surfaces set Plus Jakarta Sans in 400, 500 and 600. In the app each weight is a font family of its own
  (`mobile/lib/fonts.ts`, repeated in `mobile/tailwind.config.js`): `font-medium` sets the family, a `fontWeight` would
  draw the bold twice on Android, and `font-mono` and a weight class replace each other. The logo is the mark with the
  official OCEANMALL wordmark as an image, never typed text: `brand-logo.vue` on web, `brand-logo.tsx` in the app, both
  images written by `mobile/scripts/brand-assets.js`.
- **A buyer reads rupiah as `Rp104.000`, without a space:** `formatMoney()` in `resources/js/lib/money.ts` (web) and
  `mobile/lib/format.ts` (app), `App\Support\CustomerMoney::format()` in messages, mails and invoices. Shopper's
  `shopper_money_format()` writes "Rp 104.000": staff pages keep it, a text for a buyer never uses it.
- **One status per order, worded alike.** `resources/js/components/account/order-status-badge.vue` (web) and
  `orderStage()` in `mobile/lib/order-status.ts` (app) follow the order tabs of the two `OrderController`s: change all of
  them together. An unpaid cash on delivery order is "Diproses", never "Belum bayar" (lists send `is_cod`), and an order
  refunded without a cancellation is "Dana dikembalikan", in the "Dibatalkan" tab (`DashboardTest`,
  `mobile/__tests__/order-helpers.test.ts`).
- **Tighten a Shopper form through `App\Livewire\Shopper\SchemaFields::named()`, never by calling
  `$schema->getFlatFields()` yourself inside `form()`.** Listing the fields fixes their keys, and Filament
  names the schema (`form`) only after `form()` returned: the page then asks for `data.products` while the
  server knows `form.products`, so a searched select finds nothing, an upload fails and a hint action does
  nothing, with every Livewire test that sets `data.x` still green (`ShopperFormFieldKeysTest`; add each new
  override to it).
- **A rupiah amount typed as "25.000" is 25000: read it with `MoneyInput::read()` and check it BEFORE Filament's
  number cast.** A `->numeric()` field casts first, so its rules see 25 and it is saved as Rp 25 without an
  error. Price fields use `App\Livewire\Shopper\Forms\MoneyInput`; Shopper's plain number fields for coupon
  amounts are read and checked in our `DiscountForm::store()` (`DiscountAmountTest`), those of a collection's
  conditions in `CollectionRules::store()`, and a weight in grams ("1.500" was 1.5 gram, so freight was too low) in
  `PackageDimensions::readWeight()` (`ThousandsDotTest`). The browser's mask drops dots
  before the server sees them, so `MoneyInput` pastes "150000.00" as "150000,00", which is refused (it became
  15.000.000).
- **Errors go to Sentry without the buyer** (`config/sentry.php`, project `oceanmall-web` in `developer-hof`; no
  `SENTRY_LARAVEL_DSN`, nothing is sent, and tests never send). What Laravel reports goes there, so `ProviderBusy` and
  other `dontReport` exceptions do not. `App\Support\ErrorReport::clean()` writes a new event from a
  list of what may leave (first line of the message up to 500 characters, route, method, frames without arguments,
  chosen breadcrumb details), so what an SDK update adds stays home: add a detail there on purpose, never copy the
  event. `resources/js/lib/error-privacy.ts` keeps the same text rules in the browser, both tested on
  `tests/Fixtures/error-texts.json`: change them together, without a lookbehind in the TypeScript (iOS before 16.4 refuses
  the file). A provider's refusal quotes the buyer, and field names cannot say where (two lists of them leaked): a text
  ends where any sentence of a provider's answer begins (`App\Support\ProviderAnswers`, scoped, fed by Laravel's HTTP
  client; codes and references such as INVALID_API_KEY or an order number stay) and loses every word the visitor sent
  and every word that stood alone in an answer, whatever the field. The server's own log keeps the whole text. A name read
  from the database only is not recognised: **never put a buyer's name or address in an exception message**, nor in a
  JavaScript error; an order number is fine. Tracing, Sentry logs and log breadcrumbs are off on purpose (their URLs, SQL
  and context are not cleaned). The browser SDK is a
  chunk of its own, loaded after the page; `startErrorReports()` runs before `createInertiaApp()`, which loads the first
  page before it makes the app, or that page failing to load is never reported. `/cpanel` pages load none (`ErrorReportTest`,
  `tests/js/error-reports.test.mjs`). With `SENTRY_AUTH_TOKEN` the build sends source maps to Sentry and leaves none in
  `public/build`: no other plugin may write its own there (Workbox did), and the browser's `clean()` keeps `debug_meta`, by
  which Sentry finds them. The phone app reports to project `oceanmall-mobile` from release builds with
  `EXPO_PUBLIC_SENTRY_DSN` only (`mobile/lib/error-reports.ts`, same allowlist approach; an `ApiError` leaves as status and
  path only): `mobile/lib/error-privacy.ts` is a third copy of the text rules, and `mobile/__tests__/error-reports.test.ts`
  fails when it drifts from the web's (`mobile/README.md`, "Laporan error (Sentry)").
- **Test suite is green as of 2026-12-28 (3098 tests; on SQLite 35 are skipped: the race replays, which need PostgreSQL or MySQL, the MySQL-only tests and 1 PostgreSQL-only; on MySQL 8.4 with the race replays 2 are skipped; older notes: 3042 on 2026-12-27, 3024 on 2026-12-26, 2822 on 2026-12-25, 2349 on 2026-12-14, 2187 on 2026-12-13, 1364 on 2026-11-27, 1045 on 2026-11-25, 538 on 2026-11-18).**
  Fixtures that sell through Indonesian couriers call `$this->sellInRupiah()` (store default IDR): freight
  is offered only in the cart's currency, and Shopper's default without the setting is USD.
  `tests/Feature/E2E/VendorPackageTier/` runs every vendor module against each Komerce package tier
  (`applyTier()` presets: keyless, starter, delivery_only, qrisly_only, payment_and_qrisly, komship,
  quota_exhausted; HTTP faked by `Support/KomerceHttpFakeBuilder`): Tier1/Tier2 = features F1–F7 happy
  path / boundaries, Tier3 = cross-cutting, Tier4 = end-to-end purchases, Tier5 = adversarial
  regressions. The presets force `shopper.{payment,shipping}.provider` to null (auto-selection). Mobile
  pure helpers (`mobile/lib/*-helpers.ts`) have node tests: `cd mobile && npm test` (CI runs it).
  Tests use kebab-case Inertia page names
  (`settings/security`, `auth/confirm-password`), `first_name`/`last_name` profile fields, and
  `@example.com` addresses. The `email:rfc,dns` rule is skipped under `runningUnitTests()` because
  the DNS validator rejects reserved domains and needs network access.
- **IDR money handling is a vendor patch.** Shopper core treats IDR as a 2-decimal currency; the fix
  lives in `patches/shopper-core-idr-zero-decimal.patch`, applied by `cweagans/composer-patches` on
  `composer install`. Do NOT reintroduce `function_exists` helper overrides loaded before Composer
  (the old `bootstrap/pre_autoload.php`): Octane/FrankenPHP requires `vendor/autoload.php` directly
  and bypasses them. After bumping `shopper/core`, confirm the patch still applies.
- **An order's number comes from its own id; `sh_orders.number` is unique.** Shopper's
  `generate_number()` counts from the newest order it can read, so concurrent checkouts shared one
  number. `patches/shopper-cart-order-number-from-id.patch` makes `CreateOrderFromCartAction` insert
  the order with a placeholder and number it from its id in the same transaction (`-{id}`, then
  `-{id}R2` and on — or `-{id}R1` when truncating with a non-1 `start_sequence_from` or integer
  overflow — appended while the number is taken, every candidate cut to the column's 32 characters
  with the suffix whole so distinct ids can never alias under truncation; the id is always appended
  when sequence arithmetic overflows, `pad_string` is not `"0"`, `start_sequence_from < 1`, a
  multi-part separator is empty/numeric/contains `R`, or the number is longer than the column); the
  `2026_12_17_000100` migration adds a dedicated indexed `sh_orders.renumbered_from` column
  (independent of mutable `metadata` JSON so concurrent payment metadata writes can never erase it),
  locks each duplicate group in ascending id order (matching `SyncOrderToCsa`'s order-row lock before
  `firstOrCreate`), keeps a shared number on any duplicate that already owns its CSA sale
  `csa_sync_records.pos_reference` (otherwise the lowest id), and renumbers the rest
  (`{number}-{id}`, storing the exact original number in `renumbered_from`, matching with the
  column's own collation) before it adds the unique index. CSA retries always post the persisted
  `pos_reference` rather than recomputing from a mutated order number, and Biteship `referenceId()`
  keeps using `sh_orders.renumbered_from` so timeout retries match the original booking. Invoices
  issued under the old number still pay the renumbered order: Xendit's
  `XenditOrderPayment::belongsTo()` requires matching `metadata.order_id` for any `external_id`
  matching the old number or its `-{attempt}` retry format (including when that overlaps the new
  number) and refuses any invoice naming another order; Midtrans matches transaction references
  case-sensitively and its by-number fallback checks competing current normalized numbers before
  `renumbered_from` so neither static nor in-flight migration duplicates can miscredit an order;
  `ClaimBankTransfer::reference()` rejects generated references built from `renumbered_from` as well
  as `$order->number`; and signed invoice URLs bind to immutable order ids
  (`/orders/id/{order}/invoice/signed`) while legacy number-based signed invoice URLs reject shared
  numbers (`XenditRenumberedOrderTest`, `MidtransRenumberedOrderTest`, `CsaSyncFlowTest`,
  `BiteshipFulfillmentTest`, `BankMutationReuseTest`, `StandaloneAuditFixesTest`). Rolling deploy
  across `2026_12_17_000100` is NOT supported: deploy it in a maintenance window that drains old
  HTTP/Octane and queue workers before `migrate`, rebuilds route caches, and starts only updated
  workers (`docs/deployment.md`). Never number an order with `generate_number()` in code that can
  run concurrently (`OrderNumberTest`, `OrderNumberPostgresTest`).
- **Customer order URLs carry a random code, not the id.** Customer web order routes bind `{order:public_id}`
  (`sh_orders.public_id`, a UUID v4 string column, unique; set by the `creating` listener on
  `Shopper\Core\Models\Order` in `AppServiceProvider`, backfilled by `2026_12_22_000100`, which needs
  the same drained-worker window as `2026_12_17_000100`: an old release inserts orders without one).
  Pass the model (or `public_id`) to `route()`, never `$order->id`; the API, the order number and
  cpanel URLs keep their keys. A numeric `{order}` (mails, notifications, `tracking_url`, provider
  return URLs sent before) reaches `App\Http\Responses\CustomerRecordMissing` (`->missing()` on the
  account group and `checkout/success`): its owner is redirected to the code (302 GET, 307 otherwise,
  query kept), anyone else gets 404. Someone else's order, proof, return, parcel or address answers
  `abort(404)` like a missing one, in HTML and JSON (a ModelNotFoundException message would name the
  model): never 403 there. Look a proof, return, parcel or address up within its owner in the controller
  (`int` parameter), never by route binding: a binding's 404 skips Inertia, so its headers tell the two apart. `EnsureCpanelIsStaffOnly` and `DispatchShopper` run before `SubstituteBindings`
  (priority list), so a customer on `/cpanel/*` gets the same answer for any id. The signed invoice
  (`orders/id/{order}`) takes the code or, for links signed before it, the id, and looks the order up
  only after `signed`. `payment/return/mobile/{order}` reads no database. `/shop` and
  `/api/v1/catalog/products` take `?brand=` / `?category=` as a slug or an old id
  (`App\Support\CatalogFilter`: slug first; unknown or non-string = empty list, never cached) and
  `filters.*` echo the slug (`OrderLinkCodeTest`, `ForeignAndMissingRecordTest`, `CatalogPageCacheTest`).
- **Octane serves the storefront and the API, PHP-FPM serves `/cpanel` and `/livewire`** (production nginx,
  `docs/deployment.md`). Shopper and Livewire keep state in the application container that Octane copies for each request:
  the admin menu was empty on a worker's first page and gained badges on each later one (`App\Support\RequestSidebarManager`,
  `SidebarIsolationTest`), and after some component updates the order detail's hook panels answer an update without `html`
  (cause not found). Never move the panel to Octane before that is solved. Compare a page on Octane with the same page on
  PHP-FPM over several visits: a status code shows neither fault. Reload with `POST /frankenphp/workers/restart` on the
  admin port, never `octane:reload` (503s on FrankenPHP 1.13 and 1.14).
- **Run the suite with `php -d memory_limit=1G vendor/bin/phpunit`.** At the default 128M the run
  dies with a Blade/icon-manifest memory exhaustion around the Auth tests (pre-existing).
- **Checkout quotes go through the Shopper shipping drivers.** `FetchDeliveryRates` asks every
  configured real-time driver for the carriers it owns (`carriers.driver`), passing destination id /
  pin point / warehouse / item value in the neutral `App\Shipping\ShippingQuoteContext`. With NO
  provider configured it uses Shopper's zone options; when a configured provider returns nothing
  (quota, outage, no origin) checkout shows no courier plus a hint, as before the refactor, unless
  `SHIPPING_FALLBACK_TO_ZONE_OPTIONS=true` (`SHIPPING_COMBINE_ZONE_OPTIONS=true` always offers manual
  carriers' zone options next to provider quotes, also when the provider answers nothing). A driver says why it
  quoted nothing with `ShippingQuoteContext::markFailure()`: `QUOTA`, `UNAVAILABLE` (outage: "try again") or
  `SETUP` (the store's own setup, e.g. a warehouse without the pin point Komerce Delivery needs: the hint tells
  the shopper to contact the store, never to retry; API `shipping_rates_failure.reason = setup`). Staff see such
  warehouses (`App\Shipping\WarehousePinPoints`: a selling driver `RequiresCoordinates` and the warehouse has
  no latitude / longitude) on the cpanel dashboard, on the location form and in `providers:status`
  (`F3WarehouseWithoutPinPointTest`). **The location form's latitude / longitude are text fields, never
  `->numeric()`:** a browser number field hands the server an empty value for text it cannot read (Safari,
  Firefox) or rewrites it (Chrome glues a pasted "lat, long" into one number), and the form then saved an
  empty or wrong pin point and said "saved". `App\Shipping\PinPointInput` reads what was typed (decimal
  comma, a "lat, long" pair pasted from a map into either field) on blur and again in `store()`; anything
  else is refused in its field, and one coordinate without the other too. The form renders our
  `livewire/shopper/inventory-form` view, not Shopper's: its save button also carried `wire:click="store"`,
  so every save ran twice and a form the browser refused to submit was saved all the same
  (`PinPointInputTest`, `InventoryRajaOngkirOriginTest`). Driver switches `shopper.{shipping,payment}.drivers.{code}.enabled`
  follow Shopper's rule (missing = off, parsed as bool: `App\Support\OperatorSwitch`). The
  `2026_11_18_000100`–`000400` migrations are expand-only (rolling-deploy safe at the schema level; swap
  ALL queue workers at once): `000100` COPIES `sh_inventories.rajaongkir_origin_id` into
  `inventory_shipping_origins` and keeps the column for the previous release. Current code never
  reads or writes that column (only an explicitly set, dirty `rajaongkir_origin_id` model attribute
  is mapped by `InventoryObserver`); a later contract release drops it (README "Upgrading to
  provider-neutral shipping"). Komerce Delivery is preferred over
  RajaOngkir Cost because `RajaOngkirDriver` *DelegatesQuotes* to `komerce`
  (`ShippingCapabilities::quoteChains()`), not because of an if/else in checkout. The Delivery tariff
  (`GET /tariff/api/v1/calculate`, needs warehouse + destination pin points and `item_value > 0`) is
  `KomerceShippingDriver::calculateRates()`; the selected row is persisted with
  `provider=shipping_delivery` so Store Order (`App\Integrations\Komerce\Services\KomerceDeliveryFulfillment`,
  reached via `FulfillsShipments`) reuses it without re-quoting.
- **One payment provider and one shipping provider sell at a time.** `App\Support\ActiveProvider` picks
  the provider family per section: the cpanel DB setting `active_{payment,shipping}_provider`
  (written by the Settings › Payment methods / Carriers switch; once written it wins over env and the
  switch offers no way back to auto-selection), else config `shopper.{payment,shipping}.provider`
  (`PAYMENT_PROVIDER` / `SHIPPING_PROVIDER`, `none` = no provider), else the first registered driver
  whose switch is on and `isConfigured()`. `rajaongkir` + `komerce` shipping are ONE family
  (`ShippingCapabilities::providerFamily()`). `OperatorSwitch::on()` = switch on AND selected: it gates
  SELLING (payment method lists, quote chains, destination driver, carrier sync, carrier display,
  the COD rule of PaymentMethodSeeder, place-order via SelectedShipmentRates::coverPlan). Seeders do NOT
  bake the selection into is_enabled: rows of a standby provider stay enabled and are hidden on read. `OperatorSwitch::switchedOn()` = the switch alone: it gates SERVICING orders a previous
  provider already holds (webhook middlewares, `PaymentMethodCatalog::driverServiceable()` in
  `orders:expire-unpaid`, `ShippingCapabilities::serviceable()` behind `fulfillerFor*`, `trackerFor`,
  `forShipmentSupporting`, `whereFulfillable`, and the fulfil / tracking schedules). Never put the
  selection into a driver's `isConfigured()` or a webhook gate: paid callbacks of issued invoices
  would be acknowledged and dropped. `php artisan providers:status` prints the result. An explicitly
  named provider without a key is not replaced by another one. Tests that need a second provider next
  to the selected one must set `shopper.*.provider` explicitly.
- **One primary destination vocabulary.** An address stores one `destination_id` +
  `destination_driver` (`App\Shipping\AddressDestination`; legacy `rajaongkir_*` keys are still read
  as a fallback) picked from the first configured `ResolvesDestinations` driver
  (`ShippingCapabilities::destinationDriver()`). A second configured `ResolvesDestinations` driver
  gets the id its own search finds for the address's exact 5-digit postal code
  (`ShippingQuoteContext::destinationId()` → `secondaryDestination()`), and quotes nothing without a
  match (searched by postal code, then the address city/label; cached per driver+region 30 d / 1 d on a miss); the primary driver never guesses. Per-driver picked destinations are not supported. Old app builds without a destination driver get address-book regions from `/api/v1/checkout/destinations` (`AddressBookDestinations`) and a `text:` legacy id on addresses (never stored).
- **Courier and payment lists come from the providers, not from config.** `php artisan
  shipping:sync-carriers` (alias `komerce:sync-carriers`, scheduled daily) runs every configured
  driver that `SyncsCarriers`; the RajaOngkir driver probes Komerce Delivery (and RajaOngkir Cost for
  information) for the warehouse → reference route (`komerce.sync.*`) and enables the couriers
  Delivery offers. It only touches carriers with `driver=rajaongkir` and keys them by
  `metadata.courier_code`. Generic lifecycle commands: `shipping:fulfill-paid`,
  `shipping:refresh-tracking`, `orders:expire-unpaid` (old `komerce:*` names are aliases); with no
  provider configured they, and their schedules, do nothing (except that `orders:expire-unpaid` still
  cancels, locally and 24 h past their stored expiry, unpaid orders of a switched-off / keyless driver).
  `RAJAONGKIR_COURIERS` is an optional override and should stay empty. Payment methods in the footer/checkout are matched against the
  official Komerce catalog (`GET /api/v1/user/methods`) and use its `display_name`/`logo_url`;
  `channel_code` in `sh_payment_methods` metadata must equal the catalog `bank_code` (e.g. `BRI`).
- **Plan tier is detected at runtime, never configured.** `App\Integrations\Komerce\Support\KomerceCapabilities`
  learns entitlements from the APIs (2xx = entitled, "Invalid API key" 400/401/403 = not on the
  plan), counts Shipping Cost requests per WIB day, remembers 429/"limit" answers until midnight,
  and infers the tier (starter / pro / komship). `php artisan komerce:capabilities` probes and
  prints it (scheduled 00:05, before `shipping:sync-carriers`); every real API response is also
  observed passively via `UsesKomerceHttp`, so a rejected product switches off within one call.
  `App\Integrations\Komerce\Komerce::*Enabled()` (module-internal; the old global
  `komerce_*_enabled()` helpers are gone) = key configured AND entitled. Reads are memoised per
  request/job, but every write (`observe()`/`touch()`) re-reads the cache and rewrites only that
  product's entry under a short `Cache::lock`, so a concurrent 429 / "not entitled" verdict is never
  erased by a stale memo; the daily counter uses atomic `Cache::add` + `increment`.
- **The store's Komerce account is on the Enterprise plan** (owner, 2026-12-25): Shipping Cost, Shipping
  Delivery and Payment. An older note here said "free Starter plan, no Delivery API in production"; that is
  not true any more. Never state the plan from a note: `php artisan komerce:capabilities` asks the APIs. On
  the sandbox keys it finds all three products and infers `komship` (no daily quota); the production keys
  were not probed from a development machine, and Payment sells for real only once Komerce approved Live mode
  (`docs/official-contracts/README.md`). A key without Delivery still degrades by
  `Komerce::shippingDeliveryEnabled()`: checkout quotes via RajaOngkir Cost (cached 12 h per route+weight),
  destination searches are cached 30 days, `shipping:sync-carriers` enables whatever Cost quotes, and cpanel
  falls back to Shopper's manual AWB entry (`CreateShippingLabel::save()` → `parent::save()`), with tracking
  via Cost `track/waybill`. The `komerce` cpanel card renders for orders shipped (or quoted) through a
  Komerce driver (`rajaongkir` or `komerce`), so it also shows without Delivery; Delivery-only buttons
  inside it stay hidden then.
- **Start every provider request with `App\Support\ProviderGate::http('<service>')`, never with `Http::`**
  (`ProviderGateTest` scans `app/`; commands excepted). A web worker waiting for a provider serves nobody
  else: 40 searches against a dead courier API took the home page from 793 to 1 request/s. For page and API
  requests at most `PROVIDER_MAX_WAITING` (5) wait per service and twice that over all services; the next is
  refused at once with `ProviderBusy`, a `ConnectException` that counts as never sent
  (`ProviderRequestFailure::notSent()`) and is recognised by its text (`ProviderBusy::causedBy()`), because
  Shopper's `apiError()` keeps nothing else: such errors are not reported, one warning a minute is. Its text
  must never look like a quota ("limit", "too many", "429"). Reads wait `PROVIDER_READ_SECONDS` (10) per
  request and service; a POST that only reads says so with the `ProviderGate::READS` option; writes keep their
  provider's timeout, as a cut-off write has an unknown outcome. Webhook routes (`webhooks.*`), queue workers
  and commands are never limited. Name services by what they answer, not by host: Komerce's tariffs and
  payments share one host. It is no global HTTP middleware because Inertia SSR uses the same client. Workers
  and the cap belong together (`docs/deployment.md`, "Jumlah Worker Web dan Provider yang Lambat").
  A refusal is never an answer: cache no miss, "unavailable" or quota from it (`ProviderBusy::causedBy()`), and
  hand a write nobody would repeat to the queue, which the gate does not limit (`CancelShipmentBooking`).
- **Mobile QA on sandbox.** On our runs the sandbox payment page could not be completed (Komerce's
  docs describe a "Simulate Payment" button on it; not re-checked since) and webhooks cannot reach a
  laptop: `php artisan komerce:simulate-payment ORD-...` (local env + sandbox host only) marks an order
  paid through the real `MarkOrderPaidFromKomerce` path (which hands over to the neutral
  `App\Actions\Orders\MarkOrderPaid` and Shopper's `OrderPaid`). Paid orders need `queue:listen` to reach
  Delivery. Tester checklist and accounts: `mobile/TESTING.md`. Metro without watchman can miss newly
  created files ("Unable to resolve module") — restart with `npx expo start -c`.
- **Komerce is a self-contained module: `app/Integrations/Komerce/**`.** `KomerceServiceProvider`
  (listed in `bootstrap/providers.php`) owns everything Komerce: config merge (the ONLY credential
  source is `app/Integrations/Komerce/config/komerce.php`, key `komerce.*`; publish with
  `vendor:publish --tag=komerce-config`), `Payment::extend('komerce')`, `Shipping::extend('rajaongkir'|'komerce')`,
  the `komerce` cpanel addon, webhook routes (`routes/webhooks.php`, names/URLs `webhooks.komerce.*`
  unchanged), the `komerce:capabilities` / `komerce:uat` / `komerce:simulate-payment` commands, the
  00:05 schedule, views (`komerce::`), carrier/payment logo sources, scoped contexts, its payment
  method seeder (`PaymentMethodSeeder::extend`) and the critical log level for paid-after-cancel.
  `config/shopper/{payment,shipping}.php` keep only `enabled` for its drivers. Generic code
  (AppServiceProvider, routes/*.php, controllers, actions) must NEVER import `App\Integrations\Komerce`
  — `tests/Feature/Komerce/KomerceModuleTest.php` enforces it. Removing the provider line + folder
  leaves a pure-Shopper store (manual payment, zone shipping options, manual AWB). New providers go
  in their own `app/Integrations/<Name>` module; see README "Adding a payment/shipping provider".
- **Payment/shipping (Komerce / RajaOngkir).** Full checkout needs sandbox creds
  (`KOMERCE_PAYMENT_API_KEY`, `KOMERCE_SHIPPING_*_API_KEY`, `KOMERCE_WEBHOOK_SECRET`; base URLs stay
  commented in `.env.example` so outside production they default to sandbox and in production they
  must be set). Storefront browsing, cart, checkout (manual payment + zone shipping options) and the
  admin panel work without them — see README "Running without Komerce". Stripe stays disabled
  (`PAYMENT_STRIPE_ENABLED=false`).
