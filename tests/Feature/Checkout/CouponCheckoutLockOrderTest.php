<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\CreateOrder;
use App\DTO\AllocationPlan;
use App\DTO\ShipmentDraft;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\DiscountApplyTo;
use Shopper\Core\Enum\DiscountEligibility;
use Shopper\Core\Enum\DiscountRequirement;
use Shopper\Core\Enum\DiscountType;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * Placing an order with a coupon writes cart line adjustments that reference
 * the discount. On PostgreSQL that write takes a FOR KEY SHARE lock on the
 * discount row, and Shopper then locks the same row FOR UPDATE to reserve a
 * use: two checkouts with the same coupon at the same moment each held the
 * shared lock and waited for the other, and PostgreSQL killed all but one
 * (D-L6-05, scripts/qa/l6/scenarios/L6-05 on PostgreSQL: one order of four
 * for a coupon with two uses left).
 *
 * SQLite, which runs this suite, takes no row locks, so this pins the order
 * that prevents it: the order transaction locks the coupon row before it
 * writes any adjustment.
 */
final class CouponCheckoutLockOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_order_transaction_locks_the_coupon_before_it_writes_coupon_adjustments(): void
    {
        // The store checks out in IDR only (CheckoutCurrency): the default
        // currency is rupiah, as in production.
        $currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $currency->id]);
        Cache::flush();
        $country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        $product = Product::factory()->standard()->create();
        Price::query()->create(['priceable_type' => $product->getMorphClass(), 'priceable_id' => $product->id, 'amount' => 50000, 'currency_id' => $currency->id]);
        $product->mutateStock($inventory->id, 10);
        Discount::query()->create([
            'code' => 'RAME10', 'is_active' => true, 'type' => DiscountType::Percentage, 'value' => 10,
            'apply_to' => DiscountApplyTo::Order->value, 'min_required' => DiscountRequirement::None->value,
            'eligibility' => DiscountEligibility::Everyone->value, 'usage_limit' => 2, 'total_use' => 0,
            'start_at' => now()->subDay(), 'end_at' => now()->addDay(),
        ]);

        Sanctum::actingAs($user = User::factory()->create());
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1])->assertOk();
        $this->postJson('/api/v1/cart/coupon', ['code' => 'RAME10'])->assertOk();
        $cart = Cart::query()->where('customer_id', $user->id)->whereNull('completed_at')->firstOrFail();
        $method = PaymentMethod::factory()->create(['driver' => 'manual', 'is_enabled' => true]);
        $delivery = $this->pickedStoreOption($zone, $country->id, 10000);

        $checkout = $this->storeCheckout($cart, [
            'shipping_address' => [
                'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
                'postal_code' => '10110', 'city' => 'Jakarta', 'country_id' => $country->id, 'phone_number' => '081234567890',
            ],
            'shipping_option' => [$delivery],
            'allocation_plan' => new AllocationPlan([new ShipmentDraft($inventory->id, [[
                'purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'qty' => 1,
            ]])]),
            'payment' => [['id' => $method->id, 'driver' => 'manual', 'title' => 'Transfer']],
        ]);

        $statements = [];
        $recording = false;
        Event::listen(TransactionBeginning::class, static function () use (&$recording): void {
            $recording = true;
        });
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$recording, &$statements): void {
            if ($recording) {
                $statements[] = $query->sql;
            }
        });

        $order = resolve(CreateOrder::class)->handle($checkout, $cart);

        $this->assertNotNull($order->discount_id, 'The coupon was applied.');
        $firstAdjustmentWrite = $this->firstIndex($statements, '/^(insert into|update|delete from) "sh_cart_line_adjustments"/');
        $couponLock = $this->firstIndex($statements, '/^select "id" from "sh_discounts" where lower\(code\) = \?/');
        $this->assertNotNull($firstAdjustmentWrite, 'The order transaction wrote coupon adjustments.');
        $this->assertNotNull($couponLock, 'The order transaction never locked the coupon up front.');
        $this->assertLessThan($firstAdjustmentWrite, $couponLock);
    }

    /**
     * @param  list<string>  $statements
     */
    private function firstIndex(array $statements, string $pattern): ?int
    {
        foreach ($statements as $index => $sql) {
            if (preg_match($pattern, $sql) === 1) {
                return $index;
            }
        }

        return null;
    }
}
