<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Warehouse\SuggestAllocation;
use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Shopper\Cart\Exceptions\InsufficientStockException;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Events\Orders\OrderPaid;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Shopper\Payment\Facades\Payment;
use Tests\Support\CardPayDriver;
use Tests\TestCase;

/**
 * Every checkout read plans the cart again. A plan that cannot be read for a
 * reason that says nothing about the cart (a query or a provider failing) is
 * reported, and the courier and the card payment the buyer prepared stay: the
 * card is not paid back for a cart that did not change. Only a cart no
 * warehouse can ship drops the courier.
 */
final class PlanReadFailureTest extends TestCase
{
    use RefreshDatabase;

    public const string FAILURE = 'SQLSTATE[HY000]: General error: the warehouse read timed out';

    public const string RETRY_HINT = 'Gagal mengambil tarif ongkir (gangguan koneksi ke layanan pengiriman). Silakan muat ulang halaman atau coba lagi beberapa saat.';

    public const string STOCK_HINT = 'Stok produk di keranjang tidak dapat dipenuhi oleh lokasi gudang toko saat ini.';

    private CardPayDriver $driver;

    private PaymentMethod $card;

    private PaymentMethod $transfer;

    private CarrierOption $option;

    private Inventory $inventory;

    private Product $charger;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
        Event::fake([OrderPaid::class]);

        $this->driver = new CardPayDriver;
        $driver = $this->driver;
        Payment::extend('cardpay', static fn (): CardPayDriver => $driver);
        config()->set('shopper.payment.drivers.cardpay.enabled', true);

        $manifest = public_path('build/manifest.json');
        $this->withHeader('X-Inertia-Version', file_exists($manifest) ? hash_file('xxh128', $manifest) : '');

