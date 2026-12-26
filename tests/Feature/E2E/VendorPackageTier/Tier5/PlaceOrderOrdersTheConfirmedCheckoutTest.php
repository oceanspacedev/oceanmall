<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier5;

use App\Models\CartCheckout;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\User;
use App\Shipping\SelectedRate;
use App\Support\CustomerCheckoutState;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\AddressType;
use Shopper\Core\Enum\DiscountApplyTo;
use Shopper\Core\Enum\DiscountEligibility;
use Shopper\Core\Enum\DiscountRequirement;
use Shopper\Core\Enum\DiscountType;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Order;
use Tests\Feature\E2E\VendorPackageTier\Support\Concerns\InteractsWithBrowserSession;
use Tests\Feature\E2E\VendorPackageTier\Support\KomerceHttpFakeBuilder;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;
use Tests\Support\LegacyCheckoutPayment;

/**
 * An order ships to the delivery the buyer's confirmation screen showed. The
 * web page and the app share one checkout per cart: when the other surface
 * saved another street and picked the same courier at the same price, the
 * total a stale screen submits still matches, so the screen also sends the
 * checkout revision it showed, and a submit for an older one orders nothing.
 * An app build released before the revision sends none and orders the stored
 * checkout, as before.
 *
 * A payment method remembered on one surface is forgotten once the other
 * changes the delivery, and a coupon applied or removed on web voids the
 * picked delivery, as it does in the app.
 */
final class PlaceOrderOrdersTheConfirmedCheckoutTest extends VendorPackageTierTestCase
{
    use InteractsWithBrowserSession;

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

    public function test_a_web_page_showing_one_street_orders_nothing_after_the_app_saved_another(): void
    {
        $this->inBrowserSession();
        $buyer = $this->webBuyerWhoPicked();
        $shown = $this->webConfirmation($buyer);
        $this->assertSame(['Jl. Merdeka No. 1', 112000], [$shown['street'], $shown['total']]);

        // The app saves another street in the same city and picks the same
        // courier: the total the page shows still matches.
        $this->apiSaveShippingAddress($buyer, ['street_address' => 'Jl. Baru No. 2'])->assertOk();
        $this->apiPickShippingOption($buyer, 'jne:JNEFlat')->assertOk();

        $this->assertRefused($this->webSubmit($buyer, $shown), 'web');
        $this->assertCartShipsTo('Jl. Baru No. 2');

        // Reloaded, the page shows the new street, and confirming it orders there.
        $reloaded = $this->webConfirmation($buyer);
        $this->assertSame(['Jl. Baru No. 2', 112000], [$reloaded['street'], $reloaded['total']]);
        $this->webSubmit($buyer, $reloaded)->assertSessionHasNoErrors();

        $this->assertSame('Jl. Baru No. 2', $this->orderedStreet());
        $this->assertSame(112000, (int) Order::query()->sole()->price_amount);
    }

    public function test_the_app_showing_one_street_orders_nothing_after_the_web_saved_another(): void
    {
        [$buyer, $shown] = $this->appBuyerWhoPicked();
        $this->assertSame('Jl. Merdeka No. 1', data_get($shown, 'shipping_address.street_address'));

        $this->webPicksAnotherStreet($buyer);

        $this->assertRefused($this->appSubmit($buyer, $shown), 'app');
        $this->assertCartShipsTo('Jl. Baru No. 2');

        $reloaded = $this->apiLoadCheckout($buyer)->assertOk()->json('data');
        $this->assertSame('Jl. Baru No. 2', data_get($reloaded, 'shipping_address.street_address'));
        $this->appSubmit($buyer, $reloaded)->assertCreated();

        $this->assertSame('Jl. Baru No. 2', $this->orderedStreet());
    }

    /**
     * App builds released before the revision send none: their order ships
     * to the checkout stored at the submit, as before (AGENTS.md).
     */
    public function test_an_app_build_without_the_revision_orders_the_stored_checkout_as_before(): void
    {
        [$buyer, $shown] = $this->appBuyerWhoPicked();
        $this->webPicksAnotherStreet($buyer);

        $this->apiAs($buyer)->postJson('/api/v1/checkout/place-order', [
            'payment_method_id' => $this->fixtures->paymentMethods['manual']->id,
            'expected_total' => $this->shownTotal($shown),
        ])->assertCreated();

        $this->assertSame('Jl. Baru No. 2', $this->orderedStreet());
    }

