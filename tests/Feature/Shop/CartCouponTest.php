<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Actions\CreateOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Shopper\Cart\CartManager;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Enum\DiscountApplyTo;
use Shopper\Core\Enum\DiscountEligibility;
use Shopper\Core\Enum\DiscountRequirement;
use Shopper\Core\Enum\DiscountType;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Product;
use Shopper\Core\Models\TaxRate;
use Shopper\Core\Models\TaxZone;
use Tests\TestCase;

final class CartCouponTest extends TestCase
{
    use RefreshDatabase;

    private function seedCartWithProduct(?User $user = null): Product
    {
        $product = Product::factory()->standard()->create(['name' => 'Coupon Product']);

        $cart = resolve(CartSessionManager::class)->create([
            'currency_code' => 'IDR',
            'customer_id' => $user?->id,
        ]);

        CartLine::query()->create([
            'cart_id' => $cart->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'quantity' => 1,
            'unit_price_amount' => 100_000,
        ]);

        return $product;
    }

    private function createActiveDiscount(string $code = 'OCEAN10'): Discount
    {
        return Discount::query()->create([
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

    public function test_can_apply_and_remove_valid_coupon(): void
    {
        $this->seedCartWithProduct();
        $this->createActiveDiscount();

        $this->from(route('shop.cart'))
            ->post(route('shop.cart.coupon.store'), ['code' => 'ocean10'])
            ->assertRedirect(route('shop.cart'));

        $cart = resolve(CartSessionManager::class)->current();
        $this->assertSame('OCEAN10', $cart?->coupon_code);

        $this->from(route('shop.cart'))
            ->delete(route('shop.cart.coupon.destroy'))
            ->assertRedirect(route('shop.cart'));

        $this->assertNull(resolve(CartSessionManager::class)->current()?->coupon_code);
    }

    public function test_rejects_invalid_coupon_code(): void
    {
        $this->seedCartWithProduct();

        $this->from(route('shop.cart'))
            ->post(route('shop.cart.coupon.store'), ['code' => 'NOPE'])
            ->assertRedirect(route('shop.cart'))
            ->assertSessionHasErrors('code');
    }

    public function test_order_persists_post_discount_tax_matching_checkout_and_orders_list_includes_payment_method(): void
    {
        $country = Country::query()->where('cca2', 'ID')->first()
            ?? Country::factory()->create(['cca2' => 'ID', 'name' => 'Indonesia']);
        $taxZone = TaxZone::query()->create([
            'country_id' => $country->id,
            'is_tax_inclusive' => true,
        ]);
        TaxRate::query()->create([
            'tax_zone_id' => $taxZone->id,
            'name' => 'PPN 11%',
            'code' => 'PPN11',
            'rate' => 11,
            'is_default' => true,
            'is_combinable' => false,
        ]);

        $inventory = Inventory::factory()->create(['is_default' => true]);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $product = Product::factory()->standard()->create(['name' => 'Kabel Tax Test']);
        $product->mutateStock($inventory->id, 10);

        $this->createActiveDiscount('OCEAN10');
        $this->actingAs($user);

        $cart = resolve(CartSessionManager::class)->create([
            'currency_code' => 'IDR',
            'customer_id' => $user->id,
        ]);
        CartLine::query()->create([
            'cart_id' => $cart->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'quantity' => 2,
            'unit_price_amount' => 89_000,
        ]);

        $this->post(route('shop.cart.coupon.store'), ['code' => 'OCEAN10'])->assertRedirect();
        $cart->refresh();

        $method = PaymentMethod::factory()->create([
            'title' => 'BCA VA',
            'slug' => 'komerce-va-bca',
            'driver' => 'komerce',
            'is_enabled' => true,
        ]);

        $checkout = [
            'shipping_address' => [
                'first_name' => 'Rina',
                'last_name' => 'Pratiwi',
                'street_address' => 'Jl. Sudirman 10',
                'postal_code' => '10110',
                'city' => 'Jakarta Pusat',
                'state' => 'DKI Jakarta',
                'country_id' => $country->id,
                'phone_number' => '081298765432',
            ],
            'shipping_option' => [[
                'id' => 'manual:reg',
                'service_code' => 'manual:reg',
                'carrier_code' => 'manual',
                'name' => 'Reguler',
                'price' => 11_000,
                'driver' => 'manual',
            ]],
            'allocation' => [[
                'inventory_id' => $inventory->id,
                'inventory_name' => $inventory->name,
                'lines' => [[
                    'purchasable_type' => $product->getMorphClass(),
                    'purchasable_id' => $product->id,
                    'qty' => 2,
                ]],
            ]],
            'shipping_options_by_shipment' => [
                $inventory->id => [
                    'id' => 'manual:reg',
                    'service_code' => 'manual:reg',
                    'carrier_code' => 'manual',
                    'name' => 'Reguler',
                    'price' => 11_000,
                    'driver' => 'manual',
                ],
            ],
            'payment' => [[
                'id' => $method->id,
                'title' => $method->title,
                'slug' => $method->slug,
                'driver' => $method->driver,
            ]],
        ];

        $order = resolve(CreateOrder::class)->handle($checkout, $cart);

        // Post-discount items = 178.000 - 17.800 = 160.200 -> inclusive 11% tax = 15.876 (NOT pre-discount 17.640).
        $this->assertSame(171_200, (int) $order->price_amount);
        $this->assertSame(15_876, (int) $order->tax_amount);

        // Account orders list exposes payment_method.slug so unpaid non-COD orders render "Menunggu pembayaran" instead of "Diproses".
        $order->forceFill([
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
            'shipping_status' => ShippingStatus::Unfulfilled,
        ])->save();

        $this->actingAs($user)
            ->get(route('account.orders', ['tab' => 'unpaid']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('account/orders')
                ->where('orders.data.0.payment_method.slug', 'komerce-va-bca')
            );
    }
}
