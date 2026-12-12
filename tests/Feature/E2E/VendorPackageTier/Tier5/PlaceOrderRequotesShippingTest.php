<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier5;

use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\User;
use App\Support\CustomerCheckoutState;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\Order;
use Tests\Feature\E2E\VendorPackageTier\Support\KomerceHttpFakeBuilder;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;

/**
 * Placing an order sells the courier and price checkout offers at that
 * moment, not the ones it offered when the buyer picked: a pick the provider
 * withdrew or repriced once its quote expired, a pick bound to a carrier row
 * staff withdrew, and a fallback store rate the recovered provider replaced
 * are all refused (web and app), and nothing is reserved for them.
 */
final class PlaceOrderRequotesShippingTest extends VendorPackageTierTestCase
{
    /**
     * Komerce Delivery's regular tariffs for the next quote it is asked for;
     * null answers an outage.
     *
     * @var list<array<string, mixed>>|null
     */
    private ?array $tariffs = null;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->product = $this->fixtures->createStockedProduct(100000, 10, 500);
        $this->tariffs = [self::tariff('JNE', 'JNEFlat', 12000)];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function channels(): array
    {
        return ['web' => ['web'], 'app' => ['app']];
    }

    #[DataProvider('channels')]
    public function test_a_courier_the_provider_stopped_quoting_after_the_quote_expired_is_not_sold(string $channel): void
    {
        $this->quoteThroughDelivery();
        $buyer = $this->buyerWhoPicked($channel, 'jne:JNEFlat');

        $this->tariffs = [self::tariff('JNT', 'EZ', 11000)];
        $this->travel(11)->minutes();

        $this->assertRefused($this->placeOrder($channel, $buyer), $channel, 'Opsi pengiriman yang dipilih sudah tidak tersedia.');
    }

    #[DataProvider('channels')]
    public function test_a_courier_the_provider_repriced_after_the_quote_expired_is_picked_again(string $channel): void
    {
        $this->quoteThroughDelivery();
        $buyer = $this->buyerWhoPicked($channel, 'jne:JNEFlat');

        $this->tariffs = [self::tariff('JNE', 'JNEFlat', 20000)];
        $this->travel(11)->minutes();

        $this->assertRefused($this->placeOrder($channel, $buyer), $channel, 'Ongkos kirim kurir yang dipilih berubah. Pilih lagi opsi pengirimannya.');

        // Picked again at today's price, the order is placed at that price.
        $this->pick($channel, $buyer, 'jne:JNEFlat');
        $this->placeOrderOk($channel, $buyer);

        $this->assertSame(20000, (int) OrderShipment::query()->sole()->cost);
        $this->assertSame(120000, (int) Order::query()->sole()->price_amount);
    }

    #[DataProvider('channels')]
    public function test_a_provider_outage_after_the_quote_expired_sells_nothing(string $channel): void
    {
        $this->quoteThroughDelivery();
        $buyer = $this->buyerWhoPicked($channel, 'jne:JNEFlat');

        $this->tariffs = null;
        $this->travel(11)->minutes();

        $this->assertRefused($this->placeOrder($channel, $buyer), $channel, 'Opsi pengiriman yang dipilih sudah tidak tersedia.');
    }

    #[DataProvider('channels')]
    public function test_a_quote_still_fresh_is_sold_without_asking_the_provider_again(string $channel): void
    {
        $this->quoteThroughDelivery();
        $buyer = $this->buyerWhoPicked($channel, 'jne:JNEFlat');
        $quotesAsked = $this->tariffRequests();

        $this->travel(9)->minutes();
        $this->placeOrderOk($channel, $buyer);

        $shipment = OrderShipment::query()->sole();
        $this->assertSame(12000, (int) $shipment->cost);
        $this->assertSame($this->fixtures->carriers['jne']->id, (int) $shipment->carrier_id);
        // Komerce Delivery fulfils it with the tariff row the buyer picked.
        $this->assertSame('shipping_delivery', data_get($shipment->metadata, 'rate.provider'));
        $this->assertSame($quotesAsked, $this->tariffRequests());
    }

