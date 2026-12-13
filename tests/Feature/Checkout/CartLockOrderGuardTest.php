<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\User;
use App\Support\CartLock;
use App\Support\CartOwner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Shopper\Cart\Models\Cart;
use Tests\TestCase;

/**
 * The global lock order starts users → owner key → carts (CartLock). An
 * owner key taken while a cart is held closes a cycle with Buy Now, which
 * holds the key and waits for the cart (PostgreSQL 40P01, round-24 review
 * of Grok): this process refuses it before it asks PostgreSQL, and so it
 * refuses the customer's users row after an owner key or a cart. The same
 * owner held again later in its transaction is not a new lock: it passes.
 * Once the transaction ends, the next one starts from nothing.
 *
 * What a savepoint holds is the savepoint's: PostgreSQL keeps it in the
 * enclosing transaction when the savepoint commits and releases it when the
 * savepoint rolls back. Before (round-25 review, finding 4) the guard kept
 * one record per nesting level, so a key or a cart held in a savepoint that
 * rolled back after a sibling at the same level committed was still taken
 * as held: the key was not locked again, and a later owner key was refused.
 */
final class CartLockOrderGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_owner_key_is_refused_once_a_cart_is_held(): void
    {
        $cart = Cart::query()->create(['currency_code' => 'IDR']);

        foreach ([
            'guest token' => static fn () => CartLock::holdGuestToken((string) Str::uuid()),
            'browser session' => static fn () => CartLock::holdBrowserSession(CartOwner::sessionKey(Str::random(40))),
        ] as $owner => $take) {
            try {
                DB::transaction(static function () use ($cart, $take): void {
                    CartLock::hold($cart);
                    $take();
                });
                $this->fail("A {$owner} was held after a cart.");
            } catch (LogicException $e) {
                $this->assertStringContainsString('before any cart', $e->getMessage());
            }
        }
    }

    public function test_the_customer_is_refused_once_an_owner_key_or_a_cart_is_held(): void
    {
        $user = User::factory()->create();
        $cart = Cart::query()->create(['currency_code' => 'IDR']);

        foreach ([
            'an owner key' => static fn () => CartLock::holdGuestToken((string) Str::uuid()),
            'a cart' => static fn () => CartLock::hold($cart),
        ] as $held => $take) {
            try {
                DB::transaction(static function () use ($user, $take): void {
                    $take();
                    CartLock::holdCustomer($user);
                });
                $this->fail("The customer was held after {$held}.");
            } catch (LogicException $e) {
                $this->assertStringContainsString('before any cart', $e->getMessage());
            }
        }
    }

    public function test_the_order_passes_and_an_owner_held_again_is_no_new_lock(): void
    {
        $user = User::factory()->create();
        $cart = Cart::query()->create(['currency_code' => 'IDR']);
        $token = (string) Str::uuid();

        DB::transaction(static function () use ($user, $cart, $token): void {
            CartLock::holdCustomer($user);
            CartLock::holdGuestToken($token);
            CartLock::hold($cart);
            // Buy Now: CustomerCart::current() and forGuest() hold them again.
            CartLock::holdCustomer($user);
            CartLock::holdGuestToken($token);
        });

        $this->addToAssertionCount(1);
    }

    public function test_a_key_released_with_its_savepoint_is_held_again_as_a_new_lock(): void
    {
        $cart = Cart::query()->create(['currency_code' => 'IDR']);
        [$kept, $released] = [(string) Str::uuid(), (string) Str::uuid()];

        try {
            DB::transaction(static function () use ($cart, $kept, $released): void {
                DB::transaction(static fn () => CartLock::holdGuestToken($kept));
                self::rolledBack(static fn () => CartLock::holdGuestToken($released));

                CartLock::hold($cart);
                // Still held (its savepoint committed): no new lock, so it passes.
                CartLock::holdGuestToken($kept);
                // Released with its savepoint: a new lock, after a cart.
                CartLock::holdGuestToken($released);
            });
            $this->fail('A key released with its savepoint was taken as still held.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('before any cart', $e->getMessage());
        }
    }

    public function test_a_cart_released_with_its_savepoint_no_longer_orders_the_locks_after_it(): void
    {
        $cart = Cart::query()->create(['currency_code' => 'IDR']);

        DB::transaction(static function () use ($cart): void {
            DB::transaction(static fn () => CartLock::holdGuestToken((string) Str::uuid()));
            self::rolledBack(static fn () => CartLock::hold($cart));

            CartLock::holdBrowserSession(CartOwner::sessionKey(Str::random(40)));
        });

        $this->addToAssertionCount(1);
    }

    public function test_a_key_released_with_its_savepoint_is_locked_again_on_postgresql(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Counts PostgreSQL advisory locks (pg_locks).');
        }

        [$kept, $released] = [(string) Str::uuid(), (string) Str::uuid()];

        $held = DB::transaction(static function () use ($kept, $released): int {
            DB::transaction(static fn () => CartLock::holdGuestToken($kept));
            self::rolledBack(static fn () => CartLock::holdGuestToken($released));
            CartLock::holdGuestToken($released);

            return (int) DB::scalar("select count(*) from pg_locks where locktype = 'advisory' and pid = pg_backend_pid()");
        });

        $this->assertSame(2, $held, 'Both keys are locked: the one kept by its savepoint, and the released one locked again.');
    }

    public function test_the_next_transaction_starts_from_nothing_after_a_commit_or_a_rollback(): void
    {
        $cart = Cart::query()->create(['currency_code' => 'IDR']);

        DB::transaction(static fn () => CartLock::hold($cart));
        DB::transaction(static fn () => CartLock::holdGuestToken((string) Str::uuid()));

        try {
            DB::transaction(static function () use ($cart): void {
                CartLock::hold($cart);

                throw new RuntimeException('refused');
            });
        } catch (RuntimeException) {
        }

        DB::transaction(static fn () => CartLock::holdBrowserSession(CartOwner::sessionKey(Str::random(40))));
        $this->addToAssertionCount(1);
    }

    /**
     * Runs $hold in a savepoint that rolls back.
     */
    private static function rolledBack(\Closure $hold): void
    {
        try {
            DB::transaction(static function () use ($hold): void {
                $hold();

                throw new RuntimeException('savepoint rolled back');
            });
        } catch (RuntimeException) {
        }
    }
}
