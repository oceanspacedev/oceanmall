<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Checkout\FetchDeliveryRates;
use App\Actions\CreateOrder;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\User;
use App\Shipping\SelectedRate;
use App\Support\CartPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\DiscountApplyTo;
use Shopper\Core\Enum\DiscountEligibility;
use Shopper\Core\Enum\DiscountRequirement;
use Shopper\Core\Enum\DiscountType;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * Sixty mixed carts priced a second time with whole-number arithmetic written here, away
 * from the store's code: goods less coupon plus freight, to the rupiah, on the cart and in
 * the order rows. The seed is fixed, so a failure repeats.
 */
final class RupiahTotalsTest extends TestCase
{
    use RefreshDatabase;

    public function test_mixed_carts_and_their_orders_add_up_to_the_rupiah(): void
    {
        mt_srand(20261227);
        $currency = $this->sellInRupiah();
        $warehouse = Inventory::factory()->create(['is_default' => true]);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($warehouse->country_id);
        $carrier = Carrier::query()->create(['slug' => 'kurir-toko', 'name' => 'Kurir Toko', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        $courier = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $zone->id, 'name' => 'Reguler', 'price' => 1, 'is_enabled' => true]);
        $method = PaymentMethod::factory()->create(['driver' => 'manual', 'is_enabled' => true]);
        $products = Product::factory()->standard()->count(5)->create()->each(fn (Product $product) => $product->mutateStock($warehouse->id, 10000));

        for ($number = 0; $number < 60; $number++) {
            $coupon = [null, DiscountType::Percentage, DiscountType::FixedAmount][$number % 3];
            $value = $coupon === DiscountType::Percentage ? mt_rand(1, 100) : mt_rand(1, 700000);
            $buyer = User::factory()->create();
            $cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $buyer->id, 'coupon_code' => $coupon ? "ACAK{$number}" : null]);
            $goods = $discount = 0;

            foreach ($products->take(mt_rand(1, 5)) as $product) {
                [$price, $quantity] = [mt_rand(1, 2_000_000), mt_rand(1, 10)];
                // The order charges the catalog price: this cart's line price.
                $product->prices()->updateOrCreate(['currency_id' => $currency->id], ['amount' => $price]);
                $cart->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'quantity' => $quantity, 'unit_price_amount' => $price]);
                $goods += $price * $quantity;
                $discount += $coupon === DiscountType::Percentage ? intdiv(2 * $price * $quantity * $value + 100, 200) : 0;
            }

            if ($coupon) {
                $discount = $coupon === DiscountType::FixedAmount ? min($value, $goods) : $discount;
                Discount::query()->create([
                    'code' => "ACAK{$number}", 'is_active' => true, 'type' => $coupon, 'value' => $value, 'apply_to' => DiscountApplyTo::Order->value,
                    'min_required' => DiscountRequirement::None->value, 'eligibility' => DiscountEligibility::Everyone->value,
                    'usage_limit_per_user' => false, 'total_use' => 0, 'start_at' => now()->subDay(), 'end_at' => now()->addDay(),
                ]);
            }

            $quote = resolve(CartPricing::class)->quote($cart->refresh());
            $this->assertSame([$goods, $discount, $goods - $discount], [$quote->subtotal, $quote->discountTotal, $quote->total], "Cart {$number}");

            if ($number % 5 !== 0) {
                continue;
            }

            $freight = mt_rand(1, 90000);
            $courier->update(['price' => $freight]);
            $this->actingAs($buyer);
            session()->put(config('shopper.cart.session.key', 'shopper_cart'), $cart->id);
            $offer = SelectedRate::pick(resolve(FetchDeliveryRates::class)->handle(['country_id' => $warehouse->country_id], []), $courier->id);
            $order = resolve(CreateOrder::class)->handle($this->storeCheckout($cart, [
                'shipping_address' => [
                    'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1', 'postal_code' => '10110',
                    'city' => 'Jakarta', 'country_id' => $warehouse->country_id, 'phone_number' => '081234567890',
                ],
                'shipping_option' => [SelectedRate::fromQuote((array) $offer)],
                'payment' => [['id' => $method->id, 'driver' => 'manual']],
            ]), $cart->refresh())->refresh();
            $items = DB::table('sh_order_items')->where('order_id', $order->id);

            $this->assertSame([$goods - $discount + $freight, $goods, $discount, $freight], [
                (int) $order->price_amount,
                (int) (clone $items)->sum(DB::raw('unit_price_amount * quantity')),
                (int) (clone $items)->sum('discount_amount'),
                (int) OrderShipment::query()->where('order_id', $order->id)->sum('cost'),
            ], "Order of cart {$number}");
        }
    }
}
