<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier5;

use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Shopper\Cart\CartManager;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\DiscountApplyTo;
use Shopper\Core\Enum\DiscountEligibility;
use Shopper\Core\Enum\DiscountRequirement;
use Shopper\Core\Enum\DiscountType;
use Shopper\Core\Models\Discount;
use Tests\Feature\E2E\VendorPackageTier\Support\Concerns\InteractsWithBrowserSession;
use Tests\Feature\E2E\VendorPackageTier\Support\KomerceHttpFakeBuilder;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;
use Tests\Support\LegacyCheckoutPayment;

/**
 * The payment step offers only the checkout the buyer saw. A courier is
 * picked on the page (or app screen) that offered it, for the checkout
 * version that page showed: once the other surface saved another street, the
 * pick is refused instead of being stored for an address the buyer never saw.
 * The web payment step shows the stored receiver, street and courier next to
 * the pay button. A payment method picked for one version is not offered for
 * the next, and a coupon refused as a replacement leaves the coupon and the
 * checkout as they were.
 */
final class CheckoutShowsWhatItOrdersTest extends VendorPackageTierTestCase
{
    use InteractsWithBrowserSession;

    private const string CHANGED = 'Data checkout berubah. Periksa lagi isi keranjang, alamat, dan opsi pengiriman.';