    public function test_a_web_submit_naming_no_revision_orders_nothing(): void
    {
        $this->inBrowserSession();
        $buyer = $this->webBuyerWhoPicked();
        $shown = $this->webConfirmation($buyer);

        $this->assertRefused($this->webSubmit($buyer, [...$shown, 'revision' => null]), 'web');
    }

    /**
     * The other surface saving the street the screen shows, or picking
     * nothing, leaves the confirmation valid.
     */
    public function test_the_same_street_saved_again_on_the_other_surface_keeps_the_confirmation(): void
    {
        $this->inBrowserSession();
        $buyer = $this->webBuyerWhoPicked();
        $shown = $this->webConfirmation($buyer);

        $this->apiSaveShippingAddress($buyer)->assertOk();
        $this->apiLoadCheckout($buyer)->assertOk();

        $this->webSubmit($buyer, $shown)->assertSessionHasNoErrors();
        $this->assertSame('Jl. Merdeka No. 1', $this->orderedStreet());
    }

    public function test_a_payment_picked_on_the_web_is_forgotten_once_the_app_changes_the_delivery(): void
    {
        $this->inBrowserSession();
        $buyer = $this->webBuyerWhoPicked();
        $manual = $this->fixtures->paymentMethods['manual']->id;

        $this->actingAs($buyer)
            ->from(route('shop.checkout.index', ['step' => 3]))
            ->post(route('shop.checkout.prepare-payment'), ['cart_id' => $this->shownCartId(), 'payment_method_id' => $manual])
            ->assertSessionHasNoErrors();
        $this->assertSame($manual, $this->webProps($buyer)['selectedPaymentMethod']);

        $this->apiSaveShippingAddress($buyer, ['street_address' => 'Jl. Baru No. 2'])->assertOk();
        $this->apiPickShippingOption($buyer, 'jne:JNEFlat')->assertOk();

        $props = $this->webProps($buyer);
        $this->assertSame('Jl. Baru No. 2', data_get($props, 'shippingAddress.street_address'));
        $this->assertNull($props['selectedPaymentMethod'], 'Picked for the previous delivery.');
    }

    public function test_a_payment_the_app_remembered_is_forgotten_once_the_web_changes_the_delivery(): void
    {
        [$buyer] = $this->appBuyerWhoPicked();
        $manual = $this->fixtures->paymentMethods['manual']->id;

        // A method the previous release remembered for this version.
        LegacyCheckoutPayment::remember($buyer, ['id' => $manual, 'title' => 'Transfer Bank Manual'], CartCheckout::of(Cart::query()->sole()));
        $this->assertSame($manual, $this->apiLoadCheckout($buyer)->assertOk()->json('data.payment.id'));

        $this->webPicksAnotherStreet($buyer);

        $data = $this->apiLoadCheckout($buyer)->assertOk()->json('data');
        $this->assertSame('Jl. Baru No. 2', data_get($data, 'shipping_address.street_address'));
        $this->assertNull($data['payment'], 'Picked for the previous delivery.');
    }