    #[DataProvider('channels')]
    public function test_a_courier_offered_through_the_zone_carrier_is_sold_through_it_when_an_older_row_left_the_zone(string $channel): void
    {
        $this->quoteThroughDelivery();
        $this->fixtures->zone->carriers()->detach($this->fixtures->carriers['jne']->id);
        $attached = $this->carrier('jne', isEnabled: true);
        $this->fixtures->zone->carriers()->attach($attached->id);

        $buyer = $this->buyerWhoPicked($channel, 'jne:JNEFlat');
        $this->placeOrderOk($channel, $buyer);

        $this->assertSame($attached->id, (int) OrderShipment::query()->sole()->carrier_id);
    }

    #[DataProvider('channels')]
    public function test_a_courier_picked_without_a_store_carrier_is_not_sold_once_staff_switch_it_off(string $channel): void
    {
        $this->quoteThroughDelivery();
        $this->fixtures->zone->carriers()->detach($this->fixtures->carriers['jne']->id);
        $this->fixtures->carriers['jne']->delete();

        $buyer = $this->buyerWhoPicked($channel, 'jne:JNEFlat');
        $this->carrier('jne', isEnabled: false);

        $this->assertRefused($this->placeOrder($channel, $buyer), $channel, 'Opsi pengiriman yang dipilih sudah tidak tersedia.');
    }

    #[DataProvider('channels')]
    public function test_a_courier_picked_without_a_store_carrier_is_sold_while_staff_leave_it_alone(string $channel): void
    {
        $this->quoteThroughDelivery();
        $this->fixtures->zone->carriers()->detach($this->fixtures->carriers['jne']->id);
        $this->fixtures->carriers['jne']->delete();

        $buyer = $this->buyerWhoPicked($channel, 'jne:JNEFlat');
        $this->placeOrderOk($channel, $buyer);

        $shipment = OrderShipment::query()->sole();
        $this->assertSame(12000, (int) $shipment->cost);
        $this->assertNull($shipment->carrier_id);
    }

    #[DataProvider('channels')]
    public function test_a_fallback_store_rate_is_not_sold_once_the_provider_quotes_again(string $channel): void
    {
        $this->quoteThroughDelivery(['shopper.shipping.fallback_to_zone_options' => true]);
        $this->tariffs = [];
        $buyer = $this->buyerWhoPicked($channel, $this->fixtures->manualOption->id);

        $this->tariffs = [self::tariff('JNE', 'JNEFlat', 12000)];
        $this->travel(11)->minutes();

        $this->assertRefused($this->placeOrder($channel, $buyer), $channel, 'Opsi pengiriman yang dipilih sudah tidak tersedia.');
    }

    #[DataProvider('channels')]
    public function test_a_fallback_store_rate_is_sold_while_the_provider_still_quotes_nothing(string $channel): void
    {
        $this->quoteThroughDelivery(['shopper.shipping.fallback_to_zone_options' => true]);
        $this->tariffs = [];
        $buyer = $this->buyerWhoPicked($channel, $this->fixtures->manualOption->id);

        $this->travel(11)->minutes();
        $this->placeOrderOk($channel, $buyer);

        $shipment = OrderShipment::query()->sole();
        $this->assertSame(15000, (int) $shipment->cost);
        $this->assertSame('manual', $shipment->driver);
    }

