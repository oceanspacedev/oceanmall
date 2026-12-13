<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\DTO\AllocationPlan;
use App\DTO\ShipmentDraft;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Tests\PostgresRaceTestCase;

/**
 * Buy Now absorbs the device's guest cart (X-Cart-Token) in the same locked
 * transaction that replaces the account cart's lines, holding the customer
 * first and then both carts, the lower id first (the order of the login
 * merge and place order). On PostgreSQL with two real sessions
 * (PostgresRaceTestCase; the second one is cart-race-actor.php):
 *
 *   - Buy Now waiting for place order of the shown cart finds it ordered
 *     and changes nothing (409): not the order, not the guest cart.
 *   - A login merge that read the guest cart before Buy Now absorbed it
 *     waits for Buy Now at the customer and then finds nothing to merge:
 *     the one unit bought stays one unit.
 *
 * Neither deadlocks (40P01).
 */
final class BuyNowGuestAbsorbPostgresTest extends PostgresRaceTestCase
{
    private Product $product;

    private Zone $zone;

    public function test_buy_now_waiting_for_an_order_of_the_shown_cart_changes_nothing(): void
    {
        [$cart, $checkout, $buyer, $method] = $this->cartReadyToOrder();
        $guest = $this->guestCart($token = (string) Str::uuid(), 3);

        $race = $this->orderWhile(
            static fn (QueryExecuted $query): bool => str_starts_with($query->sql, 'select "id" from "sh_carts"') && str_contains($query->sql, 'for update'),
            $cart,
            $checkout,
            ['buy-now', (string) $buyer->id, (string) $this->product->id, (string) $cart->id, $token],
        );

        $this->assertTrue($race['paused'], 'The order held the cart.');
        $this->assertNull($race['error'], 'The order was aborted: '.($race['error']?->getMessage() ?? ''));
        $this->assertNotSame('40P01', $race['actor']['sqlstate'] ?? null, 'Buy Now deadlocked with the order: '.$race['actor_output']);
        $this->assertMatchesRegularExpression('/^select "id" from "sh_carts" where "sh_carts"\."id" = (\$1|\d+) limit 1 for update$/', (string) $race['waited_at'], 'Buy Now waits for the order at the cart: '.$race['actor_output']);
        $this->assertSame(409, $race['actor']['status'] ?? null, 'Buy Now found the cart ordered: '.$race['actor_output']);
        $this->assertSame(1, Order::query()->count());
        $this->assertSame([$this->product->id => 1], $this->contents($cart), 'The ordered cart keeps its line.');
        $this->assertSame([$this->product->id => 3], $this->contents($guest), 'The refused Buy Now absorbed nothing.');
        $this->assertNotNull($method);
    }

    public function test_a_login_merge_that_read_the_guest_cart_waits_for_buy_now_and_merges_nothing(): void
    {
        $this->catalog();
        $buyer = User::factory()->create();
        $account = Cart::query()->create(['currency_code' => shopper_currency(), 'zone_id' => $this->zone->id, 'customer_id' => $buyer->id]);
        $account->lines()->create(['purchasable_type' => $this->product->getMorphClass(), 'purchasable_id' => $this->product->id, 'quantity' => 1, 'unit_price_amount' => 50000]);
        $guest = $this->guestCart($token = (string) Str::uuid(), 3);

        $buyNow = $this->backendPid();
        $login = $this->actor(['login-merge', (string) $buyer->id, $token]);
        $connection = DB::getDefaultConnection();
        $paused = false;
        $waitedAt = null;

        // Buy Now holds the customer and the first cart; the login (which
        // already found the guest cart) asks for the customer.
        DB::listen(function (QueryExecuted $query) use ($login, $buyNow, $connection, &$paused, &$waitedAt): void {
            if ($paused || $query->connectionName !== $connection || DB::transactionLevel() < 1
                || ! str_starts_with($query->sql, 'select "id" from "sh_carts"') || ! str_contains($query->sql, 'for update')) {
                return;
            }

            $paused = true;
            $login->start();
            $waitedAt = $this->lockWaitOf($login, $buyNow);
        });

        Sanctum::actingAs($buyer);
        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/cart/buy-now', ['product_id' => $this->product->id, 'quantity' => 1, 'cart_id' => $account->id])
            ->assertOk()
            ->assertJsonPath('data.id', $account->id);
        $login->wait();
        $merged = $this->lastJsonLine($login->getOutput());

        $this->assertTrue($paused, 'Buy Now held the carts.');
        $this->assertMatchesRegularExpression('/^select "id" from "users" where "users"\."id" = (\$1|\d+) limit 1 for no key update$/', (string) $waitedAt, 'The login waits for Buy Now at the customer: '.$login->getOutput().$login->getErrorOutput());
        $this->assertSame($account->id, $merged['outcome'] ?? null, 'The login shows the account cart: '.$login->getOutput().$login->getErrorOutput());
        $this->assertNull(Cart::query()->find($guest->id), 'Buy Now absorbed the guest cart.');
        $this->assertSame([$this->product->id => 1], $this->contents($account), 'The unit bought stays one unit.');
        $this->assertSame([$account->id], Cart::query()->where('customer_id', $buyer->id)->whereNull('completed_at')->pluck('id')->all());
    }

    private function catalog(): Country
    {
        $currency = $this->sellInRupiah();
        $country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);
        $this->zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $this->zone->countries()->attach($country->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        $this->product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 50000, 'currency_id' => $currency->id]);
        $this->product->mutateStock($inventory->id, 10);

        return $country;
    }

    /**
     * @return array{0: Cart, 1: array<string, mixed>, 2: User, 3: PaymentMethod}
     */
    private function cartReadyToOrder(): array
    {
        $country = $this->catalog();
        $inventory = Inventory::query()->where('is_default', true)->firstOrFail();

        Sanctum::actingAs($buyer = User::factory()->create());
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertOk();
        $cart = Cart::query()->where('customer_id', $buyer->id)->whereNull('completed_at')->firstOrFail();
        $method = PaymentMethod::factory()->create(['driver' => 'manual', 'is_enabled' => true]);

        return [$cart, $this->storeCheckout($cart, [
            'shipping_address' => [
                'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
                'postal_code' => '10110', 'city' => 'Jakarta', 'country_id' => $country->id, 'phone_number' => '081234567890',
            ],
            'shipping_option' => [$this->pickedStoreOption($this->zone, $country->id, 10000)],
            'allocation_plan' => new AllocationPlan([new ShipmentDraft($inventory->id, [[
                'purchasable_type' => $this->product->getMorphClass(), 'purchasable_id' => $this->product->id, 'qty' => 1,
            ]])]),
            'payment' => [['id' => $method->id, 'driver' => 'manual', 'title' => 'Transfer']],
        ]), $buyer, $method];
    }

    private function guestCart(string $token, int $quantity): Cart
    {
        $guest = Cart::query()->create(['currency_code' => shopper_currency(), 'zone_id' => $this->zone->id, 'metadata' => ['guest_token' => $token]]);
        $guest->lines()->create(['purchasable_type' => $this->product->getMorphClass(), 'purchasable_id' => $this->product->id, 'quantity' => $quantity, 'unit_price_amount' => 50000]);

        return $guest;
    }

    /**
     * @return array<int, int> product id => quantity
     */
    private function contents(Cart $cart): array
    {
        return $cart->lines()->pluck('quantity', 'purchasable_id')->map(static fn (mixed $quantity): int => (int) $quantity)->all();
    }
}
