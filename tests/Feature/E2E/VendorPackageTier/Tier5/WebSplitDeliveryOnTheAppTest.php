<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier5;

use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Models\Order;
use Tests\Feature\E2E\VendorPackageTier\Support\KomerceHttpFakeBuilder;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;

/**
 * A cart split over two warehouses, its couriers picked on the website, then
 * paid from the app. The app reads the delivery price from
 * shipping_option.amount; the website stored the package sum as `price`
 * only, so the app showed free shipping and every order it sent was refused
 * for the total the server charged.
 */
final class WebSplitDeliveryOnTheAppTest extends VendorPackageTierTestCase
{
    private Product $nearby;

    private Product $faraway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->nearby = $this->fixtures->createStockedProduct(100000, 10, 500, $this->fixtures->inventory);
        $this->faraway = $this->fixtures->createStockedProduct(50000, 10, 500, $this->fixtures->ensureSecondInventory());
        $this->applyTier('delivery_only')->withRoute(
            KomerceHttpFakeBuilder::DELIVERY_BASE.'/tariff/api/v1/calculate*',
            static fn (Request $request) => Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => ['calculate_reguler' => [[
                    'shipping_name' => 'JNE',
                    'service_name' => 'JNEFlat',
                    'weight' => 1,
                    'is_cod' => true,
                    'shipping_cost' => 15000,
                    'shipping_cashback' => 0,
                    'shipping_cost_net' => 15000,
                    'grandtotal' => 115000,
                    'service_fee' => 0,
                    'etd' => '1-2 day',
                ]], 'calculate_cargo' => [], 'calculate_instant' => []],
            ]),
        )->apply();
    }

    public function test_the_app_pays_the_freight_of_packages_picked_on_the_website(): void
    {
        $buyer = $this->webBuyerWhoPickedBothPackages();

        $app = $this->apiLoadCheckout($buyer)->assertOk()->json('data');

        $this->assertSame([30000, 30000], [data_get($app, 'shipping_option.amount'), data_get($app, 'shipping_option.price')]);
        $this->assertAppOrderPlacedFor($buyer, $app, 30000);
    }

    /**
     * A pick stored before the website wrote `amount` is still shown with it.
     */
    public function test_a_split_pick_stored_with_price_only_is_shown_to_the_app_with_its_amount(): void
    {
        $buyer = $this->webBuyerWhoPickedBothPackages();
        $stored = CartCheckout::of(Cart::query()->sole());
        $summary = $stored->shipping_option[0];
        unset($summary['amount']);
        CartCheckout::query()->whereKey($stored->getKey())->update(['shipping_option' => json_encode([$summary])]);

        $app = $this->apiLoadCheckout($buyer)->assertOk()->json('data');

        $this->assertSame([30000, 30000], [data_get($app, 'shipping_option.amount'), data_get($app, 'shipping_option.price')]);
        $this->assertAppOrderPlacedFor($buyer, $app, 30000);
    }

    private function webBuyerWhoPickedBothPackages(): User
    {
        ['user' => $buyer, 'cart' => $cart] = $this->webCustomerWithCart($this->nearby, 1, 100000);
        CartLine::query()->create([
            'cart_id' => $cart->id,
            'purchasable_type' => $this->faraway->getMorphClass(),
            'purchasable_id' => $this->faraway->id,
            'quantity' => 1,
            'unit_price_amount' => 50000,
        ]);
        $this->webSaveShippingAddress($buyer)->assertSessionHasNoErrors();
        $this->webPickShippingOptionsByShipment($buyer, [
            $this->fixtures->inventory->id => 'jne:JNEFlat',
            $this->fixtures->ensureSecondInventory()->id => 'jne:JNEFlat',
        ])->assertSessionHasNoErrors();
        $this->assertCount(2, (array) CartCheckout::of($cart)->shipping_options_by_shipment);

        return $buyer;
    }

    /**
     * The app submits what it shows: the goods plus shipping_option.amount.
     *
     * @param  array<string, mixed>  $app
     */
    private function assertAppOrderPlacedFor(User $buyer, array $app, int $freight): void
    {
        $payable = (int) data_get($app, 'cart.totals.total') + (int) data_get($app, 'shipping_option.amount');

        $this->apiAs($buyer)->postJson('/api/v1/checkout/place-order', [
            'payment_method_id' => (int) $this->fixtures->paymentMethods['manual']->id,
            'expected_total' => $payable,
            'checkout_revision' => $app['checkout_revision'],
        ])->assertCreated();

        $order = Order::query()->sole();
        $metadata = is_array($order->metadata) ? $order->metadata : json_decode((string) $order->metadata, true);
        $this->assertSame($payable, (int) $order->price_amount);
        $this->assertSame($freight, (int) data_get($metadata, 'checkout_totals.shipping'));
    }
}
