<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Cart\ChangeCartLines;
use App\Models\Product;
use App\Models\User;
use App\Support\CartOwner;
use App\Support\CustomerCart;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use RuntimeException;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * Login merges the guest cart into the customer's open cart in one
 * transaction that holds both cart rows first (App\Support\CartLock), the
 * lower id first, and reads both carts again once it holds them.
 *
 * Before, the merge read the customer's cart, then copied each guest line
 * with Shopper's CartManager::add() (which locks the line, not the cart, and
 * checks the cart it was handed, not the cart as stored) and deleted the
 * guest cart. An order placed on the customer's cart in between got the guest
 * items added after it was ordered, the guest cart was deleted, and the
 * customer was left with no open cart; a copy that failed was reported and
 * its guest line deleted anyway.
 */
final class LoginMergeTest extends TestCase
{
    use RefreshDatabase;

    private const string CART_LOCK = '/^select "id" from "sh_carts" where "sh_carts"\."id" = \? limit 1( for update)?$/';

    private Product $kept;

    private Product $added;

    private Product $third;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $code = shopper_currency();
        $currency = Currency::query()->where('code', $code)->first()
            ?? Currency::factory()->create(['code' => $code, 'name' => $code, 'symbol' => $code, 'format' => '1,234.56']);
        $country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);

        [$this->kept, $this->added, $this->third] = array_map(static function () use ($currency, $inventory): Product {
            $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
            Price::query()->create(['priceable_type' => $product->getMorphClass(), 'priceable_id' => $product->id, 'amount' => 50000, 'currency_id' => $currency->id]);
            $product->mutateStock($inventory->id, 10);

            // Read again: the prices relation loaded before the price existed
            // would make getPrice() miss it, and no line is stored unpriced.
            return $product->refresh();
        }, [1, 2, 3]);

        $this->user = User::factory()->create();
    }

    public function test_an_app_login_merge_into_a_cart_ordered_meanwhile_keeps_the_guest_items_in_an_open_cart(): void
    {
        $customer = $this->cartOf($this->user->id, [$this->kept->id => 1]);
        $guest = $this->cartOf(null, [$this->added->id => 2], $token = (string) Str::uuid());

        $this->onceTheCustomerCartWasRead(static fn () => Cart::query()->whereKey($customer->id)->update(['completed_at' => now()]));
        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/auth/login', ['email' => $this->user->email, 'password' => 'password'])
            ->assertOk();

        $this->assertSame([$this->kept->id => 1], $this->linesOf($customer), 'The ordered cart got lines after it was ordered.');
        $open = Cart::query()->where('customer_id', $this->user->id)->whereNull('completed_at')->get();
        $this->assertCount(1, $open, 'The customer has one open cart.');
        $this->assertSame([$this->added->id => 2], $this->linesOf($open->sole()), 'The guest items are in the open cart.');
        $this->assertSame($guest->id, $open->sole()->id, 'The guest cart was adopted.');
    }

    public function test_a_web_login_merge_into_a_cart_ordered_meanwhile_keeps_the_session_cart(): void
    {
        $customer = $this->cartOf($this->user->id, [$this->kept->id => 1]);
        $session = $this->cartOf(null, [$this->added->id => 2]);
        resolve(CartSessionManager::class)->use($session);

        $this->onceTheCustomerCartWasRead(static fn () => Cart::query()->whereKey($customer->id)->update(['completed_at' => now()]));
        resolve(CustomerCart::class)->mergeSessionCart($this->user, $session);

        $this->assertSame([$this->kept->id => 1], $this->linesOf($customer), 'The ordered cart got lines after it was ordered.');
        $current = resolve(CartSessionManager::class)->current();
        $this->assertInstanceOf(Cart::class, $current);
        $this->assertNull($current->completed_at, 'The session keeps an open cart.');
        $this->assertSame($this->user->id, (int) $current->customer_id);
        $this->assertSame([$this->added->id => 2], $this->linesOf($current));
    }

    public function test_a_login_merge_holds_both_carts_lowest_id_first_before_it_reads_or_copies_lines(): void
    {
        $customer = $this->cartOf($this->user->id, [$this->kept->id => 1]);
        $guest = $this->cartOf(null, [$this->added->id => 2, $this->kept->id => 3], $token = (string) Str::uuid());
        $events = $this->record();

        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/auth/login', ['email' => $this->user->email, 'password' => 'password'])
            ->assertOk();

        $this->assertSame([$this->kept->id => 4, $this->added->id => 2], $this->linesOf($customer));
        $this->assertFalse(Cart::query()->whereKey($guest->id)->exists(), 'The merged guest cart is gone.');

        // The merge transaction: the one that inserts the copied line.
        $insert = collect($events())->search(static fn (array $event): bool => $event[0] === 'sql' && str_starts_with($event[2], 'insert into "sh_cart_lines"'));
        $this->assertIsInt($insert, 'The merge copied a line.');
        $statements = $this->transactionOf($events(), $insert);

        $this->assertHoldsBothCartsFirst($statements, $customer->id, $guest->id);
    }

    public function test_a_guest_line_the_merge_cannot_copy_stays_in_the_guest_cart(): void
    {
        $customer = $this->cartOf($this->user->id, [$this->kept->id => 1]);
        $guest = $this->cartOf(null, [$this->added->id => 2, $this->third->id => 1], $token = (string) Str::uuid());
        $third = $this->third->id;
        CartLine::creating(static function (CartLine $line) use ($customer, $third): void {
            if ((int) $line->cart_id === $customer->id && (int) $line->purchasable_id === $third) {
                throw new RuntimeException('The copy failed.');
            }
        });

        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/auth/login', ['email' => $this->user->email, 'password' => 'password'])
            ->assertOk();

        $this->assertSame([$this->kept->id => 1, $this->added->id => 2], $this->linesOf($customer));
        $this->assertSame([$this->third->id => 1], $this->linesOf($guest), 'The line that was not copied was deleted with the guest cart.');
    }

    /**
     * The login read the web session cart while it was empty; another tab
     * then added an item to it. The merge decides from the carts as stored
     * once it holds both, so the item reaches the customer's cart. Before,
     * the login deleted the session cart it had read as empty, item and all.
     */
    public function test_a_web_login_keeps_an_item_another_tab_added_after_the_session_cart_was_read_empty(): void
    {
        $customer = $this->cartOf($this->user->id, [$this->kept->id => 1]);
        $session = $this->cartOf(null, []);
        $readEmpty = Cart::query()->findOrFail($session->id)->load('lines');
        resolve(ChangeCartLines::class)->add(Cart::query()->findOrFail($session->id), $this->added, 2);
        resolve(CartSessionManager::class)->use($session);

        resolve(CustomerCart::class)->mergeSessionCart($this->user, $readEmpty);

        $this->assertSame([$this->kept->id => 1, $this->added->id => 2], $this->linesOf($customer), 'The item the other tab added was deleted with the session cart.');
        $this->assertFalse(Cart::query()->whereKey($session->id)->exists(), 'The merged session cart is gone.');
        $this->assertSame($customer->id, resolve(CartSessionManager::class)->current()?->id);
    }

    /**
     * Another tab's first add created the guest cart for the browser session
     * (under its session key) after this login read the session: the login's
     * copy of the session names no cart, and SessionGuard gives the session
     * a new id before it fires Login. The merge finds the cart by the key of
     * the live guest session the browser sent (as the store held it when the
     * login began) and the account adopts it. Before (round-25 review,
     * finding 1), it searched the new id and found nothing.
     * WebLoginMergePostgresTest replays it with two processes;
     * BrowserSessionCartKeyTest shows a session the store did not hold
     * (expired, evicted) names nothing.
     */
    public function test_a_web_login_adopts_the_guest_cart_created_under_the_session_the_browser_sent(): void
    {
        $sessionId = Str::random(40);
        // The browser's live guest session: a page load stored it.
        $this->app['session']->driver()->getHandler()->write($sessionId, (string) json_encode(['_token' => Str::random(40)]));
        $guest = Cart::query()->create(['currency_code' => shopper_currency(), 'metadata' => ['session_key' => CartOwner::sessionKey($sessionId)]]);
        $guest->lines()->create(['purchasable_type' => $this->added->getMorphClass(), 'purchasable_id' => $this->added->id, 'quantity' => 2, 'unit_price_amount' => 50000]);

        $this->withCookie((string) config('session.cookie'), $sessionId)
            ->post('/login', ['email' => $this->user->email, 'password' => 'password'])
            ->assertRedirect();

        $this->assertAuthenticatedAs($this->user);
        $this->assertNotSame($sessionId, session()->getId(), 'The login gave the session a new id.');
        $this->assertSame($this->user->id, (int) $guest->fresh()->customer_id, 'The account adopted the guest cart.');
        $this->assertSame([$this->added->id => 2], $this->linesOf($guest));
        $this->assertSame($guest->id, resolve(CartSessionManager::class)->current()?->id, 'The signed-in session holds it.');
    }

    /**
     * An empty session cart is deleted by the transaction that holds both
     * carts (CartLock, lower id first), never by a statement of its own: a
     * line another tab adds is either seen there or waits for the merge.
     */
    public function test_a_web_login_deletes_an_empty_session_cart_only_while_it_holds_both_carts(): void
    {
        $customer = $this->cartOf($this->user->id, [$this->kept->id => 1]);
        $session = $this->cartOf(null, []);
        resolve(CartSessionManager::class)->use($session);
        $events = $this->record();

        resolve(CustomerCart::class)->mergeSessionCart($this->user, $session);

        $this->assertFalse(Cart::query()->whereKey($session->id)->exists(), 'The empty session cart is gone.');
        $this->assertSame($customer->id, resolve(CartSessionManager::class)->current()?->id);

        $delete = collect($events())->search(static fn (array $event): bool => $event[0] === 'sql' && str_starts_with($event[2], 'delete from "sh_carts"'));
        $this->assertIsInt($delete, 'The merge deleted the session cart.');
        $this->assertHoldsBothCartsFirst($this->transactionOf($events(), $delete), $customer->id, $session->id);
    }

    /**
     * The app login read the customer's cart; an order then completed it and
     * the app created a new cart with other items. The merge holds the carts,
     * sees the one it read ordered, and merges into the cart the customer has
     * now: one open cart with both purchases, the one current() returns.
     * Before, it adopted the guest cart next to the new one, and the next
     * current() showed only the new cart's items.
     */
    public function test_an_app_login_whose_customer_cart_was_ordered_merges_into_the_cart_created_meanwhile(): void
    {
        $customer = $this->cartOf($this->user->id, [$this->kept->id => 1]);
        $guest = $this->cartOf(null, [$this->added->id => 2], $token = (string) Str::uuid());
        $user = $this->user;
        $third = $this->third;
        $replacement = null;

        $this->onceTheCustomerCartWasRead(static function () use ($customer, $user, $third, &$replacement): void {
            Cart::query()->whereKey($customer->id)->update(['completed_at' => now()]);
            $replacement = resolve(CustomerCart::class)->current($user);
            resolve(ChangeCartLines::class)->add($replacement, $third, 3);
        });
        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/auth/login', ['email' => $this->user->email, 'password' => 'password'])
            ->assertOk();

        $this->assertInstanceOf(Cart::class, $replacement);
        $open = Cart::query()->where('customer_id', $this->user->id)->whereNull('completed_at')->get();
        $this->assertSame([$replacement->id], $open->pluck('id')->all(), 'The customer has one open cart.');
        $this->assertSame([$this->third->id => 3, $this->added->id => 2], $this->linesOf($replacement), 'The guest items are in the open cart.');
        $this->assertSame($replacement->id, resolve(CustomerCart::class)->current($this->user)->id);
        $this->assertFalse(Cart::query()->whereKey($guest->id)->exists(), 'The merged guest cart is gone.');
    }

    /**
     * A request that found no open cart for the customer creates one only
     * after it checked again under the customer's lock: a login that adopted
     * the guest cart meanwhile leaves that cart the customer's only open one.
     * Before, the request created a second, empty cart and returned it, so
     * the app showed an empty cart while the guest items sat in the other.
     */
    public function test_a_cart_is_not_created_beside_a_guest_cart_a_login_adopted_meanwhile(): void
    {
        $guest = $this->cartOf(null, [$this->added->id => 2], $token = (string) Str::uuid());
        $user = $this->user;

        $this->onceTheCustomerCartWasRead(static fn () => resolve(CustomerCart::class)->current($user, $token));
        $current = resolve(CustomerCart::class)->current($this->user);

        $this->assertSame($guest->id, $current->id, 'The request returned a new cart beside the adopted one.');
        $open = Cart::query()->where('customer_id', $this->user->id)->whereNull('completed_at')->pluck('id')->all();
        $this->assertSame([$guest->id], $open, 'The customer has one open cart.');
    }

    /**
     * The merge transaction holds both carts, the lower id first, before it
     * reads a line or writes anything (it may read which carts are open).
     *
     * @param  list<array{0: 'sql', 1: int, 2: string, 3: array<int, mixed>}>  $statements
     */
    private function assertHoldsBothCartsFirst(array $statements, int $one, int $other): void
    {
        $locks = array_keys(array_filter($statements, static fn (array $statement): bool => preg_match(self::CART_LOCK, $statement[2]) === 1));
        $this->assertGreaterThanOrEqual(2, count($locks), 'The merge holds both carts.');
        [$first, $second] = $locks;

        $this->assertSame($first + 1, $second, 'The merge holds the second cart right after the first.');
        $this->assertSame([min($one, $other), max($one, $other)], [$statements[$first][3][0] ?? null, $statements[$second][3][0] ?? null], 'The lower cart id is held first.');

        foreach (array_slice($statements, 0, $first) as [, , $sql]) {
            $this->assertStringStartsWith('select', $sql, 'The merge wrote before it held the carts.');
            $this->assertStringStartsNotWith('select * from "sh_cart_lines"', $sql, 'The merge read the lines before it held the carts.');
        }
    }

    /**
     * @param  array<int, int>  $lines  product id => quantity
     */
    private function cartOf(?int $customerId, array $lines, ?string $token = null): Cart
    {
        $cart = Cart::query()->create([
            'currency_code' => shopper_currency(),
            'customer_id' => $customerId,
            'metadata' => $token !== null ? ['guest_token' => $token] : null,
        ]);

        foreach ($lines as $productId => $quantity) {
            $product = Product::query()->findOrFail($productId);
            $cart->lines()->create([
                'purchasable_type' => $product->getMorphClass(),
                'purchasable_id' => $product->id,
                'quantity' => $quantity,
                'unit_price_amount' => 50000,
            ]);
        }

        return $cart;
    }

    /**
     * @return array<int, int> product id => quantity
     */
    private function linesOf(Cart $cart): array
    {
        return CartLine::query()->where('cart_id', $cart->id)->orderBy('id')->pluck('quantity', 'purchasable_id')
            ->map(static fn (mixed $quantity): int => (int) $quantity)->all();
    }

    /**
     * Runs $meanwhile once, on the statement right after the login read the
     * customer's open cart (CustomerCart::open()).
     */
    private function onceTheCustomerCartWasRead(Closure $meanwhile): void
    {
        $state = 'waiting';

        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$state, $meanwhile): void {
            if ($state === 'waiting' && str_contains($query->sql, 'exists (select 1 from')) {
                $state = 'read';
            } elseif ($state === 'read') {
                $state = 'done';
                $meanwhile();
            }
        });
    }

    /**
     * @return Closure(): list<array{0: 'begin'|'sql', 1: int, 2?: string, 3?: array<int, mixed>}>
     */
    private function record(): Closure
    {
        $events = [];
        Event::listen(TransactionBeginning::class, static function () use (&$events): void {
            $events[] = ['begin', DB::transactionLevel()];
        });
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$events): void {
            $events[] = ['sql', DB::transactionLevel(), $query->sql, $query->bindings];
        });

        return static function () use (&$events): array {
            return $events;
        };
    }

    /**
     * The statements of the outermost transaction (above the test's own)
     * around the statement at $index, from its start to that statement.
     *
     * @param  list<array{0: 'begin'|'sql', 1: int, 2?: string, 3?: array<int, mixed>}>  $events
     * @return list<array{0: 'sql', 1: int, 2: string, 3: array<int, mixed>}>
     */
    private function transactionOf(array $events, int $index): array
    {
        $base = DB::transactionLevel();
        $this->assertGreaterThan($base, $events[$index][1], 'The line copy runs outside a transaction: nothing holds the carts.');

        for ($begin = $index; $begin >= 0; $begin--) {
            if ($events[$begin][0] === 'begin' && $events[$begin][1] === $base + 1) {
                break;
            }
        }

        return array_values(array_filter(array_slice($events, $begin + 1, $index - $begin), static fn (array $event): bool => $event[0] === 'sql'));
    }
}