    private const string REFUSED_COUPON = 'Kupon ini berlaku untuk belanja minimal Rp500.000.';

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->product = $this->fixtures->createStockedProduct(100000, 10, 500);
        $this->applyTier('delivery_only')->withRoute(
            KomerceHttpFakeBuilder::DELIVERY_BASE.'/tariff/api/v1/calculate*',
            static fn (Request $request) => Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => ['calculate_reguler' => [[
                    'shipping_name' => 'JNE',
                    'service_name' => 'JNEFlat',
                    'weight' => 1,
                    'is_cod' => true,
                    'shipping_cost' => 12000,
                    'shipping_cashback' => 0,
                    'shipping_cost_net' => 12000,
                    'grandtotal' => 112000,
                    'service_fee' => 0,
                    'etd' => '1-2 day',
                ]], 'calculate_cargo' => [], 'calculate_instant' => []],
            ]),
        )->apply();
    }

    public function test_a_web_courier_picked_on_a_page_showing_another_street_is_refused(): void
    {
        $this->inBrowserSession();
        ['user' => $buyer] = $this->webCustomerWithCart($this->product, 1, 100000);
        $this->webSaveShippingAddress($buyer)->assertSessionHasNoErrors();
        $offered = $this->webProps($buyer, 2);
        $this->assertSame('Jl. Merdeka No. 1', data_get($offered, 'shippingAddress.street_address'));

        // The app saves another street while the web page still offers couriers for the first.
        $this->apiSaveShippingAddress($buyer, ['street_address' => 'Jl. Baru No. 2'])->assertOk();

        $this->webPickOn($buyer, $offered, 'jne:JNEFlat')->assertSessionHasErrors(['service_code' => self::CHANGED]);
        $stored = CartCheckout::of(Cart::query()->sole());
        $this->assertNull($stored->shipping_option, 'No courier is stored for an address the page did not show.');
        $this->assertSame('Jl. Baru No. 2', data_get($stored->shipping_address, 'street_address'));
        $this->assertSame(2, $this->webProps($buyer)['step'], 'The payment step is not reached.');

        // Reloaded, the page offers couriers for the new street; the pick is
        // kept and the payment step shows who and where the order ships to.
        $this->webPickOn($buyer, $this->webProps($buyer, 2), 'jne:JNEFlat')->assertSessionHasNoErrors();

        $props = $this->webProps($buyer, 3);
        $this->assertSame(3, $props['step']);
        $this->assertSame('Budi Santoso', data_get($props, 'confirmation.receiver'));
        $this->assertSame('Jl. Baru No. 2', data_get($props, 'confirmation.street_address'));
        $this->assertSame('Jakarta Pusat', data_get($props, 'confirmation.city'));
        $this->assertSame(data_get(CartCheckout::of(Cart::query()->sole())->shipping_address, 'phone_number'), data_get($props, 'confirmation.phone_number'));
        $this->assertSame(['JNE Express', 'JNEFlat', 12000], [
            data_get($props, 'confirmation.shipping.0.carrier_name'),
            data_get($props, 'confirmation.shipping.0.service_name'),
            data_get($props, 'confirmation.shipping.0.amount'),
        ]);
        $this->assertSame(12000, data_get($props, 'confirmation.shipping_total'));
    }

    public function test_a_web_courier_pick_naming_no_checkout_is_refused(): void
    {
        $this->inBrowserSession();
        ['user' => $buyer] = $this->webCustomerWithCart($this->product, 1, 100000);
        $this->webSaveShippingAddress($buyer)->assertSessionHasNoErrors();
        $this->webLoadCheckout($buyer, 2)->assertOk();

        $this->webPickOn($buyer, ['checkoutRevision' => null], 'jne:JNEFlat')->assertSessionHasErrors(['service_code' => self::CHANGED]);
        $this->assertNull(CartCheckout::of(Cart::query()->sole())->shipping_option);
    }

    public function test_an_app_courier_picked_for_a_checkout_the_web_changed_is_refused(): void
    {
        $buyer = $this->apiCustomerWithCart($this->product);
        $this->apiSaveShippingAddress($buyer)->assertOk();
        $offered = $this->apiLoadCheckout($buyer)->assertOk()->json('data');

        $this->webSavesAnotherStreet($buyer);

        $this->appPickOn($buyer, $offered, 'jne:JNEFlat')
            ->assertUnprocessable()
            ->assertJsonPath('message', self::CHANGED);
        $this->assertNull(CartCheckout::of(Cart::query()->sole())->shipping_option);

        $reloaded = $this->apiLoadCheckout($buyer)->assertOk()->json('data');
        $this->assertSame('Jl. Baru No. 2', data_get($reloaded, 'shipping_address.street_address'));
        $picked = $this->appPickOn($buyer, $reloaded, 'jne:JNEFlat')->assertOk()->json('data');

        $this->assertSame('jne:JNEFlat', data_get($picked, 'shipping_option.service_code'));
        $this->assertSame(CartCheckout::of(Cart::query()->sole())->version(), $picked['checkout_revision']);
    }

    /**
     * App builds released before the pick carried the revision send none:
     * the courier is stored for the address stored now, as before.
     */
    public function test_an_app_build_sending_no_revision_with_the_courier_picks_as_before(): void
    {
        $buyer = $this->apiCustomerWithCart($this->product);
        $this->apiSaveShippingAddress($buyer)->assertOk();
        $this->apiLoadCheckout($buyer)->assertOk();
        $this->webSavesAnotherStreet($buyer);

        $this->apiPickShippingOption($buyer, 'jne:JNEFlat')->assertOk()
            ->assertJsonPath('data.shipping_address.street_address', 'Jl. Baru No. 2')
            ->assertJsonPath('data.shipping_option.service_code', 'jne:JNEFlat');
    }

    /**
     * The page binds the method it shows to these props: a new checkout
     * version without a method picked for it shows none.
     */
    public function test_the_web_payment_step_offers_no_method_once_a_new_courier_or_coupon_voided_it(): void
    {
        $this->inBrowserSession();
        $buyer = $this->webBuyerWhoPicked();
        $this->coupon('HEMAT10');

        $this->webPickPayment($buyer);
        $before = $this->webProps($buyer, 3);
        $this->assertSame($this->manual(), $before['selectedPaymentMethod']);

        // The same courier picked again is a new checkout version.
        $this->webPickOn($buyer, $before, 'jne:JNEFlat')->assertSessionHasNoErrors();
        $repicked = $this->webProps($buyer, 3);
        $this->assertNotSame($before['checkoutRevision'], $repicked['checkoutRevision']);
        $this->assertNull($repicked['selectedPaymentMethod']);

        $this->webPickPayment($buyer);
        $this->actingAs($buyer)->from(route('shop.checkout.index', ['step' => 3]))
            ->post(route('shop.cart.coupon.store'), ['cart_id' => $this->shownCartId(), 'code' => 'HEMAT10'])
            ->assertSessionHasNoErrors();

        $afterCoupon = $this->webProps($buyer);
        $this->assertNotSame($repicked['checkoutRevision'], $afterCoupon['checkoutRevision']);
        $this->assertNull($afterCoupon['selectedPaymentMethod']);
    }

    public function test_the_app_is_offered_no_method_once_a_coupon_voided_the_checkout(): void
    {
        $buyer = $this->apiCustomerWithCart($this->product);
        $this->apiSaveShippingAddress($buyer)->assertOk();
        $shown = $this->apiPickShippingOption($buyer, 'jne:JNEFlat')->assertOk()->json('data');
        $this->coupon('HEMAT10');

        // A method the previous release remembered for this version.
        LegacyCheckoutPayment::remember($buyer, ['id' => $this->manual(), 'title' => 'Transfer Bank Manual'], CartCheckout::of(Cart::query()->sole()));
        $this->assertSame($this->manual(), $this->apiLoadCheckout($buyer)->assertOk()->json('data.payment.id'));

        $this->apiAs($buyer)->postJson('/api/v1/cart/coupon', ['code' => 'HEMAT10'])->assertOk();

        $data = $this->apiLoadCheckout($buyer)->assertOk()->json('data');
        $this->assertNotSame($shown['checkout_revision'], $data['checkout_revision']);
        $this->assertNull($data['payment']);
    }

    public function test_a_coupon_the_web_refuses_as_a_replacement_keeps_the_coupon_and_the_checkout(): void
    {
        $this->inBrowserSession();
        $buyer = $this->webBuyerWhoPicked();
        $this->coupon('VALID10');
        $this->coupon('MORE10', minimum: 500000);

        $this->actingAs($buyer)->from(route('shop.checkout.index', ['step' => 3]))
            ->post(route('shop.cart.coupon.store'), ['cart_id' => $this->shownCartId(), 'code' => 'VALID10'])
            ->assertSessionHasNoErrors();
        $this->webPickOn($buyer, $this->webProps($buyer, 2), 'jne:JNEFlat')->assertSessionHasNoErrors();
        $before = CartCheckout::of(Cart::query()->sole());

        // A tab whose coupon field still offers a replacement below its minimum.
        $this->actingAs($buyer)->from(route('shop.checkout.index', ['step' => 3]))
            ->post(route('shop.cart.coupon.store'), ['cart_id' => $this->shownCartId(), 'code' => 'MORE10'])
            ->assertSessionHasErrors(['code' => self::REFUSED_COUPON]);

        $this->assertKeptCouponAndCheckout($before);
        $props = $this->webProps($buyer, 3);
        $this->assertSame(['VALID10', 10000, 3], [$props['couponCode'], (int) data_get($props, 'cartContext.discountTotal'), $props['step']]);
        $this->assertSame($before->version(), $props['checkoutRevision']);
    }

    public function test_a_coupon_the_app_refuses_as_a_replacement_keeps_the_coupon_and_the_checkout(): void
    {
        $buyer = $this->apiCustomerWithCart($this->product);
        $this->apiSaveShippingAddress($buyer)->assertOk();
        $this->coupon('VALID10');
        $this->coupon('MORE10', minimum: 500000);

        $this->apiAs($buyer)->postJson('/api/v1/cart/coupon', ['code' => 'VALID10'])->assertOk();
        $this->apiPickShippingOption($buyer, 'jne:JNEFlat')->assertOk();
        $before = CartCheckout::of(Cart::query()->sole());

        $this->apiAs($buyer)->postJson('/api/v1/cart/coupon', ['code' => 'MORE10'])
            ->assertUnprocessable()
            ->assertJsonPath('message', self::REFUSED_COUPON);

        $this->assertKeptCouponAndCheckout($before);
        $data = $this->apiLoadCheckout($buyer)->assertOk()->json('data');
        $this->assertSame(['VALID10', 'jne:JNEFlat', $before->version()], [
            data_get($data, 'cart.coupon_code'),
            data_get($data, 'shipping_option.service_code'),
            $data['checkout_revision'],
        ]);
    }

    private function webBuyerWhoPicked(): User
    {
        ['user' => $buyer] = $this->webCustomerWithCart($this->product, 1, 100000);
        $this->webSaveShippingAddress($buyer)->assertSessionHasNoErrors();
        $this->webPickOn($buyer, $this->webProps($buyer, 2), 'jne:JNEFlat')->assertSessionHasNoErrors();

        return $buyer;
    }

    /**
     * A courier picked on the web page whose props are $page.
     *
     * @param  array<string, mixed>  $page
     */
    private function webPickOn(User $buyer, array $page, string $serviceCode): TestResponse
    {
        return $this->actingAs($buyer)
            ->from(route('shop.checkout.index', ['step' => 2]))
            ->post(route('shop.checkout.shipping-option'), array_filter([
                'service_code' => $serviceCode,
                'checkout_revision' => $page['checkoutRevision'] ?? null,
            ], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * A courier picked on the app screen that showed $screen.
     *
     * @param  array<string, mixed>  $screen  the app's checkout
     */
    private function appPickOn(User $buyer, array $screen, string $serviceCode): TestResponse
    {
        return $this->apiAs($buyer)->postJson('/api/v1/checkout/shipping-option', [
            'service_code' => $serviceCode,
            'checkout_revision' => $screen['checkout_revision'],
        ]);
    }

    private function webPickPayment(User $buyer): void
    {
        $this->actingAs($buyer)
            ->from(route('shop.checkout.index', ['step' => 3]))
            ->post(route('shop.checkout.prepare-payment'), ['cart_id' => $this->shownCartId(), 'payment_method_id' => $this->manual()])
            ->assertSessionHasNoErrors();
    }

    /**
     * The web checkout of the same account and cart saves another street in the same city.
     */
    private function webSavesAnotherStreet(User $buyer): void
    {
        $this->actingAs($buyer)->withSession([
            config('shopper.cart.session.key', 'shopper_cart') => Cart::query()->sole()->id,
            'zone_country_code' => 'ID',
        ]);
        $this->webSaveShippingAddress($buyer, ['street_address' => 'Jl. Baru No. 2'])->assertSessionHasNoErrors();
    }

    /**
     * @return array<string, mixed>
     */
    private function webProps(User $buyer, ?int $step = null): array
    {
        return $this->webLoadCheckout($buyer, $step)->assertOk()->viewData('page')['props'];
    }

    private function assertKeptCouponAndCheckout(CartCheckout $before): void
    {
        $cart = Cart::query()->sole();
        $after = CartCheckout::of($cart);

        $this->assertSame('VALID10', $cart->coupon_code, 'The coupon the cart had stays.');
        $this->assertSame(10000, (int) resolve(CartManager::class)->calculate($cart)->discountTotal);
        $this->assertSame($before->version(), $after->version(), 'The checkout is untouched.');
        $this->assertSame($before->shipping_option, $after->shipping_option);
        $this->assertNotNull($after->shipping_option);
    }

    private function manual(): int
    {
        return (int) $this->fixtures->paymentMethods['manual']->id;
    }

    private function coupon(string $code, int $minimum = 0): void
    {
        Discount::query()->create([
            'code' => $code,
            'is_active' => true,
            'type' => DiscountType::Percentage,
            'value' => 10,
            'apply_to' => DiscountApplyTo::Order->value,
            'min_required' => $minimum > 0 ? DiscountRequirement::Price->value : DiscountRequirement::None->value,
            'min_required_value' => $minimum > 0 ? (string) $minimum : null,
            'eligibility' => DiscountEligibility::Everyone->value,
            'usage_limit' => null,
            'usage_limit_per_user' => false,
            'total_use' => 0,
            'start_at' => now()->subDay(),
            'end_at' => now()->addYear(),
        ]);
    }
}