    /**
     * Komerce Delivery quotes the couriers (RajaOngkir's carriers delegate to
     * it), answering with $this->tariffs at the time it is asked.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function quoteThroughDelivery(array $overrides = []): void
    {
        $this->applyTier('delivery_only', $overrides)->withRoute(
            KomerceHttpFakeBuilder::DELIVERY_BASE.'/tariff/api/v1/calculate*',
            fn () => $this->tariffs === null
                ? Http::response(['meta' => ['code' => 500, 'status' => 'failed', 'message' => 'Upstream error'], 'data' => []], 500)
                : Http::response([
                    'meta' => ['code' => 200, 'status' => 'success'],
                    'data' => ['calculate_reguler' => $this->tariffs, 'calculate_cargo' => [], 'calculate_instant' => []],
                ]),
        )->apply();
    }

    /**
     * A buyer of one Rp100.000 product who saved an address and picked a
     * delivery option from the rates checkout showed.
     */
    private function buyerWhoPicked(string $channel, string|int $option): User
    {
        if ($channel === 'web') {
            ['user' => $buyer] = $this->webCustomerWithCart($this->product, 1, 100000);
            $this->webSaveShippingAddress($buyer)->assertSessionHasNoErrors();
        } else {
            $buyer = $this->apiCustomerWithCart($this->product);
            $this->apiSaveShippingAddress($buyer)->assertOk();
        }

        $this->pick($channel, $buyer, $option);

        return $buyer;
    }

    private function pick(string $channel, User $buyer, string|int $option): void
    {
        if ($channel === 'web') {
            $this->webLoadCheckout($buyer, 2)->assertOk();
            $this->webPickShippingOption($buyer, $option)->assertSessionHasNoErrors();

            return;
        }

        $this->apiLoadCheckout($buyer)->assertOk();
        $this->apiPickShippingOption($buyer, $option)->assertOk();
    }

    /**
     * Placed for the total the buyer was shown with the pick.
     */
    private function placeOrder(string $channel, User $buyer): TestResponse
    {
        $manual = $this->fixtures->paymentMethods['manual']->id;

        if ($channel === 'web') {
            return $this->webPlaceOrder($buyer, $manual);
        }

        return $this->apiAs($buyer)->postJson('/api/v1/checkout/place-order', [
            'payment_method_id' => $manual,
            'expected_total' => $this->apiShownTotal($buyer),
        ]);
    }

    private function placeOrderOk(string $channel, User $buyer): void
    {
        $response = $this->placeOrder($channel, $buyer);

        $channel === 'web' ? $response->assertSessionHasNoErrors() : $response->assertCreated();
    }

    /**
     * Goods plus the picked rate, as the app showed it. Read from the stored
     * state: the checkout endpoint would quote again and clear a stale pick.
     */
    private function apiShownTotal(User $buyer): int
    {
        $state = resolve(CustomerCheckoutState::class)->get($buyer);

        return 100000 + (int) data_get($state, 'shipping_option.0.amount', data_get($state, 'shipping_option.0.price', 0));
    }

    private function assertRefused(TestResponse $response, string $channel, string $message): void
    {
        if ($channel === 'web') {
            $response->assertSessionHasErrors(['order' => $message]);
        } else {
            $response->assertUnprocessable()->assertJsonPath('message', $message);
        }

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, OrderShipment::query()->count());
        $this->assertSame(10, (int) $this->product->fresh()->stock);
    }

    private function carrier(string $code, bool $isEnabled): Carrier
    {
        return Carrier::query()->create([
            'slug' => $code.'-'.uniqid(),
            'name' => strtoupper($code).' Express',
            'driver' => 'rajaongkir',
            'is_enabled' => $isEnabled,
            'metadata' => ['courier_code' => $code],
        ]);
    }

    private function tariffRequests(): int
    {
        return Http::recorded(static fn ($request): bool => str_contains($request->url(), '/tariff/api/v1/calculate'))->count();
    }

    /**
     * @return array<string, mixed>
     */
    private static function tariff(string $courier, string $service, int $cost): array
    {
        return [
            'shipping_name' => $courier,
            'service_name' => $service,
            'weight' => 1,
            'is_cod' => false,
            'shipping_cost' => $cost,
            'shipping_cashback' => 0,
            'shipping_cost_net' => $cost,
            'grandtotal' => 100000 + $cost,
            'service_fee' => 0,
            'etd' => '1-2 day',
        ];
    }
}
