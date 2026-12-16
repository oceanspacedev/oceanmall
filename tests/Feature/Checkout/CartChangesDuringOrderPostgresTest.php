<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\DTO\AllocationPlan;
use App\DTO\ShipmentDraft;
use App\Models\Product;
use App\Models\User;
use App\Support\CartGone;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\Exceptions\CartCompletedException;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\DiscountApplyTo;
use Shopper\Core\Enum\DiscountEligibility;
use Shopper\Core\Enum\DiscountRequirement;
use Shopper\Core\Enum\DiscountType;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Tests\PostgresRaceTestCase;
use Throwable;

/**
 * A cart changed in another session while an order with the cart's coupon is
 * being written, on PostgreSQL (two sessions, real row locks). The test's
 * session places the order (coupon LAMA10) and stops inside its transaction;
 * a second PHP runtime (cart-race-actor.php) then changes the same cart.
 *
 *   - A coupon replacement (BARU20), stopped once the order rewrote the
 *     line adjustments. Before CartLock it locked BARU20, wrote the cart's
 *     coupon and waited for the adjustments the order held, while the order
 *     waited for the cart row: 40P01.
 *   - A line removal, stopped once the order deleted the old adjustments.
 *     Before the line changes took the cart lock, the removal locked the line
 *     and waited, for its cascade, on the adjustments the order deleted,
 *     while the order's new adjustment waited on that line: 40P01.
 *
 * What this proves: the change waits at its first statement, the cart row
 * lock, holding nothing; the order commits; the change then finds the cart
 * ordered and changes nothing. No session is aborted.
 *
 *   - The app's coupon removal (DELETE /api/v1/cart/coupon, naming the cart
 *     it showed), from another device. It waits at the cart row the same
 *     way, then is told the cart became an order (409, CartGone::ordered()).
 *     Before (round-25 review, finding 2) CartOwner::write() threw Shopper's
 *     CartCompletedException, which the coupon route did not catch: 500.
 *
 * PostgreSQL only, opted in, against a disposable database
 * (PostgresRaceTestCase): SQLite takes no row locks (CartLockOrderTest pins
 * the statement order there).
 */
final class CartChangesDuringOrderPostgresTest extends PostgresRaceTestCase
{
    public function test_a_coupon_replaced_while_the_order_is_written_waits_for_the_order(): void
    {
        [$cart, $checkout] = $this->cartReadyToOrder();
        $replacement = Discount::query()->where('code', 'BARU20')->sole();

        $race = $this->orderWhile('insert into "sh_cart_line_adjustments"', $cart, $checkout, ['apply-coupon', (string) $cart->id, (string) $replacement->id]);

        $this->assertCartChangeWaitedForTheOrder($race);
        $this->assertSame('LAMA10', $race['order']->discount_code);
        $this->assertSame('LAMA10', $cart->fresh()->coupon_code, 'The ordered cart keeps the coupon it was ordered with.');
    }

    public function test_a_line_removed_while_the_order_rewrites_its_adjustments_waits_for_the_order(): void
    {
        [$cart, $checkout] = $this->cartReadyToOrder();
        $line = $cart->lines()->sole();

        $race = $this->orderWhile('delete from "sh_cart_line_adjustments"', $cart, $checkout, ['remove-line', (string) $cart->id, (string) $line->id]);

        $this->assertCartChangeWaitedForTheOrder($race);
        $this->assertSame('LAMA10', $race['order']->discount_code);
        $this->assertTrue($line->newQuery()->whereKey($line->id)->exists(), 'The ordered cart keeps the line it was ordered with.');
        $this->assertSame(1, $race['order']->items()->count());
    }

    public function test_the_app_removing_the_coupon_while_the_order_is_written_is_told_the_cart_became_an_order(): void
    {
        [$cart, $checkout] = $this->cartReadyToOrder();

        $race = $this->orderWhile('insert into "sh_cart_line_adjustments"', $cart, $checkout, ['app-remove-coupon', (string) $cart->customer_id, (string) $cart->id]);

        $this->assertTrue($race['paused'], 'The order ran the statement inside its transaction.');
        $this->assertNull($race['error'], 'The order was aborted: '.($race['error']?->getMessage() ?? ''));
        $this->assertMatchesRegularExpression(
            '/^select "id" from "sh_carts" where "sh_carts"\."id" = (\$1|\d+) limit 1 for update$/',
            (string) $race['waited_at'],
            'The coupon removal waits at the cart row. Actor: '.$race['actor_output'],
        );
        $this->assertSame(409, $race['actor']['status'] ?? null, 'The coupon removal is told the cart became an order: '.$race['actor_output']);
        $this->assertSame(CartGone::ordered()->getMessage(), $race['actor']['message'] ?? null);
        $this->assertSame('LAMA10', $race['order']->discount_code);
        $this->assertSame('LAMA10', $cart->fresh()->coupon_code, 'The ordered cart keeps the coupon it was ordered with.');
        $this->assertSame(1, Order::query()->count());
    }

    /**
     * MySQL only. A cart write of the signed-in buyer holds the customer
     * while it waits for the cart the order holds. Held as a shared lock on
     * the users row, that closed a circle of three: the cart write waits for
     * the cart; an update of the account (a login's remember token) waits
     * for the shared lock; and the order, whose foreign key on the customer
     * reads the users row shared, waits behind that update (error 1213 for
     * one of the three). The customer is held on a row of cart_owner_locks
     * instead, so the update passes. On PostgreSQL the update waits for the
     * cart write (FOR NO KEY UPDATE) and the order's foreign key for
     * neither: no circle.
     */
    public function test_an_account_update_passes_while_a_cart_write_waits_for_the_order(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('On PostgreSQL the account update waits for the cart write, and the order for neither of them.');
        }