    /**
     * A refused app submit changes nothing another device or tab reads: the
     * method remembered for this checkout stays, and so does the delivery.
     */
    #[DataProvider('refusedAppSubmits')]
    public function test_a_refused_app_submit_leaves_the_remembered_method(string $refusal, string $message): void
    {
        [$buyer, $shown] = $this->appBuyerWhoPicked();
        $cart = Cart::query()->sole();
        $bca = ['id' => $this->fixtures->paymentMethods['bca']->id, 'title' => 'BCA Virtual Account'];
        LegacyCheckoutPayment::remember($buyer, $bca, CartCheckout::of($cart));

        $submit = [
            'payment_method_id' => $this->fixtures->paymentMethods['manual']->id,
            'expected_total' => $this->shownTotal($shown),
            'checkout_revision' => $shown['checkout_revision'],
        ];
        $submit = match ($refusal) {
            'total' => [...$submit, 'expected_total' => $submit['expected_total'] + 1],
            'revision' => [...$submit, 'checkout_revision' => $cart->id.':0'],
            'cod' => [...$submit, 'payment_method_id' => $this->fixtures->paymentMethods['cod']->id],
        };
        if ($refusal === 'cod') {
            $this->storedCourierTakesNoCod($cart);
        }
        $before = CartCheckout::of($cart)->only(['revision', 'shipping_option', 'allocation_plan']);

        $response = $this->apiAs($buyer)->postJson('/api/v1/checkout/place-order', $submit)->assertUnprocessable();

        $this->assertStringStartsWith($message, (string) $response->json('message'));

        $this->assertSame(0, Order::query()->count());
        $this->assertSame($before, CartCheckout::of($cart)->only(['revision', 'shipping_option', 'allocation_plan']));
        // What the next checkout load echoes while the checkout is at this
        // version (loading it here would re-quote the COD case's courier).
        $this->assertSame($bca, resolve(CustomerCheckoutState::class)->payment($buyer, CartCheckout::of($cart)));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedAppSubmits(): array
    {
        return [
            'a total the cart no longer has' => ['total', 'Harga di keranjangmu berubah. Total pesananmu sekarang'],
            'a checkout revision moved on from' => ['revision', 'Data checkout berubah. Periksa lagi isi keranjang, alamat, dan opsi pengiriman.'],
            'COD for a courier without COD' => ['cod', 'Kurir yang dipilih tidak mendukung Cash on Delivery (COD). Pilih kurir atau metode pembayaran lain.'],
        ];
    }

    public function test_a_refused_app_submit_remembers_no_method(): void
    {
        [$buyer, $shown] = $this->appBuyerWhoPicked();

        $this->apiAs($buyer)->postJson('/api/v1/checkout/place-order', [
            'payment_method_id' => $this->fixtures->paymentMethods['manual']->id,
            'expected_total' => $this->shownTotal($shown) + 1,
            'checkout_revision' => $shown['checkout_revision'],
        ])->assertUnprocessable();

        $this->assertNull($this->apiLoadCheckout($buyer)->assertOk()->json('data.payment'));
    }

    public function test_a_coupon_applied_or_removed_on_the_web_voids_the_picked_delivery(): void
    {
        $this->inBrowserSession();
        $buyer = $this->webBuyerWhoPicked();
        $this->coupon('HEMAT10');

        $this->actingAs($buyer)->from(route('shop.cart'))
            ->post(route('shop.cart.coupon.store'), ['cart_id' => $this->shownCartId(), 'code' => 'HEMAT10'])
            ->assertSessionHasNoErrors();

        $this->assertDeliveryVoided($buyer);

        $this->actingAs($buyer)->from(route('shop.checkout.index', ['step' => 2]))
            ->post(route('shop.checkout.shipping-option'), ['checkout_revision' => $this->checkoutRevision(), 'service_code' => 'jne:JNEFlat'])
            ->assertSessionHasNoErrors();
        $this->assertNotNull(CartCheckout::of(Cart::query()->sole())->shipping_option);

        $this->actingAs($buyer)->from(route('shop.cart'))
            ->delete(route('shop.cart.coupon.destroy'), ['cart_id' => $this->shownCartId()])
            ->assertSessionHasNoErrors();

        $this->assertDeliveryVoided($buyer);
    }

    private function webBuyerWhoPicked(): User
    {
        ['user' => $buyer] = $this->webCustomerWithCart($this->product, 1, 100000);
        $this->webSaveShippingAddress($buyer)->assertSessionHasNoErrors();
        $this->webLoadCheckout($buyer, 2)->assertOk();
        $this->webPickShippingOption($buyer, 'jne:JNEFlat')->assertSessionHasNoErrors();

        return $buyer;
    }

    /**
     * @return array{0: User, 1: array<string, mixed>} the buyer and the app's checkout after the pick
     */
    private function appBuyerWhoPicked(): array
    {
        $buyer = $this->apiCustomerWithCart($this->product);
        $this->apiSaveShippingAddress($buyer)->assertOk();
        $this->apiLoadCheckout($buyer)->assertOk();

        return [$buyer, $this->apiPickShippingOption($buyer, 'jne:JNEFlat')->assertOk()->json('data')];
    }

    /**
     * The web checkout of the same account and cart saves another street in
     * the same city and picks the same courier.
     */
    private function webPicksAnotherStreet(User $buyer): void
    {
        $this->actingAs($buyer)->withSession([
            config('shopper.cart.session.key', 'shopper_cart') => Cart::query()->sole()->id,
            'zone_country_code' => 'ID',
        ]);
        $this->webSaveShippingAddress($buyer, ['street_address' => 'Jl. Baru No. 2'])->assertSessionHasNoErrors();
        $this->webLoadCheckout($buyer, 2)->assertOk();
        $this->webPickShippingOption($buyer, 'jne:JNEFlat')->assertSessionHasNoErrors();
    }

    /**
     * @return array<string, mixed>
     */
    private function webProps(User $buyer): array
    {
        return $this->webLoadCheckout($buyer, 3)->assertOk()->viewData('page')['props'];
    }

    /**
     * What the web confirmation step shows: the street, the total and the
     * checkout revision it submits.
     *
     * @return array{street: string|null, total: int, revision: mixed}
     */
    private function webConfirmation(User $buyer): array
    {
        $props = $this->webProps($buyer);

        return [
            'street' => data_get($props, 'shippingAddress.street_address'),
            'total' => (int) data_get($props, 'cartContext.total') + (int) data_get(collect($props['deliveryOptions'])->first(
                static fn (array $option): bool => (string) SelectedRate::optionKeyOf($option) === (string) $props['selectedDeliveryOption'],
            ), 'amount', 0),
            'revision' => $props['checkoutRevision'] ?? null,
        ];
    }

    /**
     * @param  array{total: int, revision: mixed}  $shown
     */
    private function webSubmit(User $buyer, array $shown): TestResponse
    {
        return $this->actingAs($buyer)
            ->from(route('shop.checkout.index', ['step' => 3]))
            ->post(route('shop.checkout.place-order'), array_filter([
                'payment_method_id' => $this->fixtures->paymentMethods['manual']->id,
                'expected_total' => $shown['total'],
                'checkout_revision' => $shown['revision'],
            ], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * @param  array<string, mixed>  $shown  the app's checkout
     */
    private function appSubmit(User $buyer, array $shown): TestResponse
    {
        return $this->apiAs($buyer)->postJson('/api/v1/checkout/place-order', [
            'payment_method_id' => $this->fixtures->paymentMethods['manual']->id,
            'expected_total' => $this->shownTotal($shown),
            'checkout_revision' => $shown['checkout_revision'] ?? 'not sent by this build',
        ]);
    }

    /**
     * @param  array<string, mixed>  $shown  the app's checkout
     */
    private function shownTotal(array $shown): int
    {
        return (int) data_get($shown, 'cart.totals.total') + (int) data_get($shown, 'shipping_option.amount', 0);
    }

    private function assertRefused(TestResponse $response, string $channel): void
    {
        $message = 'Data checkout berubah. Periksa lagi isi keranjang, alamat, dan opsi pengiriman.';

        $channel === 'web'
            ? $response->assertSessionHasErrors(['order' => $message])
            : $response->assertUnprocessable()->assertJsonPath('message', $message);

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, OrderShipment::query()->count());
        $this->assertSame(10, (int) $this->product->fresh()->stock);
        $this->assertNull(Cart::query()->sole()->completed_at);
    }

    private function assertCartShipsTo(string $street): void
    {
        $cart = Cart::query()->sole();

        $this->assertSame($street, data_get(CartCheckout::of($cart)->shipping_address, 'street_address'));
        $this->assertSame($street, $cart->addresses()->where('type', AddressType::Shipping)->value('address_1'));
    }

    private function assertDeliveryVoided(User $buyer): void
    {
        $stored = CartCheckout::of(Cart::query()->sole());
        $this->assertNull($stored->shipping_option, 'Picked for the cart before the coupon changed.');
        $this->assertNull($stored->allocation_plan);
        $this->assertSame('Jl. Merdeka No. 1', data_get($stored->shipping_address, 'street_address'), 'The address stays.');

        $props = $this->webLoadCheckout($buyer)->assertOk()->viewData('page')['props'];
        $this->assertSame(2, $props['step']);
        $this->assertNull($props['selectedDeliveryOption']);
    }

    /**
     * The courier stored for the cart says it takes no COD, as a provider
     * rate can; what ships and the revision stay as the app showed them.
     */
    private function storedCourierTakesNoCod(Cart $cart): void
    {
        $stored = CartCheckout::of($cart);
        $option = $stored->shipping_option;
        $option[0]['is_cod'] = false;
        $stored->forceFill(['shipping_option' => $option])->saveQuietly();
    }

    private function orderedStreet(): ?string
    {
        return Order::query()->sole()->shippingAddress?->street_address;
    }

    private function coupon(string $code): void
    {
        Discount::query()->create([
            'code' => $code,
            'is_active' => true,
            'type' => DiscountType::Percentage,
            'value' => 10,
            'apply_to' => DiscountApplyTo::Order->value,
            'min_required' => DiscountRequirement::None->value,
            'eligibility' => DiscountEligibility::Everyone->value,
            'usage_limit' => null,
            'usage_limit_per_user' => false,
            'total_use' => 0,
            'start_at' => now()->subDay(),
            'end_at' => now()->addYear(),
        ]);
    }
}