        $currency = $this->sellInRupiah();
        $country = Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);

        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        $this->option = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $zone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);

        $this->card = PaymentMethod::factory()->create(['title' => 'Kartu', 'slug' => 'kartu', 'driver' => 'cardpay', 'is_enabled' => true]);
        $this->transfer = PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->paymentMethods()->attach([$this->card->id, $this->transfer->id]);

        $this->inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);

        $this->charger = Product::factory()->standard()->create(['name' => 'Charger 20W', 'published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $this->charger->mutateStock($this->inventory->id, 10);
        Price::query()->create([
            'priceable_type' => $this->charger->getMorphClass(),
            'priceable_id' => $this->charger->id,
            'amount' => 50000,
            'currency_id' => $currency->id,
        ]);
    }

    public function test_the_web_checkout_keeps_the_courier_and_the_card_payment_when_the_plan_cannot_be_read(): void
    {
        $this->driver->refunds = true;
        $this->pickCourierOnWeb();
        $this->post(route('shop.checkout.prepare-payment'), ['cart_id' => $this->shownCartId(), 'payment_method_id' => $this->card->id])->assertSessionHasNoErrors();
        $shown = $this->checkoutRevision();
        Exceptions::fake();

        $this->planReadFails();
        $this->get(route('shop.checkout.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('paymentAction.driver', 'cardpay')
            ->where('selectedPaymentMethod', $this->card->id)
            ->where('shippingRatesHint', self::RETRY_HINT)
            ->has('confirmation.shipping', 1));

        Exceptions::assertReported(static fn (RuntimeException $e): bool => $e->getMessage() === self::FAILURE);
        $this->assertNotNull(CartCheckout::query()->sole()->shipping_option, 'The courier stays.');
        $this->assertSame($shown, $this->checkoutRevision());

        // A courier picked meanwhile is refused, reported and changes nothing.
        $this->post(route('shop.checkout.shipping-option'), ['checkout_revision' => $shown, 'service_code' => (string) $this->option->id])
            ->assertSessionHasErrors('service_code');
        Exceptions::assertReportedCount(2);
        $this->assertSame($shown, $this->checkoutRevision());

        // The warehouses answer again by the time the card comes back.
        $this->planReadRecovers();
        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))->assertSessionHasNoErrors();
        $this->assertSame([], $this->driver->refunded, 'The card is not paid back.');
        $this->assertSame(PaymentStatus::Paid, Order::query()->sole()->payment_status);
    }

    public function test_the_web_checkout_drops_the_courier_of_a_cart_no_warehouse_can_ship(): void
    {
        $this->pickCourierOnWeb();
        Exceptions::fake();

        $this->charger->mutateStock($this->inventory->id, -10);
        $this->get(route('shop.checkout.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('shippingRatesHint', self::STOCK_HINT));

        $this->assertNull(CartCheckout::query()->sole()->shipping_option, 'The page asks for the courier again.');
        Exceptions::assertNotReported(InsufficientStockException::class);
    }

    public function test_the_app_checkout_keeps_the_courier_when_the_plan_cannot_be_read(): void
    {
        $this->pickCourierOnApp();
        $shown = $this->getJson('/api/v1/checkout')->assertOk()->json('data.checkout_revision');
        Exceptions::fake();

        $this->planReadFails();
        $checkout = $this->getJson('/api/v1/checkout')->assertOk();

        Exceptions::assertReported(static fn (RuntimeException $e): bool => $e->getMessage() === self::FAILURE);
        $this->assertNotNull($checkout->json('data.shipping_option'), 'The app keeps the courier.');
        $this->assertSame('unavailable', $checkout->json('data.shipping_rates_failure.reason'));
        $this->assertSame(self::RETRY_HINT, $checkout->json('data.shipping_rates_hint'));
        $this->assertNotNull(CartCheckout::query()->sole()->shipping_option);
        $this->assertSame($shown, $checkout->json('data.checkout_revision'));

        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id, 'checkout_revision' => $shown])->assertStatus(422);
        Exceptions::assertReportedCount(2);
        $this->assertSame($shown, CartCheckout::query()->sole()->version());

        $this->planReadRecovers();
        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->transfer->id, 'checkout_revision' => $shown])->assertCreated();
    }

    public function test_the_app_checkout_drops_the_courier_of_a_cart_no_warehouse_can_ship(): void
    {
        $this->pickCourierOnApp();
        Exceptions::fake();

        $this->charger->mutateStock($this->inventory->id, -10);
        $checkout = $this->getJson('/api/v1/checkout')->assertOk();

        $this->assertNull($checkout->json('data.shipping_option'), 'The app asks for the courier again.');
        $this->assertSame('no_allocation', $checkout->json('data.shipping_rates_failure.reason'));
        $this->assertSame(self::STOCK_HINT, $checkout->json('data.shipping_rates_hint'));
        $this->assertNull(CartCheckout::query()->sole()->shipping_option);
        Exceptions::assertNotReported(InsufficientStockException::class);
    }

    /** Planning the cart fails the way a database or provider outage does. */
    private function planReadFails(): void
    {
        $this->app->instance(SuggestAllocation::class, new class
        {
            public function handle(): never
            {
                throw new RuntimeException(PlanReadFailureTest::FAILURE);
            }
        });
    }

    private function planReadRecovers(): void
    {
        $this->app->forgetInstance(SuggestAllocation::class);
    }

    private function pickCourierOnWeb(): void
    {
        $buyer = User::factory()->create();
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $buyer->id]);
        CartLine::query()->create([
            'cart_id' => $cart->id,
            'purchasable_type' => $this->charger->getMorphClass(),
            'purchasable_id' => $this->charger->id,
            'quantity' => 1,
            'unit_price_amount' => 50000,
        ]);

        $this->actingAs($buyer)->withSession([
            config('shopper.cart.session.key', 'shopper_cart') => $cart->id,
            'zone_country_code' => 'ID',
        ]);

        $this->post(route('shop.checkout.shipping-address'), [
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'phone_number' => '081234567890', 'cart_id' => $this->shownCartId(),
        ])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-option'), ['checkout_revision' => $this->checkoutRevision(), 'service_code' => (string) $this->option->id])
            ->assertSessionHasNoErrors();
    }

    private function pickCourierOnApp(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/cart/items', ['product_id' => $this->charger->id, 'quantity' => 1])->assertOk();
        $this->postJson('/api/v1/checkout/shipping-address', [
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'phone_number' => '081234567890',
        ])->assertOk();
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();
    }
}
