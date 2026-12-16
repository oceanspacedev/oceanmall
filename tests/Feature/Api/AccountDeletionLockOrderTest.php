<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Actions\Account\DeleteCustomerAccount;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Tests\Support\OwnerLocks;
use Tests\TestCase;

/**
 * Deleting an account holds the customer's users row first, the way the
 * login merge does (CartLock::holdCustomer(), FOR NO KEY UPDATE), and only
 * then deletes the customer's carts: a login that merges a guest cart on
 * another device waits for the deletion, or the deletion for it, holding
 * nothing the other needs. Before, the deletion deleted the carts and then
 * the user while the merge held the user and then the carts (PostgreSQL
 * 40P01; AccountDeletionDuringLoginPostgresTest replays it).
 *
 * The customer is held, and the carts are gone, before the deletion checks
 * again that the account has no active order: an order placed from one of
 * those carts while the deletion waited for it keeps the account.
 */
final class AccountDeletionLockOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_deletion_holds_the_customer_before_it_deletes_any_cart(): void
    {
        $user = User::factory()->create();
        Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $user->id]);

        $events = [];
        Event::listen(TransactionBeginning::class, static function () use (&$events): void {
            $events[] = ['begin'];
        });
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$events): void {
            $events[] = ['sql', DB::transactionLevel(), $query->sql, $query->bindings];
        });

        resolve(DeleteCustomerAccount::class)->handle($user);

        $begin = collect($events)->search(static fn (array $event): bool => $event[0] === 'begin');
        $statements = array_values(array_filter(array_slice($events, (int) $begin + 1), static fn (array $event): bool => $event[0] === 'sql'));
        $carts = collect($statements)->search(static fn (array $statement): bool => preg_match('/^delete from "'.shopper_table('cart(s|_addresses)').'"/', $statement[2]) === 1);

        // MySQL holds the customer's row of cart_owner_locks, then reads the users row (CartLock::holdCustomer()).
        $customer = 0;

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->assertTrue(OwnerLocks::row($statements[0][2] ?? '', $statements[0][3] ?? [], customers: true), 'The first statement holds the customer.');
            $customer = 1;
        }

        $this->assertIsInt($begin, 'The deletion runs in a transaction.');
        $this->assertMatchesRegularExpression(OwnerLocks::customerRow(), $statements[$customer][2] ?? '', 'The first statement holds the customer.');
        $this->assertSame([$user->id], $statements[$customer][3] ?? null);
        $this->assertIsInt($carts, 'The deletion deleted the carts.');
        $this->assertModelMissing($user);
        $this->assertSame(0, Cart::query()->count());
    }

    /**
     * The carts next, all of them, in id order (CartLock::holdCustomerCarts()),
     * before any row a cart owns: a delivery-address save holds its cart and
     * then the address, so a deletion that deleted the address first and
     * then waited for the cart deadlocked with it (PostgreSQL 40P01;
     * AccountDeletionDuringAddressSavePostgresTest replays it).
     */
    public function test_the_deletion_holds_the_carts_in_id_order_before_any_row_they_own(): void
    {
        $user = User::factory()->create();
        $ordered = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $user->id, 'completed_at' => now()]);
        $open = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $user->id]);
        $open->addresses()->create(['type' => 'shipping', 'first_name' => 'Budi', 'last_name' => 'Santoso', 'address_1' => 'Jl. Merdeka 1', 'city' => 'Cirebon', 'postal_code' => '45153']);

        $statements = [];
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        resolve(DeleteCustomerAccount::class)->handle($user);

        $held = collect($statements)->search(static fn (string $sql): bool => preg_match('/^select "id" from "'.shopper_table('carts').'" where "customer_id" = \? order by "id" asc( for update)?$/', $sql) === 1);
        $owned = collect($statements)->search(static fn (string $sql): bool => preg_match('/^delete from "'.shopper_table('cart(s|_addresses|_lines|_line_adjustments)').'"|^delete from "cart_checkouts"/', $sql) === 1);

        $this->assertIsInt($held, 'The deletion holds the customer\'s carts.');
        $this->assertIsInt($owned, 'The deletion deleted the cart rows.');
        $this->assertLessThan($owned, $held, 'The carts are held before any row they own is deleted.');
        $this->assertModelMissing($user);
        $this->assertModelMissing($open);
        $this->assertSame(0, $ordered->addresses()->count());
    }

    public function test_an_order_placed_while_the_deletion_waited_for_its_cart_keeps_the_account(): void
    {
        $user = User::factory()->create();
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $user->id]);
        $placed = false;

        // The deletion found no active order, then waited for the cart an
        // order held: that order is committed by the time the cart is free.
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use ($user, &$placed): void {
            if ($placed || ! str_starts_with($query->sql, 'delete from "'.shopper_table('carts').'"')) {
                return;
            }

            $placed = true;
            Order::factory()->create([
                'customer_id' => $user->id,
                'price_amount' => 65000,
                'currency_code' => 'IDR',
                'status' => OrderStatus::New,
                'payment_status' => PaymentStatus::Pending,
            ]);
        });

        try {
            resolve(DeleteCustomerAccount::class)->handle($user);
            $this->fail('The account was deleted with an active order.');
        } catch (ValidationException $e) {
            $this->assertSame(['account' => ['Akun tidak dapat dihapus saat masih ada pesanan aktif.']], $e->errors());
        }

        $this->assertTrue($placed, 'The deletion deleted the carts.');
        $this->assertModelExists($user);
        $this->assertModelExists($cart);
    }
}
