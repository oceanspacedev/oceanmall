<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Facades\DB;
use LogicException;
use Shopper\Cart\Models\Cart;
use WeakMap;

/**
 * The one point where writes to a cart line up.
 *
 * The invariant: every cart write, and every cart read that answers with a
 * cart's content, resolves the cart (or creates it), holds it, checks it
 * again as held (still its owner's: the customer, the guest token or the
 * browser session; still open), then writes or serializes, in one
 * transaction (CartOwner::write() and CartOwner::read()). A read that
 * writes nothing may instead read the owner, coupon and lines from one
 * snapshot without a lock (CartOwner::snapshot()), and a read of the
 * signed-in customer's own cart skips the cart lock (that cart never
 * changes hands; page loads wait for no order) and, while the cart exists,
 * the customer's lock too: only a read that creates the cart holds the
 * owner. A guest cart is created holding its owner key, before any lookup
 * of it. A write that finds its cart ordered once it holds it writes
 * nothing and answers CartGone::ordered() (app 409; web, the cart page
 * with the `cart` error), whichever route asked.
 *
 * Global lock order (PostgreSQL deadlocks):
 *
 *   0. the customer's users row (holdCustomer(), FOR NO KEY UPDATE; on
 *      MySQL and MariaDB the customer's row of cart_owner_locks, and the
 *      users row only read), where a transaction writes, picks, creates or
 *      deletes the customer's carts;
 *   1. the owner key of a guest cart (holdGuestToken(), holdBrowserSession(),
 *      a transaction-scoped advisory lock; on MySQL and MariaDB the key's
 *      row of cart_owner_locks), where a transaction looks a guest's cart up
 *      to write it or create it;
 *   2. the cart row (hold(), FOR UPDATE); a transaction that holds several
 *      carts holds them in id order (a login merge, Buy Now,
 *      holdCustomerCarts());
 *   3. discount rows (CreateOrder FOR UPDATE, ApplyCartCoupon FOR SHARE);
 *   4. the cart's own rows: cart_checkouts, lines, adjustments, tax lines,
 *      addresses (in any order: no other writer reaches them without step 2);
 *   5. stock rows (StockLock: products by id, then variants by id);
 *   6. order and payment rows.
 *
 * Steps 0 and 1 are never taken once a cart is held (an owner key after a
 * cart closes a cycle with Buy Now, which holds the key and waits for the
 * cart): this process refuses it (LogicException, guardPrefix()). It notes
 * what each transaction and savepoint holds as PostgreSQL keeps it: a
 * savepoint's locks stay with the transaction once it commits and go when
 * it rolls back (record(), heldFrames()). A second writer on the same cart
 * waits at step 2 holding at most its owner, so it never holds a row the
 * first one needs. Shopper's CreateOrderFromCartAction locks the cart row
 * again later in the order transaction, which a transaction that already
 * holds it passes straight through.
 *
 * The paths, and how each keeps the invariant:
 *
 *   Web storefront (CartOwner::web(): the customer, or the browser session
 *   for a guest; the session's guest cart is also found by its session key,
 *   which counts only while the session is a live guest session in the
 *   session store: BrowserSession, checked once the key is held)
 *   - first add, add (AddToCart, cartSession()): owner held, the guest's
 *     session checked live, cart resolved or created, held, checked, line
 *     written, session bound, one transaction; a refused add rolls a new
 *     cart back, and an add whose session a login ended before it held the
 *     key writes nothing (CartChanged::sessionEnded());
 *   - line quantity, line removal, empty cart, coupon on / off, country
 *     switch (Shop\CartController, CartCouponController, ZoneController):
 *     CartOwner::write(), the page's cart (WebCart::confirmShown()) checked
 *     as held;
 *   - cart page (Shop\CartController::index()): CartOwner::read(), cleaned
 *     and loaded in it; a guest cart as held, the customer's own cart
 *     unlocked (it never changes hands, and a page load waits for no order);
 *   - header badge (HandleInertiaRequests): CartOwner::snapshot(), one
 *     snapshot, no lock, the owner checked before and after the count;
 *   - checkout page (Shop\CheckoutController::index()): the cart resolved,
 *     cleaned and priced in CartOwner::read() (a customer's cart never
 *     changes owner, so quotes read after it stay the customer's);
 *     address save (SaveCheckoutAddress: customer, cart, CartOwner check as
 *     held); courier pick (CartCheckout compare-and-set on the revision,
 *     which every owner change moves on: forgetDelivery()); place order and
 *     a card's return (CreateOrder::hold(): buyer, cart, owner checked as
 *     held, a guest cart taken for the buyer);
 *   - login (the Login listener, CustomerCart::mergeSessionCart()):
 *     customer, then the browser session the request loaded from the store
 *     (CartOwner::loadedSessionKey(): its id before Laravel gave the session
 *     a new id and destroyed this one, which happens before Login; none
 *     when the store held no session for the cookie), then the session's
 *     open cart, else the guest cart created under that key (a first add
 *     of another tab, committed after the login read the session or waited
 *     for at the key); then the merge below. An add that holds the key
 *     after the login destroyed its session writes nothing (above);
 *   - payment confirmation pre-checks (Shop\CheckoutController::
 *     livePurchase()) and a quote asked without a goods value
 *     (FetchDeliveryRates::cartItemValue(), reached by no request path):
 *     unlocked reads of the session's cart that write nothing and show
 *     nothing; the order holds the cart and checks it again as held.
 *
 *   App API (CartOwner::app(): the customer, or the X-Cart-Token for a guest)
 *   - GET /cart, add, line quantity, line removal, empty cart, coupon on /
 *     off (Api\V1\CartController): CartOwner::write() or read(), the
 *     answer serialized inside; a screen's cart (ShownCart) is checked as
 *     held; a guest cart a login adopted while the write waited is refused
 *     (409, CartChanged), never written as the account's; a signed-in
 *     write merges the device's guest cart (its X-Cart-Token) into the
 *     account's in the write's transaction, customer then carts in id
 *     order, so a refused write merges nothing; a signed-in GET /cart
 *     merges it first (CustomerCart::absorbGuest(), its own transaction:
 *     customer, carts) only when the token still has a guest cart, and
 *     its read holds the customer only to create the cart;
 *   - GET /cart?read_only=1: CartOwner::snapshot(), owner, coupon and lines
 *     from one snapshot, the owner checked before and after the answer;
 *   - Buy Now (BuyNow): customer, token, carts in id order, absorb, replace,
 *     answer, one transaction;
 *   - checkout read (CartOwner::read() with create: no lock while the
 *     customer's cart exists, the customer held to create it), address
 *     save, courier pick, place order (Api\V1\CheckoutController): as on
 *     web, for the customer;
 *   - login and register (AuthController), a signed-in request with a guest
 *     token: CustomerCart::merge(), customer then both carts in id order,
 *     each read again as held (the guest cart still a guest's, open), lines
 *     and coupon moved, one transaction per attempt.
 *
 *   Neither (no owner: the cart is gone for everyone)
 *   - carts:prune: one cart per transaction, held, still abandoned, deleted;
 *   - account deletion (DeleteCustomerAccount): customer, every cart of the
 *     customer in id order, then their rows.
 */