        [$cart, $checkout] = $this->cartReadyToOrder();
        $updated = null;

        $race = $this->orderWhile(
            'insert into "sh_cart_line_adjustments"',
            $cart,
            $checkout,
            ['app-remove-coupon', (string) $cart->customer_id, (string) $cart->id],
            static function (Connection $other) use ($cart, &$updated): void {
                // A locked row fails the update after 3 s, not the default 50.
                $other->statement('set session innodb_lock_wait_timeout = 3');

                try {
                    $updated = $other->table('users')->where('id', $cart->customer_id)->update(['remember_token' => 'another-device']);
                } catch (QueryException $e) {
                    $updated = $e->getMessage();
                } finally {
                    $other->statement('set session innodb_lock_wait_timeout = default');
                }
            },
        );

        $this->assertMatchesRegularExpression(
            '/^select "id" from "sh_carts" where "sh_carts"\."id" = (\$1|\d+) limit 1 for update$/',
            (string) $race['waited_at'],
            'The coupon removal holds the customer and waits at the cart row. Actor: '.$race['actor_output'],
        );
        $this->assertSame(1, $updated, 'The account update waited for the cart write.');
        $this->assertNull($race['error'], 'The order was aborted: '.($race['error']?->getMessage() ?? ''));
        $this->assertNoDeadlock($race['actor'], 'The coupon removal deadlocked: '.$race['actor_output']);
        $this->assertSame(409, $race['actor']['status'] ?? null, 'The coupon removal is told the cart became an order: '.$race['actor_output']);
        $this->assertSame(1, Order::query()->count());
        $this->assertSame('another-device', User::query()->whereKey($cart->customer_id)->value('remember_token'));
    }

    /**
     * @param  array{order: Order|null, error: Throwable|null, paused: bool, waited_at: string|null, actor: array<string, mixed>, actor_output: string}  $race
     */
    private function assertCartChangeWaitedForTheOrder(array $race): void
    {
        $this->assertTrue($race['paused'], 'The order ran the statement inside its transaction.');
        $this->assertNull($race['error'], 'The order was aborted: '.($race['error']?->getMessage() ?? ''));
        $this->assertNoDeadlock($race['actor'], 'The cart change deadlocked with the order: '.($race['actor']['message'] ?? ''));
        $this->assertMatchesRegularExpression(
            '/^select "id" from "sh_carts" where "sh_carts"\."id" = (\$1|\d+) limit 1 for update$/',
            (string) $race['waited_at'],
            'The cart change waits at the cart row, before it locks a discount, a line or an adjustment. Actor: '.$race['actor_output'],
        );
        $this->assertSame(CartCompletedException::class, $race['actor']['error'] ?? null, 'The cart change ran after the order and found the cart ordered: '.json_encode($race['actor']));
        $this->assertSame(1, Order::query()->count());
    }

    /**
     * A buyer's cart of one product with coupon LAMA10, its delivery picked
     * and a manual payment: what place order hands CreateOrder.
     *
     * @return array{0: Cart, 1: array<string, mixed>}
     */
    private function cartReadyToOrder(): array
    {
        // Checkout sells in IDR only (CheckoutCurrency): shopper_currency() is IDR.
        $this->sellInRupiah();
        $code = shopper_currency();
        $currency = Currency::query()->where('code', $code)->first()
            ?? Currency::factory()->create(['code' => $code, 'name' => $code, 'symbol' => $code, 'format' => '1,234.56']);
        $country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        $product = Product::factory()->standard()->create();
        Price::query()->create(['priceable_type' => $product->getMorphClass(), 'priceable_id' => $product->id, 'amount' => 50000, 'currency_id' => $currency->id]);
        $product->mutateStock($inventory->id, 10);
        $this->coupon('LAMA10', 10);
        $this->coupon('BARU20', 20);

        Sanctum::actingAs($buyer = User::factory()->create());
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1])->assertOk();
        $this->postJson('/api/v1/cart/coupon', ['code' => 'LAMA10'])->assertOk();
        $cart = Cart::query()->where('customer_id', $buyer->id)->whereNull('completed_at')->firstOrFail();
        $method = PaymentMethod::factory()->create(['driver' => 'manual', 'is_enabled' => true]);

        return [$cart, $this->storeCheckout($cart, [
            'shipping_address' => [
                'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
                'postal_code' => '10110', 'city' => 'Jakarta', 'country_id' => $country->id, 'phone_number' => '081234567890',
            ],
            'shipping_option' => [$this->pickedStoreOption($zone, $country->id, 10000)],
            'allocation_plan' => new AllocationPlan([new ShipmentDraft($inventory->id, [[
                'purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'qty' => 1,
            ]])]),
            'payment' => [['id' => $method->id, 'driver' => 'manual', 'title' => 'Transfer']],
        ])];
    }

    private function coupon(string $code, int $percent): void
    {
        Discount::query()->create([
            'code' => $code, 'is_active' => true, 'type' => DiscountType::Percentage, 'value' => $percent,
            'apply_to' => DiscountApplyTo::Order->value, 'min_required' => DiscountRequirement::None->value,
            'eligibility' => DiscountEligibility::Everyone->value, 'usage_limit' => null, 'total_use' => 0,
            'start_at' => now()->subDay(), 'end_at' => now()->addDay(),
        ]);
    }
}
