<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\CreateOrder;
use App\DTO\AllocationPlan;
use App\DTO\ShipmentDraft;
use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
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
use Symfony\Component\Process\Process;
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

    /**
     * Places the order and, once its transaction ran the statement starting
     * with $pauseAfter, starts the actor and holds the order until the
     * actor's session waits on a lock.
     *
     * @param  array<string, mixed>  $checkout
     * @param  list<string>  $actorArguments
     * @return array{order: Order|null, error: Throwable|null, paused: bool, waited_at: string|null, actor: array<string, mixed>, actor_output: string}
     */
    private function orderWhile(string $pauseAfter, Cart $cart, array $checkout, array $actorArguments): array
    {
        $version = CartCheckout::of($cart)->version();
        $this->assertSame(0, DB::transactionLevel(), 'Nothing wraps the order: the other session must see committed rows.');

        $actor = new Process([PHP_BINARY, __DIR__.'/cart-race-actor.php', ...$actorArguments], base_path(), $this->actorEnvironment(), null, 60);
        $waitedAt = null;
        $paused = false;

        DB::listen(function (QueryExecuted $query) use ($actor, $pauseAfter, &$waitedAt, &$paused): void {
            if ($paused || DB::transactionLevel() < 1 || ! str_starts_with($query->sql, $pauseAfter)) {
                return;
            }

            $paused = true;
            $actor->start();
            $waitedAt = $this->lockWaitOf($actor);
        });

        $order = null;
        $error = null;

        try {
            $order = resolve(CreateOrder::class)->handle($checkout, $cart, null, null, $version);
        } catch (Throwable $e) {
            $error = $e;
        }

        $actor->wait();

        return [
            'order' => $order,
            'error' => $error,
            'paused' => $paused,
            'waited_at' => $waitedAt,
            'actor' => $this->lastJsonLine($actor->getOutput()),
            'actor_output' => $actor->getOutput().$actor->getErrorOutput(),
        ];
    }

    /**
     * @param  array{order: Order|null, error: Throwable|null, paused: bool, waited_at: string|null, actor: array<string, mixed>, actor_output: string}  $race
     */
    private function assertCartChangeWaitedForTheOrder(array $race): void
    {
        $this->assertTrue($race['paused'], 'The order ran the statement inside its transaction.');
        $this->assertNull($race['error'], 'The order was aborted: '.($race['error']?->getMessage() ?? ''));
        $this->assertNotSame('40P01', $race['actor']['sqlstate'] ?? null, 'The cart change deadlocked with the order: '.($race['actor']['message'] ?? ''));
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
