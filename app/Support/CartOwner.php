<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Models\Cart;

/**
 * Who a request acts for on a cart, and the one way a request reaches the
 * cart it acts on (CartLock lists the paths):
 *
 *   - a customer: the carts whose customer_id is the customer's; the open
 *     one is CustomerCart::open();
 *   - an app guest: the open guest cart whose metadata names the
 *     X-Cart-Token (CustomerCart::findGuest());
 *   - a web guest: the open cart the browser session holds (Shopper's
 *     CartSessionManager), else the open guest cart created for the session
 *     (metadata session_key, sessionKey(): a keyed hash, since the session
 *     id itself is a credential). The key counts only while its session is
 *     a live guest session in the session store (BrowserSession): a write
 *     that holds it checks that first (hold()).
 *
 * A signed-in browser session acts for the customer, and on a guest cart
 * the session still holds (WebCart). A signed-in app request may name the
 * device's guest token too: a write merges that guest cart into the
 * account's first, in the write's transaction (absorbing()).
 *
 * write() resolves the cart, holds it (CartLock), reads it again and checks
 * it is still the owner's and open, then hands it over, all in one
 * transaction; a refusal of the write (refuse()) rolls all of it back. read()
 * does the same for a read that may clean the cart
 * (a customer's own cart unlocked: it never changes hands), and snapshot()
 * for a read that writes nothing, from one snapshot without a lock: what
 * the request writes, and the answer it serializes from the cart, belong to
 * the owner the request named. A guest cart a login adopted while the
 * request waited is the account's: a write refuses it (CartChanged, 409), a
 * read shows the owner's cart as it is now. A cart ordered while a write
 * waited is refused the same way for every caller (CartGone::ordered()).
 */