final class CartLock
{
    /** The advisory lock space of owner keys (holdGuestToken(), holdBrowserSession()); the key's hash is the key within it. */
    private const int OWNER_KEY_LOCK = 41_001;

    /**
     * How many rows of cart_owner_locks the customers share, and how many
     * the owner keys (MySQL, MariaDB: holdRow()). The migration that fills
     * the table inserts twice as many; raise it only with a migration that
     * inserts the rows added.
     */
    public const int OWNER_LOCK_ROWS = 65_536;

    /**
     * What this process holds, by the transaction or savepoint that took it
     * (Laravel's record of it): the guard of the order above. A frame counts
     * while its record is open or committed into a transaction still open
     * (PostgreSQL keeps a released savepoint's locks in the transaction
     * around it); a savepoint rolled back drops its record, and PostgreSQL
     * its locks, with it. InnoDB keeps the row locks of a savepoint rolled
     * back until the transaction ends: it then holds more than is recorded
     * here, never less.
     *
     * @var WeakMap<DatabaseTransactionRecord, array{customers: array<int, true>, keys: array<string, true>, carts: bool}>|null
     */
    private static ?WeakMap $frames = null;

    /**
     * Holds the customer's users row until the transaction ends, before any
     * owner key and any cart: the customer's carts are written, picked,
     * created or deleted by one transaction at a time. FOR NO KEY UPDATE on
     * PostgreSQL, so an order written for the customer (its foreign key
     * takes KEY SHARE) never waits for it.
     *
     * MySQL and MariaDB have no such lock, and there the users row is not
     * locked at all: a foreign key reads it with a shared lock, which waits
     * for an exclusive one and makes an exclusive one wait. FOR UPDATE here
     * deadlocked (error 1213) with an order that holds its cart and then
     * writes a row for the customer, while the cart write holds the customer
     * and waits for that cart. A shared lock here closed the same circle
     * through any update of the account waiting in between (a login's
     * remember token): the cart write waits for the order's cart, the order
     * for its shared lock behind the update, the update for the cart write.
     * So the holders wait for each other at the customer's row of
     * cart_owner_locks (holdRow()), DeleteCustomerAccount among them, and
     * the users row is read once that row is held: a customer deleted
     * meanwhile is gone by then. What is not waited for there, unlike on
     * PostgreSQL: an update of the account, and a deletion that does not
     * hold the customer first (none exists; a row written for the customer
     * after one would fail its foreign key).
     *
     * @throws CustomerGone The account was deleted meanwhile
     */
    public static function holdCustomer(User $user): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('CartLock::holdCustomer() runs inside the transaction it serializes.');
        }

        $id = (int) $user->getKey();

        if (! self::holds('customers', $id)) {
            self::guardPrefix('the customer', keys: true);
        }

        $row = $user->newQueryWithoutScopes()->whereKey($user->getKey());

        if (self::locksRowsOnly()) {
            self::holdRow($id % self::OWNER_LOCK_ROWS);
        } else {
            $row->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true);
        }

        $held = $row->value($user->getKeyName());

        // Deleted while this waited (DeleteCustomerAccount holds it first):
        // nothing is picked, created or adopted for an account that is gone.
        if ($held === null) {
            throw new CustomerGone;
        }

        self::record('customers', $id);
    }

    /**
     * Holds the guest token (X-Cart-Token) until the transaction ends,
     * after the customer (if any) and before any cart: one transaction at a
     * time looks the token's open guest cart up and creates it when there
     * is none, so two first writes (Buy Now and an add) never each create
     * one. A row lock cannot do this, since there is no row yet; a unique
     * index cannot either, since carts the old race left may already share
     * a token. The token (a UUID) is the key, as in the release before.
     */
    public static function holdGuestToken(string $token): void
    {
        self::holdOwnerKey($token);
    }

    /**
     * Holds a web guest's browser session (its session key,
     * CartOwner::sessionKey()) until the transaction ends, before any cart:
     * two first adds of one session wait for each other there, and the
     * second finds the cart the first created (by its session key) instead
     * of creating another one the session would forget.
     */
    public static function holdBrowserSession(string $sessionKey): void
    {
        self::holdOwnerKey('session:'.$sessionKey);
    }

    /**
     * Holds every cart of the customer, open or ordered, in id order, right
     * after the customer (holdCustomer()) and before any row a cart owns:
     * an address save, a coupon or an order holds its cart before its
     * address and lines, so a deletion that reached those rows first would
     * wait for the cart while the other waited for them.
     *
     * @return list<int> The ids of the carts held
     */
    public static function holdCustomerCarts(User $user): array
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('CartLock::holdCustomerCarts() runs inside the transaction it serializes.');
        }

        $ids = Cart::query()
            ->where('customer_id', $user->getKey())
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        self::record('carts', true);

        return $ids;
    }

    /**
     * Holds the cart row until the transaction ends. Call it before any row
     * the cart owns.
     *
     * @throws CartGone The cart was deleted meanwhile (an account deletion
     *                  or the prune committed while this waited): the write
     *                  stops before it touches a row the cart owned
     */
    public static function hold(Cart $cart): void
    {
        if (! self::holdIfPresent($cart)) {
            throw new CartGone;
        }
    }

    /**
     * hold() for a transaction that decides itself what a cart gone
     * meanwhile means (the login merge, the country switch, the prune).
     *
     * @return bool Whether the cart is still there
     */
    public static function holdIfPresent(Cart $cart): bool
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('CartLock::hold() runs inside the transaction it serializes.');
        }

        $present = $cart->newQuery()->whereKey($cart->getKey())->lockForUpdate()->value($cart->getKeyName()) !== null;
        self::record('carts', true);

        return $present;
    }

    private static function holdOwnerKey(string $key): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('An owner key is held inside the transaction it serializes.');
        }

        if (self::holds('keys', $key)) {
            return;
        }

        self::guardPrefix('an owner key', keys: false);

        if (DB::getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(?, hashtext(?))', [self::OWNER_KEY_LOCK, $key]);
        } elseif (self::locksRowsOnly()) {
            // Masked: crc32() is negative for half the keys where PHP's integers have 32 bits.
            self::holdRow(self::OWNER_LOCK_ROWS + (crc32($key) & 0x7FFFFFFF) % self::OWNER_LOCK_ROWS);
        }

        self::record('keys', $key);
    }

    /**
     * Whether the only lock the database ends with the transaction is a
     * row's, and a row's lock is shared or exclusive (MySQL, MariaDB).
     */
    private static function locksRowsOnly(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }

    /**
     * Holds a row of cart_owner_locks until the transaction ends, as
     * PostgreSQL's advisory lock holds the hash of a key: a customer's is
     * the customer id modulo OWNER_LOCK_ROWS, an owner key's that many
     * rows further on, at its CRC-32 (31 bits of it) modulo OWNER_LOCK_ROWS.
     * Two owners that share a row wait for each other for nothing, and no
     * more: a transaction holds one customer, then one owner key.
     *
     * The rows are there since the migration, and locked, never written:
     * a transaction that inserted its row and rolled back would leave the
     * transactions waiting for that row in a deadlock (1213). A row that is
     * missing all the same (a table emptied by hand) is inserted, which
     * holds it too. GET_LOCK() is no substitute: it outlives the transaction
     * on a connection Octane keeps open, and InnoDB's deadlock detection
     * does not see it.
     */
    private static function holdRow(int $row): void
    {
        if (DB::table('cart_owner_locks')->where('id', $row)->lockForUpdate()->value('id') === null) {
            DB::table('cart_owner_locks')->upsert([['id' => $row]], ['id'], ['id']);
        }
    }

    /**
     * Refuses to take a step of the global order after a later one: an
     * owner key once a cart is held, the customer once an owner key or a
     * cart is held (another customer's, or the first one).
     */
    private static function guardPrefix(string $what, bool $keys): void
    {
        foreach (self::heldFrames() as $held) {
            if ($held['carts'] || ($keys && $held['keys'] !== [])) {
                throw new LogicException("CartLock: {$what} is held before any cart".($keys ? ' and any owner key' : '').' (the global lock order), never after.');
            }
        }
    }

    /**
     * @param  'customers'|'keys'|'carts'  $kind
     */
    private static function holds(string $kind, int|string $id): bool
    {
        foreach (self::heldFrames() as $held) {
            if (isset($held[$kind][$id])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Notes what the innermost transaction or savepoint now holds. Nothing
     * is noted outside a transaction Laravel runs callbacks for (the one the
     * test suite wraps every test in).
     *
     * @param  'customers'|'keys'|'carts'  $kind
     */
    private static function record(string $kind, int|string|bool $id): void
    {
        $connection = DB::connection()->getName();
        $current = self::transactions()->callbackApplicableTransactions()->last(
            static fn (DatabaseTransactionRecord $record): bool => $record->connection === $connection,
        );

        if (! $current instanceof DatabaseTransactionRecord) {
            return;
        }

        self::$frames ??= new WeakMap;
        $frame = self::$frames[$current] ?? ['customers' => [], 'keys' => [], 'carts' => false];

        if ($kind === 'carts') {
            $frame['carts'] = true;
        } else {
            $frame[$kind][$id] = true;
        }

        self::$frames[$current] = $frame;
    }

    /**
     * The frames of the connection's transaction and of its savepoints
     * that still hold their locks: open, or committed into it (released).
     *
     * @return list<array{customers: array<int, true>, keys: array<string, true>, carts: bool}>
     */
    private static function heldFrames(): array
    {
        if (self::$frames === null) {
            return [];
        }

        $connection = DB::connection()->getName();
        $manager = self::transactions();
        $held = [];

        foreach ([...$manager->callbackApplicableTransactions(), ...$manager->getCommittedTransactions()] as $record) {
            if ($record->connection === $connection && isset(self::$frames[$record])) {
                $held[] = self::$frames[$record];
            }
        }

        return $held;
    }

    private static function transactions(): DatabaseTransactionsManager
    {
        return app('db.transactions');
    }
}
