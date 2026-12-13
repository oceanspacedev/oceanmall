<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\DTO\AllocationPlan;
use App\DTO\ShipmentDraft;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Tests\PostgresRaceTestCase;

/**
 * A signed-in buyer orders the guest cart the session still holds while
 * the account is deleted on another device, on PostgreSQL with two real
 * sessions (PostgresRaceTestCase; the deletion is cart-race-actor.php).
 *
 * The order takes the guest cart for the buyer inside its transaction,
 * holding the customer first and then the cart (users → carts), as the
 * deletion does: the deletion waits for the order at the customer, then
 * finds the order active and refuses. Before, the order wrote the
 * customer onto the cart before its transaction, without the customer
 * lock, and the deletion could delete the adopted cart under it.
 */
final class GuestCartOrderDuringAccountDeletionPostgresTest extends PostgresRaceTestCase
{
    public function test_the_deletion_waits_for_the_order_at_the_customer(): void
    {
        Http::preventStrayRequests();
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

        $guest = Cart::query()->create(['currency_code' => $code, 'zone_id' => $zone->id]);
        $guest->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'quantity' => 1, 'unit_price_amount' => 50000]);
        $method = PaymentMethod::factory()->create(['driver' => 'manual', 'is_enabled' => true]);
        $checkout = $this->storeCheckout($guest, [
            'shipping_address' => [
                'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
                'postal_code' => '10110', 'city' => 'Jakarta', 'country_id' => $country->id, 'phone_number' => '081234567890',
            ],
            'shipping_option' => [$this->pickedStoreOption($zone, $country->id, 10000)],
            'allocation_plan' => new AllocationPlan([new ShipmentDraft($inventory->id, [[
                'purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'qty' => 1,
            ]])]),
            'payment' => [['id' => $method->id, 'driver' => 'manual', 'title' => 'Transfer']],
        ]);

        $buyer = User::factory()->create();
        $this->actingAs($buyer);

        $result = $this->orderWhile(static fn (QueryExecuted $query): bool => str_ends_with($query->sql, 'for no key update'), $guest, $checkout, ['delete-account', (string) $buyer->id]);

        $this->assertTrue($result['paused'], 'The order held the customer.');
        $this->assertNull($result['error'], 'The order was refused: '.($result['error']?->getMessage() ?? ''));
        $this->assertMatchesRegularExpression('/^select "id" from "users" where "users"\."id" = (\$1|\d+) limit 1 for no key update$/', (string) $result['waited_at'], 'The deletion waits for the order at the customer.');
        $this->assertSame(ValidationException::class, $result['actor']['error'] ?? null, 'The deletion refuses an account with an active order: '.$result['actor_output']);
        $order = Order::query()->sole();
        $this->assertSame($buyer->id, (int) $order->customer_id);
        $this->assertSame([$buyer->id, true], [(int) $guest->refresh()->customer_id, $guest->completed_at !== null]);
        $this->assertModelExists($buyer);
    }
}