final readonly class CartOwner
{
    /** How often read() looks the owner's cart up again after the one it found changed hands, was ordered or deleted. */
    private const int READ_ATTEMPTS = 3;

    private function __construct(
        private ?User $user,
        private ?string $guestToken = null,
        private ?string $sessionKey = null,
        private ?int $sessionCartId = null,
        private ?string $absorbToken = null,
        private ?string $sessionId = null,
    ) {}

    /**
     * The app's: the signed-in customer, else the device's guest token;
     * null without either.
     *
     * @param  bool  $absorb  A signed-in write merges the device's guest cart (the token's) into the customer's first, in the write's transaction (absorbing())
     */
    public static function app(?User $user, ?string $guestToken, bool $absorb = false): ?self
    {
        return match (true) {
            $user instanceof User => new self($user, absorbToken: $absorb && is_string($guestToken) && $guestToken !== '' ? $guestToken : null),
            is_string($guestToken) && $guestToken !== '' => new self(null, guestToken: $guestToken),
            default => null,
        };
    }

    /**
     * The web session's: the signed-in customer or the guest, with the cart
     * the session holds.
     */
    public static function web(): self
    {
        $user = auth()->user();
        $session = session();
        $held = $session->get((string) config('shopper.cart.session.key', 'shopper_cart'));
        $id = $session->getId();

        return new self(
            $user instanceof User ? $user : null,
            sessionKey: self::sessionKey($id),
            sessionCartId: is_numeric($held) ? (int) $held : null,
            sessionId: $id,
        );
    }

    /**
     * What a web guest cart stores (metadata session_key) and the browser
     * session's owner key (CartLock::holdBrowserSession()) are made of.
     */
    public static function sessionKey(string $sessionId): string
    {
        return hash_hmac('sha256', 'cart-session|'.$sessionId, (string) config('app.key'));
    }

    /**
     * The owner key of the browser session this request loaded, as the
     * store held it when the request began: the session a login came with.
     * SessionGuard gives the session a new id (and destroys this one) before
     * it fires Login, while the browser's other tabs still send this one: a
     * first add in one of them created and holds its cart under this key.
     * Null when the store held no session for what the browser sent (none
     * sent, expired, evicted, ended in another tab: App\Http\Middleware\StartSession
     * gave the session a new id), so nothing named by the key of a session
     * that was not live is taken up (BrowserSession::loadedId()).
     */
    public static function loadedSessionKey(): ?string
    {
        $id = BrowserSession::loadedId();

        return $id === null ? null : self::sessionKey($id);
    }

    /**
     * Ends a write() callback with $answer as the write's answer, once the
     * write's transaction rolled back: a refusal commits nothing the write
     * did before it (the device's guest cart merged in: absorbing(), a cart
     * created for the write, a coupon or a line the callback wrote).
     *
     * @throws CartWriteRefused
     */
    public static function refuse(mixed $answer): never
    {
        throw new CartWriteRefused($answer);
    }

    /**
     * Runs $use on the owner's open cart in one transaction: the owner held
     * (the customer, the guest token or the browser session: CartLock steps
     * 0 and 1), the device's guest cart merged in (absorbing()), its cart
     * looked up, or created with $create when it has none, held, read again
     * and checked (still the owner's, still open). $use writes and builds
     * its answer from the cart as held; a throw rolls everything back, the
     * merge and a cart created here included, and so does a refusal
     * (refuse()), whose answer write() returns. A web cart is bound to the
     * session once $use returns.
     *
     * @template T
     *
     * @param  Closure(Cart|null): T  $use  Null: the owner has no open cart, and $create is null
     * @param  array{currency_code?: string, channel_id?: int, zone_id?: int}|null  $create  The zone, currency and channel of a cart created here (CustomerCart::create()); null: none is created
     * @return T
     *
     * @throws CartChanged The cart the owner named changed hands while this waited (a login adopted the guest cart), or the web guest's browser session ended before this held it (CartChanged::sessionEnded())
     * @throws CartGone It was ordered (CartGone::ordered()) or deleted while this waited
     * @throws CustomerGone
     */
    public function write(Closure $use, ?array $create = null): mixed
    {
        try {
            return $this->writeOnce($use, $create);
        } catch (CartWriteRefused $refused) {
            return $refused->answer;
        }
    }

    /**
     * @template T
     *
     * @param  Closure(Cart|null): T  $use
     * @param  array{currency_code?: string, channel_id?: int, zone_id?: int}|null  $create
     * @return T
     */
    private function writeOnce(Closure $use, ?array $create): mixed
    {
        return DB::transaction(function () use ($use, $create): mixed {
            $this->hold();
            $this->absorbing();
            $cart = $this->find() ?? ($create !== null ? $this->create($create) : null);

            if (! $cart instanceof Cart) {
                return $use(null);
            }

            CartLock::hold($cart);
            $cart->refresh();
            $this->confirmHeld($cart);

            if ($cart->isCompleted()) {
                throw CartGone::ordered();
            }

            $result = $use($cart);
            $this->bindSession($cart);

            return $result;
        });
    }

    /**
     * Runs $serialize on the owner's open cart in one transaction, for a
     * read that may clean the cart (RefreshCartLines) or, with $create,
     * create it when the owner has none (holding the owner first, as
     * write() does; an owner whose cart exists is not held, so a signed-in
     * page waits for no other write of the account). Nothing is merged. A
     * guest cart is held (CartLock) and checked again as held, and the
     * answer is serialized while it is held: a login adopting it waits,
     * or has already made it the account's and the guest is shown nothing of
     * it. The signed-in customer's own cart is read without its lock: it
     * never changes hands, and a page load waits for no order being written
     * on it (PagePricingAndLoginMergePostgresTest); it is checked as read in
     * this transaction. A cart that changed hands, was ordered or deleted
     * while this waited is looked up again; null when the owner has none.
     *
     * @template T
     *
     * @param  Closure(Cart|null): T  $serialize
     * @param  array{currency_code?: string, channel_id?: int, zone_id?: int}|null  $create
     * @return T
     *
     * @throws CustomerGone
     */
    public function read(Closure $serialize, ?array $create = null): mixed
    {
        return $this->attempts(function (array $passed) use ($serialize, $create): array {
            return DB::transaction(function () use ($serialize, $create, $passed): array {
                $cart = $this->find();

                // Nothing is held yet: the owner comes before any cart (CartLock).
                if (! $cart instanceof Cart && $create !== null) {
                    $this->hold();
                    $cart = $this->find() ?? $this->create($create);
                }

                if (! $cart instanceof Cart || in_array((int) $cart->getKey(), $passed, true)) {
                    return [true, $serialize(null), null];
                }

                if (! $this->isCustomersOwn($cart)) {
                    if (! CartLock::holdIfPresent($cart)) {
                        return [false, null, (int) $cart->getKey()];
                    }

                    $cart->refresh();
                }

                return $this->owns($cart) && ! $cart->isCompleted()
                    ? [true, $serialize($cart), null]
                    : [false, null, (int) $cart->getKey()];
            });
        }, $serialize);
    }

    /**
     * Runs $serialize, which writes nothing, on the owner's open cart from
     * one snapshot of the database, holding no lock (the app's read after a
     * refused Buy Now, the header badge): the owner, the coupon and the
     * lines are read as of one moment (REPEATABLE READ on PostgreSQL, MySQL
     * and MariaDB, where this transaction is the outermost; SQLite reads one
     * snapshot anyway),
     * and the cart is checked as the owner's before and after the answer is
     * built. A cart that is not the owner's open one any more is looked up
     * again; null when the owner has none.
     *
     * @template T
     *
     * @param  Closure(Cart|null): T  $serialize
     * @return T
     */
    public function snapshot(Closure $serialize): mixed
    {
        return $this->attempts(function (array $passed) use ($serialize): array {
            $outermost = DB::transactionLevel() === 0;
            $driver = DB::getDriverName();

            // MySQL and MariaDB take the level for their next transaction
            // only, and refuse it once that transaction is open.
            if ($outermost && in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::unprepared('set transaction isolation level repeatable read');
            }

            return DB::transaction(function () use ($serialize, $passed, $outermost, $driver): array {
                if ($outermost && $driver === 'pgsql') {
                    DB::statement('set transaction isolation level repeatable read');
                }

                $cart = $this->find();

                if (! $cart instanceof Cart || in_array((int) $cart->getKey(), $passed, true)) {
                    return [true, $serialize(null), null];
                }

                if ($this->owns($cart) && ! $cart->isCompleted()) {
                    $result = $serialize($cart);
                    // The same snapshot on PostgreSQL; elsewhere (a read nested
                    // in a caller's transaction) the cart as stored now.
                    $after = $cart->newQuery()->whereKey($cart->getKey())->first();

                    if ($after instanceof Cart && $this->owns($after) && ! $after->isCompleted()) {
                        return [true, $result, null];
                    }
                }

                return [false, null, (int) $cart->getKey()];
            });
        }, $serialize);
    }

    /**
     * Whether $cart, as stored now, is this owner's: a customer's cart only
     * its customer's; a guest cart only its guest token's, or the browser
     * session's that holds it or that it was created for.
     */
    public function owns(Cart $cart): bool
    {
        if ($cart->customer_id !== null) {
            return $this->user instanceof User && (int) $cart->customer_id === (int) $this->user->getKey();
        }

        return match (true) {
            $this->guestToken !== null => data_get($cart->metadata, 'guest_token') === $this->guestToken,
            $this->sessionKey !== null => (int) $cart->getKey() === $this->sessionCartId || data_get($cart->metadata, 'session_key') === $this->sessionKey,
            default => false,
        };
    }

    /**
     * owns() for a writer that holds the cart (an address save, an order):
     * throws to write nothing.
     *
     * @throws CartChanged
     */
    public function confirmHeld(Cart $cart): void
    {
        if (! $this->owns($cart)) {
            throw new CartChanged;
        }
    }

    /**
     * The open cart this owner names now, read only (never created, never
     * merged): the guest token's, else the browser session's guest cart,
     * else the customer's.
     */
    public function find(): ?Cart
    {
        $carts = resolve(CustomerCart::class);

        if ($this->guestToken !== null) {
            return $carts->findGuest($this->guestToken);
        }

        $held = $this->sessionCartId !== null ? Cart::query()->whereNull('completed_at')->find($this->sessionCartId) : null;
        $held = $held instanceof Cart ? $held : null;

        if ($this->user instanceof User) {
            // A guest cart the signed-in session still holds stays the session's (WebCart).
            return $held instanceof Cart && $held->customer_id === null ? $held : $carts->open($this->user);
        }

        // The session's cart, as the session holds it (a login in another
        // tab may have adopted it: write() refuses it then); else the one a
        // first add created for the session while its id was not yet saved.
        return $held ?? ($this->sessionKey !== null ? $carts->findForSession($this->sessionKey) : null);
    }

    /**
     * Runs $attempt (given the ids of the carts already passed over) until
     * it answers, at most READ_ATTEMPTS times, then answers for no cart.
     *
     * @template T
     *
     * @param  Closure(list<int>): array{0: bool, 1: T|null, 2: int|null}  $attempt
     * @param  Closure(Cart|null): T  $serialize
     * @return T
     */
    private function attempts(Closure $attempt, Closure $serialize): mixed
    {
        $passed = [];

        for ($round = 1; $round <= self::READ_ATTEMPTS; $round++) {
            [$done, $result, $cartId] = $attempt($passed);

            if ($done) {
                return $result;
            }

            $passed[] = $cartId;
        }

        return DB::transaction(static fn (): mixed => $serialize(null));
    }

    /** A customer's cart is never a guest's again, nor another customer's. */
    private function isCustomersOwn(Cart $cart): bool
    {
        return $this->user instanceof User && $cart->customer_id !== null && (int) $cart->customer_id === (int) $this->user->getKey();
    }

    /**
     * A signed-in app write naming the device's guest token merges that
     * guest cart into the customer's (CustomerCart::absorbGuest()), right
     * after the customer is held and before any cart: the merge holds the
     * carts it moves in id order (CartLock step 2) inside this write's
     * transaction, so a write refused afterwards (no stock, no price) rolls
     * the merge back and leaves the guest cart the device's.
     */
    private function absorbing(): void
    {
        if ($this->user instanceof User && $this->absorbToken !== null) {
            resolve(CustomerCart::class)->absorbGuest($this->user, $this->absorbToken);
        }
    }

    /**
     * Holds the owner: the customer, else the guest token, else the browser
     * session (CartLock steps 0 and 1), before any cart.
     *
     * A web guest's session must still be a live guest session once its key
     * is held (BrowserSession::isLiveGuest()). A login in another tab ends
     * the session the browser sent before its merge holds this key
     * (SessionGuard), and its merge adopts what is stored under the key once
     * it holds it, so a write holding the key sees one of the two:
     *
     *   - the session still live: whatever this write creates is committed
     *     before the merge holds the key, and the merge adopts it;
     *   - the session ended: the merge ran (or is waiting on this key) and
     *     will not look again, so this write creates and writes nothing and
     *     asks the buyer to try again (CartChanged::sessionEnded()); the
     *     browser's next request comes with the signed-in session.
     *
     * @throws CartChanged
     */
    private function hold(): void
    {
        if ($this->user instanceof User) {
            CartLock::holdCustomer($this->user);

            return;
        }

        if ($this->guestToken !== null) {
            CartLock::holdGuestToken($this->guestToken);
        } elseif ($this->sessionKey !== null) {
            CartLock::holdBrowserSession($this->sessionKey);

            if ($this->sessionId !== null && ! BrowserSession::isLiveGuest($this->sessionId)) {
                throw CartChanged::sessionEnded();
            }
        }
    }

    /**
     * @param  array{currency_code?: string, channel_id?: int, zone_id?: int}  $attributes
     */
    private function create(array $attributes): Cart
    {
        return resolve(CustomerCart::class)->create(
            $this->user?->getKey() !== null ? (int) $this->user->getKey() : null,
            guestToken: $this->user instanceof User ? null : $this->guestToken,
            sessionKey: $this->user instanceof User || $this->guestToken !== null ? null : $this->sessionKey,
            attributes: $attributes,
        );
    }

    private function bindSession(Cart $cart): void
    {
        if ($this->sessionKey !== null && (int) $cart->getKey() !== $this->sessionCartId) {
            resolve(CartSessionManager::class)->use($cart);
        }
    }
}
