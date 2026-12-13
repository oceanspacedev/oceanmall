<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier5;

use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\DiscountApplyTo;
use Shopper\Core\Enum\DiscountEligibility;
use Shopper\Core\Enum\DiscountRequirement;
use Shopper\Core\Enum\DiscountType;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Order;
use Tests\Feature\E2E\VendorPackageTier\Support\Concerns\InteractsWithBrowserSession;
use Tests\Feature\E2E\VendorPackageTier\Support\KomerceHttpFakeBuilder;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;

/**
 * Applying the coupon the cart already has, for the same discount, changes
 * nothing the buyer confirmed: the courier, the payment method and the
 * checkout version stay, and the confirmed order is placed. Another coupon
 * (even for the same amount) or another discount voids the checkout.
 */
final class SameCouponKeepsTheCheckoutTest extends VendorPackageTierTestCase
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
        $this->coupon('A10');
        $this->coupon('B10');
    }

    public function test_the_web_keeps_the_confirmed_checkout_when_the_same_coupon_is_applied_again(): void
    {
        $this->inBrowserSession();
        $buyer = $this->webBuyerWithCouponAndCourier('A10');
        $this->webPickPayment($buyer);
        $confirmed = $this->webProps($buyer, 3);

        $this->webApplyCoupon($buyer, 'A10')->assertSessionHasNoErrors();

        $after = $this->webProps($buyer, 3);
        $this->assertSame(
            [$confirmed['checkoutRevision'], 3, $this->manual(), 'A10', 10000],
            [$after['checkoutRevision'], $after['step'], $after['selectedPaymentMethod'], $after['couponCode'], (int) data_get($after, 'cartContext.discountTotal')],
        );
        $this->assertSame('jne:JNEFlat', $after['selectedDeliveryOption']);

        $this->actingAs($buyer)->from(route('shop.checkout.index', ['step' => 3]))
            ->post(route('shop.checkout.place-order'), [
                'payment_method_id' => $this->manual(),
                'expected_total' => (int) data_get($confirmed, 'cartContext.total') + (int) data_get($confirmed, 'confirmation.shipping_total'),
                'checkout_revision' => $confirmed['checkoutRevision'],
            ])->assertSessionHasNoErrors();

        $this->assertSame(['A10', 102000], [Order::query()->sole()->discount_code, (int) Order::query()->sole()->price_amount]);
    }

    public function test_the_web_voids_the_checkout_when_another_coupon_takes_the_same_amount_off(): void
    {
        $this->inBrowserSession();
        $buyer = $this->webBuyerWithCouponAndCourier('A10');
        $confirmed = $this->webProps($buyer, 3);

        $this->webApplyCoupon($buyer, 'B10')->assertSessionHasNoErrors();

        $after = CartCheckout::of(Cart::query()->sole());
        $this->assertNotSame($confirmed['checkoutRevision'], $after->version());
        $this->assertNull($after->shipping_option);
        $this->assertSame('B10', Cart::query()->sole()->coupon_code);
    }

    public function test_the_app_keeps_the_confirmed_checkout_when_the_same_coupon_is_applied_again(): void
    {
        $buyer = $this->apiCustomerWithCart($this->product);
        $this->apiSaveShippingAddress($buyer)->assertOk();
        $this->apiAs($buyer)->postJson('/api/v1/cart/coupon', ['code' => 'A10'])->assertOk();
        $confirmed = $this->apiPickShippingOption($buyer, 'jne:JNEFlat')->assertOk()->json('data');
        // Refused for a stale total: the app's method is remembered for this version.
        $this->apiAs($buyer)->postJson('/api/v1/checkout/place-order', [
            'payment_method_id' => $this->manual(),
            'expected_total' => 1,
            'checkout_revision' => $confirmed['checkout_revision'],
        ])->assertUnprocessable();

        $this->apiAs($buyer)->postJson('/api/v1/cart/coupon', ['code' => 'A10'])->assertOk()
            ->assertJsonPath('data.coupon_code', 'A10');

        $data = $this->apiLoadCheckout($buyer)->assertOk()->json('data');
        $this->assertSame(
            [$confirmed['checkout_revision'], 'jne:JNEFlat', $this->manual()],
            [$data['checkout_revision'], data_get($data, 'shipping_option.service_code'), data_get($data, 'payment.id')],
        );

        $this->apiAs($buyer)->postJson('/api/v1/checkout/place-order', [
            'payment_method_id' => $this->manual(),
            'expected_total' => (int) data_get($confirmed, 'cart.totals.total') + (int) data_get($confirmed, 'shipping_option.amount'),
            'checkout_revision' => $confirmed['checkout_revision'],
        ])->assertCreated();
        $this->assertSame(['A10', 102000], [Order::query()->sole()->discount_code, (int) Order::query()->sole()->price_amount]);
    }

    public function test_the_app_voids_the_checkout_when_another_coupon_takes_the_same_amount_off(): void
    {
        $buyer = $this->apiCustomerWithCart($this->product);
        $this->apiSaveShippingAddress($buyer)->assertOk();
        $this->apiAs($buyer)->postJson('/api/v1/cart/coupon', ['code' => 'A10'])->assertOk();
        $confirmed = $this->apiPickShippingOption($buyer, 'jne:JNEFlat')->assertOk()->json('data');

        $this->apiAs($buyer)->postJson('/api/v1/cart/coupon', ['code' => 'B10'])->assertOk();

        $data = $this->apiLoadCheckout($buyer)->assertOk()->json('data');
        $this->assertNotSame($confirmed['checkout_revision'], $data['checkout_revision']);
        $this->assertNull($data['shipping_option']);
        $this->assertSame('B10', data_get($data, 'cart.coupon_code'));
    }

    /**
     * Staff changed what the coupon takes off: applying it again prices it as
     * a reload of the page would, and the order refuses the total the buyer
     * confirmed before.
     */
    public function test_the_app_order_is_refused_once_the_same_coupon_takes_another_amount_off(): void
    {
        $buyer = $this->apiCustomerWithCart($this->product);
        $this->apiSaveShippingAddress($buyer)->assertOk();
        $this->apiAs($buyer)->postJson('/api/v1/cart/coupon', ['code' => 'A10'])->assertOk();
        $confirmed = $this->apiPickShippingOption($buyer, 'jne:JNEFlat')->assertOk()->json('data');
        Discount::query()->where('code', 'A10')->update(['value' => 20]);

        $this->apiAs($buyer)->postJson('/api/v1/cart/coupon', ['code' => 'A10'])->assertOk()
            ->assertJsonPath('data.totals.discount', 20000);

        $this->apiAs($buyer)->postJson('/api/v1/checkout/place-order', [
            'payment_method_id' => $this->manual(),
            'expected_total' => (int) data_get($confirmed, 'cart.totals.total') + (int) data_get($confirmed, 'shipping_option.amount'),
            'checkout_revision' => $confirmed['checkout_revision'],
        ])->assertUnprocessable();
        $this->assertSame(0, Order::query()->count());
    }

    private function webBuyerWithCouponAndCourier(string $code): User
    {
        ['user' => $buyer] = $this->webCustomerWithCart($this->product, 1, 100000);
        $this->webSaveShippingAddress($buyer)->assertSessionHasNoErrors();
        $this->webApplyCoupon($buyer, $code)->assertSessionHasNoErrors();
        $this->actingAs($buyer)
            ->from(route('shop.checkout.index', ['step' => 2]))
            ->post(route('shop.checkout.shipping-option'), [
                'service_code' => 'jne:JNEFlat',
                'checkout_revision' => $this->webProps($buyer, 2)['checkoutRevision'],
            ])->assertSessionHasNoErrors();

        return $buyer;
    }

    private function webApplyCoupon(User $buyer, string $code): TestResponse
    {
        return $this->actingAs($buyer)->from(route('shop.checkout.index', ['step' => 3]))
            ->post(route('shop.cart.coupon.store'), ['code' => $code]);
    }

    private function webPickPayment(User $buyer): void
    {
        $this->actingAs($buyer)
            ->from(route('shop.checkout.index', ['step' => 3]))
            ->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->manual()])
            ->assertSessionHasNoErrors();
    }

    /**
     * @return array<string, mixed>
     */
    private function webProps(User $buyer, ?int $step = null): array
    {
        return $this->webLoadCheckout($buyer, $step)->assertOk()->viewData('page')['props'];
    }

    private function manual(): int
    {
        return (int) $this->fixtures->paymentMethods['manual']->id;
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
