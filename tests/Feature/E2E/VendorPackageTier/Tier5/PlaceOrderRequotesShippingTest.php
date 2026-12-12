<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier5;

use App\Actions\Checkout\AttachCartShippingAddress;
use App\Actions\Shipping\IssueOrderFulfillment;
use App\Models\OrderShipment;
use App\Models\Price;
use App\Models\Product;
use App\Models\User;
use App\Support\CustomerCheckoutState;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Request;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\AddressType;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Tests\Feature\E2E\VendorPackageTier\Support\KomerceHttpFakeBuilder;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;

/**
 * Placing an order sells the courier and price checkout offers at that
 * moment, not the ones it offered when the buyer picked: a pick the provider
 * withdrew or repriced once its quote expired, a pick bound to a carrier row
 * staff withdrew, and a fallback store rate the recovered provider replaced
 * are all refused (web and app), and nothing is reserved for them.
 *
 * Neither is an order written from a checkout that changed while the
 * provider was answering: another address saved meanwhile, a courier or
 * store rate staff switched off or repriced meanwhile, or goods repriced
 * meanwhile. The provider prices each parcel's goods at today's prices.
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

    /**
     * Prices the tariffs by the goods value Komerce is asked for, instead of
     * $tariffs.
     *
     * @var (Closure(int): list<array<string, mixed>>)|null
     */
    private ?Closure $tariffsForValue = null;

    /**
     * Runs once, when Komerce is next asked for a tariff: what happens in
     * another request while the provider answers.
     */
    private ?Closure $whileQuoting = null;

    private Product $product;

    /** The id of the web buyer's session (inBrowserSession()). */
    private string $browserSession = '';

    /** Where the web buyer's session is saved (inBrowserSession()). */
    private string $sessionStore = 'database';

    /** The order lock another submit of the same cart holds. */
    private ?Lock $otherSubmit = null;

    /** The product's catalog price now. */
    private int $price = 100000;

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

    #[DataProvider('channels')]
    public function test_an_address_saved_while_the_provider_answers_is_not_overwritten_by_the_order(string $channel): void
    {
        $this->quoteThroughDelivery();
        $buyer = $this->buyerWhoPicked($channel, 'jne:JNEFlat');
        $this->travel(11)->minutes();

        $this->whileQuoting = fn () => $this->saveAddressElsewhere($channel, $buyer, [
            'street_address' => 'Jl. Kebon Sirih No. 9',
            'pin_point' => '-6.1862,106.8341',
        ]);

        $this->assertRefused($this->placeOrder($channel, $buyer), $channel, 'Checkout Anda berubah. Periksa lagi alamat dan opsi pengiriman.');

        // What the other request saved stays the checkout: the new street,
        // and no courier until one is picked for it.
        $checkout = $channel === 'web' ? session()->get('checkout') : resolve(CustomerCheckoutState::class)->get($buyer);
        $this->assertSame('Jl. Kebon Sirih No. 9', data_get($checkout, 'shipping_address.street_address'));
        $this->assertNull(data_get($checkout, 'shipping_option'));
        $this->assertSame('Jl. Kebon Sirih No. 9', Cart::query()->sole()->addresses()->where('type', AddressType::Shipping)->value('address_1'));

        // Picked again for it, the parcel goes to the new street.
        $this->pick($channel, $buyer, 'jne:JNEFlat');
        $this->placeOrderOk($channel, $buyer);

        $this->assertSame('Jl. Kebon Sirih No. 9', $this->orderedStreet());
    }

    public function test_the_same_address_saved_again_in_another_tab_while_the_provider_answers_keeps_the_order(): void
    {
        $this->quoteThroughDelivery();
        $buyer = $this->buyerWhoPicked('web', 'jne:JNEFlat');
        $this->travel(11)->minutes();

        $this->whileQuoting = fn () => $this->saveAddressElsewhere('web', $buyer, []);

        $this->placeOrderOk('web', $buyer);

        $this->assertSame('Jl. Merdeka No. 1', $this->orderedStreet());
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function refusals(): array
    {
        return [
            'refused for the address saved meanwhile' => [false],
            'refused because another submit holds the order' => [true],
        ];
    }

    /**
     * A browser keeps one session: a refused submit saves its session after
     * the tab that changed the address, and must not put the street and
     * courier it read back over it.
     */
    #[DataProvider('refusals')]
    public function test_a_submit_refused_after_another_tab_saved_an_address_keeps_that_address(bool $anotherSubmit): void
    {
        $this->inBrowserSession();
        $this->quoteThroughDelivery();
        $buyer = $this->buyerWhoPicked('web', 'jne:JNEFlat');
        $this->travel(11)->minutes();

        $this->whileQuoting = function () use ($buyer, $anotherSubmit): void {
            $this->saveAddressElsewhere('web', $buyer, ['street_address' => 'Jl. Kebon Sirih No. 9', 'pin_point' => '-6.1862,106.8341']);

            if ($anotherSubmit) {
                $this->otherSubmit = Cache::lock('checkout.create-order.'.Cart::query()->sole()->id, 10);
                $this->otherSubmit->get();
            }
        };

        $this->assertRefused($this->placeOrder('web', $buyer), 'web', $anotherSubmit ? 'Checkout sedang diproses.' : 'Checkout Anda berubah. Periksa lagi alamat dan opsi pengiriman.');
        $this->otherSubmit?->release();

        // The browser's session still holds the new street, with no courier.
        $this->assertSame('Jl. Kebon Sirih No. 9', data_get($this->storedCheckout(), 'shipping_address.street_address'));
        $this->assertNull(data_get($this->storedCheckout(), 'shipping_option'));

        // Submitted again without a courier for it, nothing is ordered.
        $this->assertRefused($this->placeOrder('web', $buyer), 'web', 'Sesi checkout belum lengkap atau sudah kedaluwarsa.');

        $this->pick('web', $buyer, 'jne:JNEFlat');
        $this->placeOrderOk('web', $buyer);

        $this->assertSame('Jl. Kebon Sirih No. 9', $this->orderedStreet());
    }

    /**
     * A submit refused for its payment method, while another tab saved an
     * address, leaves that address: retried with a method the store takes,
     * it orders nothing to the street the other tab replaced.
     */
    public function test_a_submit_refused_for_its_method_after_another_tab_saved_an_address_keeps_that_address(): void
    {
        $this->inBrowserSession();
        $this->quoteThroughDelivery();
        $buyer = $this->buyerWhoPicked('web', 'jne:JNEFlat');

        $this->whileListingMethods(fn () => $this->saveAddressElsewhere('web', $buyer, ['street_address' => 'Jl. Kebon Sirih No. 9', 'pin_point' => '-6.1862,106.8341']));

        $this->actingAs($buyer)
            ->from(route('shop.checkout.index', ['step' => 3]))
            ->post(route('shop.checkout.place-order'), ['payment_method_id' => 999999, 'expected_total' => 112000])
            ->assertSessionHasErrors('payment_method_id');

        // No courier was picked for the new street.
        $this->assertRefused($this->placeOrder('web', $buyer), 'web', 'Sesi checkout belum lengkap atau sudah kedaluwarsa.');

        $this->pick('web', $buyer, 'jne:JNEFlat');
        $this->placeOrderOk('web', $buyer);

        $this->assertSame('Jl. Kebon Sirih No. 9', $this->orderedStreet());
    }

    /**
     * A checkout page still asking the couriers when another tab saved an
     * address saves the browser session after that tab: the checkout keeps
     * the new street, and the next submit orders nothing to the old one.
     */
    public function test_a_checkout_page_quoting_while_another_tab_saved_an_address_leaves_that_address(): void
    {
        $this->inBrowserSession();
        $this->quoteThroughDelivery();
        $buyer = $this->buyerWhoPicked('web', 'jne:JNEFlat');
        $this->travel(11)->minutes();

        $this->whileQuoting = fn () => $this->saveAddressElsewhere('web', $buyer, ['street_address' => 'Jl. Kebon Sirih No. 9', 'pin_point' => '-6.1862,106.8341']);
        $this->webLoadCheckout($buyer, 3)->assertOk();

        $this->assertRefused($this->placeOrder('web', $buyer), 'web', 'Sesi checkout belum lengkap atau sudah kedaluwarsa.');
        $this->webLoadCheckout($buyer)->assertInertia(
            fn (Assert $page) => $page->where('shippingAddress.street_address', 'Jl. Kebon Sirih No. 9')->where('selectedDeliveryOption', null),
        );

        $this->pick('web', $buyer, 'jne:JNEFlat');
        $this->placeOrderOk('web', $buyer);

        $this->assertSame('Jl. Kebon Sirih No. 9', $this->orderedStreet());
    }

    /**
     * The app's checkout, asking the couriers when another request saved an
     * address, drops a pick the couriers repriced without bringing back the
     * address it read.
     */
    public function test_an_app_checkout_quoting_while_another_request_saved_an_address_leaves_that_address(): void
    {
        $this->quoteThroughDelivery();
        $buyer = $this->buyerWhoPicked('app', 'jne:JNEFlat');
        $this->travel(11)->minutes();
        $this->tariffs = [self::tariff('JNE', 'JNEFlat', 15000)];

        $this->whileQuoting = fn () => $this->saveAddressElsewhere('app', $buyer, ['street_address' => 'Jl. Kebon Sirih No. 9', 'pin_point' => '-6.1862,106.8341']);
        $this->apiLoadCheckout($buyer)->assertOk();

        $this->apiLoadCheckout($buyer)
            ->assertJsonPath('data.shipping_address.street_address', 'Jl. Kebon Sirih No. 9')
            ->assertJsonPath('data.shipping_option', null);

        $this->pick('app', $buyer, 'jne:JNEFlat');
        $this->placeOrderOk('app', $buyer);

        $this->assertSame('Jl. Kebon Sirih No. 9', $this->orderedStreet());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function sessionEnds(): array
    {
        $cases = [];

        foreach (['database', 'cache'] as $store) {
            $cases["{$store} store, while the order is quoted"] = [$store, 'order'];
            $cases["{$store} store, while the payment methods are listed"] = [$store, 'methods'];
            $cases["{$store} store, while the checkout page is quoted"] = [$store, 'page'];
        }

        return $cases;
    }

    /**
     * A session that expired, was evicted or signed out while checkout
     * answered holds no checkout to order from, and the answer neither
     * stores that session again nor hands the browser one that signs it in.
     * A cache store (Redis) writes whatever the request saves; the database
     * store only updates a row that still exists.
     */
    #[DataProvider('sessionEnds')]
    public function test_a_session_removed_while_checkout_answers_sells_nothing_and_stays_signed_out(string $store, string $during): void
    {
        $this->inBrowserSession($store);
        $this->quoteThroughDelivery();
        $buyer = $this->buyerWhoPicked('web', 'jne:JNEFlat');

        // Signed in as a browser is: the session holds the sign-in.
        $this->withSession([Auth::guard('web')->getName() => $buyer->id]);
        $this->webLoadCheckout($buyer, 3)->assertOk();
        $this->travel(11)->minutes();
        $this->assertSame('Jl. Merdeka No. 1', data_get($this->storedSession($this->browserSession), 'checkout.shipping_address.street_address'));
        $this->assertTrue($this->signsIn($this->storedSession($this->browserSession)));

        $endSession = fn () => $this->endStoredSession($this->browserSession);

        match ($during) {
            'order', 'page' => $this->whileQuoting = $endSession,
            'methods' => $this->whileListingMethods($endSession),
        };

        if ($during === 'page') {
            $response = $this->webLoadCheckout($buyer, 3);
        } else {
            $response = $this->placeOrder('web', $buyer);
            $this->assertSame(0, Order::query()->count());
            $this->assertSame(10, (int) $this->product->fresh()->stock);
        }

        $this->assertNull($this->storedSession($this->browserSession), 'The ended session is not stored again.');

        $handed = $response->getCookie((string) config('session.cookie'))?->getValue();
        $this->assertFalse($this->signsIn($handed !== null ? $this->storedSession($handed) : null), 'The session handed to the browser does not sign it in.');
    }

    /**
     * The order stores the pick as the provider quotes it at placement: the
     * same service at the same freight, with today's cashback and fees for
     * Komerce Store Order.
     */
    #[DataProvider('channels')]
    public function test_the_order_books_the_parcel_on_the_terms_quoted_at_placement(string $channel): void
    {
        $this->quoteThroughDelivery();
        $buyer = $this->buyerWhoPicked($channel, 'jne:JNEFlat');

        $this->tariffs = [[...self::tariff('JNE', 'JNEFlat', 12000), 'shipping_cashback' => 1500, 'shipping_cost_net' => 10500]];
        $this->travel(11)->minutes();

        $this->placeOrderOk($channel, $buyer);

        $shipment = OrderShipment::query()->sole();
        $this->assertSame(12000, (int) $shipment->cost);
        $this->assertSame(1500, data_get($shipment->metadata, 'rate.shipping_cashback'));
        $this->assertSame(10500, data_get($shipment->metadata, 'rate.shipping_cost_net'));

        $order = Order::query()->sole();
        $order->update(['payment_status' => PaymentStatus::Paid]);
        resolve(IssueOrderFulfillment::class)->handle($order->fresh());

        Http::assertSent(static fn (Request $request): bool => str_contains($request->url(), '/order/api/v1/orders/store')
            && data_get($request->data(), 'shipping_cost') === 12000
            && data_get($request->data(), 'shipping_cashback') === 1500);
    }

    #[DataProvider('channels')]
    public function test_a_courier_switched_off_while_the_provider_answers_is_not_sold(string $channel): void
    {
        $this->quoteThroughDelivery();
        $buyer = $this->buyerWhoPicked($channel, 'jne:JNEFlat');
        $this->travel(11)->minutes();

        $this->whileQuoting = fn () => $this->fixtures->carriers['jne']->update(['is_enabled' => false]);

        $this->assertRefused($this->placeOrder($channel, $buyer), $channel, 'Opsi pengiriman yang dipilih sudah tidak tersedia.');
    }

    #[DataProvider('channels')]
    public function test_a_courier_taken_out_of_the_zone_while_the_provider_answers_is_not_sold(string $channel): void
    {
        $this->quoteThroughDelivery();
        $buyer = $this->buyerWhoPicked($channel, 'jne:JNEFlat');
        $this->travel(11)->minutes();

        $this->whileQuoting = fn () => $this->fixtures->zone->carriers()->detach($this->fixtures->carriers['jne']->id);

        $this->assertRefused($this->placeOrder($channel, $buyer), $channel, 'Opsi pengiriman yang dipilih sudah tidak tersedia.');
    }

    #[DataProvider('channels')]
    public function test_another_courier_switched_off_while_the_provider_answers_keeps_the_order(string $channel): void
    {
        $this->tariffs = [self::tariff('JNE', 'JNEFlat', 12000), self::tariff('JNT', 'EZ', 11000)];
        $this->quoteThroughDelivery();
        $buyer = $this->buyerWhoPicked($channel, 'jne:JNEFlat');
        $this->travel(11)->minutes();

        $this->whileQuoting = fn () => $this->fixtures->carriers['jnt']->update(['is_enabled' => false]);

        $this->placeOrderOk($channel, $buyer);

        $this->assertSame($this->fixtures->carriers['jne']->id, (int) OrderShipment::query()->sole()->carrier_id);
    }

    #[DataProvider('channels')]
    public function test_a_store_rate_switched_off_while_the_provider_answers_is_not_sold(string $channel): void
    {
        $this->quoteThroughDelivery(['shopper.shipping.combine_zone_options' => true]);
        $buyer = $this->buyerWhoPicked($channel, $this->fixtures->manualOption->id);
        $this->travel(11)->minutes();

        $this->whileQuoting = fn () => $this->fixtures->manualOption->update(['is_enabled' => false]);

        $this->assertRefused($this->placeOrder($channel, $buyer), $channel, 'Opsi pengiriman yang dipilih sudah tidak tersedia.');
    }

    #[DataProvider('channels')]
    public function test_a_store_rate_repriced_while_the_provider_answers_is_picked_again(string $channel): void
    {
        $this->quoteThroughDelivery(['shopper.shipping.combine_zone_options' => true]);
        $buyer = $this->buyerWhoPicked($channel, $this->fixtures->manualOption->id);
        $this->travel(11)->minutes();

        $this->whileQuoting = fn () => $this->fixtures->manualOption->update(['price' => 18000]);

        $this->assertRefused($this->placeOrder($channel, $buyer), $channel, 'Ongkos kirim kurir yang dipilih berubah. Pilih lagi opsi pengirimannya.');
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function clients(): array
    {
        return [
            'web' => ['web', true],
            'app' => ['app', true],
            'app build without expected_total' => ['app', false],
        ];
    }

    #[DataProvider('clients')]
    public function test_the_provider_prices_the_goods_at_todays_price(string $channel, bool $confirmsTotal): void
    {
        $this->tariffsForValue = static fn (int $itemValue): array => [self::tariff('JNE', 'JNEFlat', $itemValue >= 200000 ? 20000 : 12000)];
        $this->quoteThroughDelivery();
        $buyer = $this->buyerWhoPicked($channel, 'jne:JNEFlat');

        $this->setProductPrice(200000);
        $this->travel(11)->minutes();

        $this->assertRefused($this->placeOrderShown($channel, $buyer, 112000, $confirmsTotal), $channel, 'Ongkos kirim kurir yang dipilih berubah. Pilih lagi opsi pengirimannya.');
        $this->assertSame(200000, $this->lastQuotedItemValue());

        // Picked again, the order charges the goods and the freight for them.
        $this->pick($channel, $buyer, 'jne:JNEFlat');
        $this->placeOrderOk($channel, $buyer);

        $this->assertSame(20000, (int) OrderShipment::query()->sole()->cost);
        $this->assertSame(220000, (int) Order::query()->sole()->price_amount);
    }

    #[DataProvider('clients')]
    public function test_goods_repriced_while_the_provider_answers_are_not_sold_with_freight_for_the_old_price(string $channel, bool $confirmsTotal): void
    {
        $this->quoteThroughDelivery();
        $buyer = $this->buyerWhoPicked($channel, 'jne:JNEFlat');
        $this->travel(11)->minutes();

        $this->whileQuoting = fn () => $this->setProductPrice(200000);

        $this->assertRefused($this->placeOrderShown($channel, $buyer, 112000, $confirmsTotal), $channel, 'Harga di keranjangmu berubah. Periksa lagi ongkos kirim dan total pesananmu sebelum membuat pesanan.');
        $this->assertSame(100000, $this->lastQuotedItemValue());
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
            function (Request $request) {
                if (($whileQuoting = $this->whileQuoting) !== null) {
                    $this->whileQuoting = null;
                    $whileQuoting();
                }

                $tariffs = $this->tariffsForValue !== null
                    ? ($this->tariffsForValue)((int) ($request->data()['item_value'] ?? 0))
                    : $this->tariffs;

                return $tariffs === null
                    ? Http::response(['meta' => ['code' => 500, 'status' => 'failed', 'message' => 'Upstream error'], 'data' => []], 500)
                    : Http::response([
                        'meta' => ['code' => 200, 'status' => 'success'],
                        'data' => ['calculate_reguler' => $tariffs, 'calculate_cargo' => [], 'calculate_instant' => []],
                    ]);
            },
        )->apply();
    }

    /**
     * Another request saves the shipping address: the app through its
     * endpoint, the web from a second tab of the same session (it stores the
     * session the in-flight request read, with the address saved, before the
     * in-flight request stores its own).
     *
     * @param  array<string, mixed>  $changes
     */
    private function saveAddressElsewhere(string $channel, User $buyer, array $changes): void
    {
        if ($channel === 'app') {
            $this->apiSaveShippingAddress($buyer, $changes)->assertOk();

            return;
        }

        $tab = clone app('session.store');
        $address = [...(array) $tab->get('checkout.shipping_address'), ...$changes];

        if ($changes !== []) {
            $tab->forget(['checkout.shipping_option', 'checkout.shipping_options_by_shipment', 'checkout.allocation_plan', 'checkout.payment']);
        }

        $tab->put('checkout.shipping_address', $address);
        $tab->save();
        resolve(AttachCartShippingAddress::class)->handle(Cart::query()->sole(), $address);
    }

    /**
     * The web buyer's browser: every request carries the same session
     * cookie, and the session is saved in the database, or in a cache store
     * as Redis keeps it.
     *
     * @param  'database'|'cache'  $store
     */
    private function inBrowserSession(string $store = 'database'): void
    {
        $this->sessionStore = $store;

        if ($store === 'cache') {
            $this->app['session']->extend('cache', fn (Application $app): CacheBasedSessionHandler => new CacheBasedSessionHandler(
                $app['cache']->store('array'),
                (int) config('session.lifetime'),
            ));
        }

        config(['session.driver' => $store]);
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');

        $this->browserSession = Str::random(40);
        $this->withCookie((string) config('session.cookie'), $this->browserSession);
    }

    /**
     * The checkout the store holds for the browser's session; null when it
     * holds no session.
     *
     * @return array<string, mixed>|null
     */
    private function storedCheckout(): ?array
    {
        $session = $this->storedSession($this->browserSession);

        return $session === null ? null : (array) ($session['checkout'] ?? []);
    }

    /**
     * The session the store holds under this id; null when it holds none.
     *
     * @return array<string, mixed>|null
     */
    private function storedSession(string $id): ?array
    {
        $payload = $this->sessionStore === 'cache'
            ? Cache::store('array')->get($id)
            : DB::table('sessions')->where('id', $id)->value('payload');

        if (! is_string($payload) || $payload === '') {
            return null;
        }

        return (array) json_decode($this->sessionStore === 'cache' ? $payload : (string) base64_decode($payload), true);
    }

    private function endStoredSession(string $id): void
    {
        $this->sessionStore === 'cache'
            ? Cache::store('array')->forget($id)
            : DB::table('sessions')->where('id', $id)->delete();
    }

    /**
     * @param  array<string, mixed>|null  $session
     */
    private function signsIn(?array $session): bool
    {
        return $session !== null && collect(array_keys($session))->contains(static fn (string $key): bool => str_starts_with($key, 'login_web_'));
    }

    /**
     * Runs $then once, when checkout next lists the store's payment methods:
     * what happens in another request meanwhile.
     */
    private function whileListingMethods(Closure $then): void
    {
        $pending = true;

        PaymentMethod::retrieved(static function () use (&$pending, $then): void {
            if ($pending) {
                $pending = false;
                $then();
            }
        });
    }

    private function orderedStreet(): ?string
    {
        return Order::query()->sole()->shippingAddress?->street_address;
    }

    private function setProductPrice(int $amount): void
    {
        $this->price = $amount;
        Price::query()
            ->where('priceable_type', $this->product->getMorphClass())
            ->where('priceable_id', $this->product->id)
            ->update(['amount' => $amount]);
    }

    private function lastQuotedItemValue(): int
    {
        $requests = Http::recorded(static fn (Request $request): bool => str_contains($request->url(), '/tariff/api/v1/calculate'));

        return (int) ($requests->last()[0]->data()['item_value'] ?? 0);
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

    /**
     * Placed for the total the page showed; an app build released before
     * expected_total confirms none.
     */
    private function placeOrderShown(string $channel, User $buyer, int $shownTotal, bool $confirmsTotal = true): TestResponse
    {
        $manual = $this->fixtures->paymentMethods['manual']->id;

        if ($channel === 'web') {
            return $this->actingAs($buyer)
                ->from(route('shop.checkout.index', ['step' => 3]))
                ->post(route('shop.checkout.place-order'), ['payment_method_id' => $manual, 'expected_total' => $shownTotal]);
        }

        return $this->apiAs($buyer)->postJson('/api/v1/checkout/place-order', [
            'payment_method_id' => $manual,
            ...($confirmsTotal ? ['expected_total' => $shownTotal] : []),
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

        return $this->price + (int) data_get($state, 'shipping_option.0.amount', data_get($state, 'shipping_option.0.price', 0));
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
