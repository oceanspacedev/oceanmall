<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Cart\ApplyCartCoupon;
use App\Actions\CreateOrder;
use App\DTO\AllocationPlan;
use App\DTO\ShipmentDraft;
use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * Every transaction that writes a cart's coupon, its line adjustments, its
 * checkout row or its address takes the cart row first (App\Support\CartLock),
 * before any discount row, adjustment or checkout row. Two of them on one
 * cart then wait at that first statement, holding nothing the other needs.
 *
 * Before, a coupon replacement locked the new discount B, wrote the cart's
 * coupon and then deleted the line adjustments, while an order with the old
 * discount A locked A, rewrote those adjustments and then waited for the cart
 * row (Shopper's CreateOrderFromCartAction): PostgreSQL killed one with
 * 40P01. CouponReplacementDuringOrderPostgresTest replays that race on
 * PostgreSQL. SQLite, which runs this suite, takes no row locks, so this pins
 * the statement order (and on PostgreSQL that the statement is FOR UPDATE).
 */
final class CartLockOrderTest extends TestCase
{
    use RefreshDatabase;

    private const array ADDRESS = [
        'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
        'postal_code' => '10110', 'city' => 'Jakarta', 'phone_number' => '081234567890',
    ];

    private User $buyer;

    private Cart $cart;

    private Country $country;

    private Zone $zone;

    private Inventory $inventory;

    private Product $product;

    private int $baseLevel = 0;

    /** @var list<array{0: 'begin'|'sql', 1: int, 2?: string}> */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();

        $code = shopper_currency();
        $currency = Currency::query()->where('code', $code)->first()
            ?? Currency::factory()->create(['code' => $code, 'name' => $code, 'symbol' => $code, 'format' => '1,234.56']);
        $this->country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);
        $this->zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $this->zone->countries()->attach($this->country->id);
        $this->inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $this->country->id]);
        $this->product = Product::factory()->standard()->create();
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 50000, 'currency_id' => $currency->id]);
        $this->product->mutateStock($this->inventory->id, 10);
        $this->coupon('LAMA10', 10);
        $this->coupon('BARU20', 20);

        Sanctum::actingAs($this->buyer = User::factory()->create());
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertOk();
        $this->postJson('/api/v1/cart/coupon', ['code' => 'LAMA10'])->assertOk();
        $this->cart = Cart::query()->where('customer_id', $this->buyer->id)->whereNull('completed_at')->firstOrFail();
    }

    public function test_replacing_the_coupon_locks_the_cart_before_the_discount(): void
    {
        $this->record();

        $this->assertNotFalse(resolve(ApplyCartCoupon::class)->handle($this->cart, Discount::query()->where('code', 'BARU20')->sole()));

        $this->assertSame('BARU20', $this->cart->fresh()->coupon_code);
        $this->assertCartLockedFirst('/^select "id" from "sh_discounts" where "sh_discounts"\."id" = \?/', 'the new coupon lock');
        $this->assertCartLockedFirst('/^update "sh_carts" set "coupon_code"/', 'the coupon write');
        $this->assertCartLockedFirst('/^delete from "sh_cart_line_adjustments"/', 'the adjustment rewrite');
    }

    public function test_placing_an_order_locks_the_cart_before_the_coupon(): void
    {
        $method = PaymentMethod::factory()->create(['driver' => 'manual', 'is_enabled' => true]);
        $checkout = $this->storeCheckout($this->cart, [
            'shipping_address' => [...self::ADDRESS, 'country_id' => $this->country->id],
            'shipping_option' => [$this->pickedStoreOption($this->zone, $this->country->id, 10000)],
            'allocation_plan' => new AllocationPlan([new ShipmentDraft($this->inventory->id, [[
                'purchasable_type' => $this->product->getMorphClass(), 'purchasable_id' => $this->product->id, 'qty' => 1,
            ]])]),
            'payment' => [['id' => $method->id, 'driver' => 'manual', 'title' => 'Transfer']],
        ]);
        $this->record();

        $order = resolve(CreateOrder::class)->handle($checkout, $this->cart);

        $this->assertSame('LAMA10', $order->discount_code);
        $this->assertCartLockedFirst('/^select "id" from "sh_discounts" where lower\(code\) = \?/', 'the coupon lock');
        $this->assertCartLockedFirst('/^insert into "sh_cart_line_adjustments"/', 'the adjustment write');
    }

    public function test_removing_the_coupon_on_the_web_locks_the_cart_first(): void
    {
        $this->actingAs($this->buyer)->withSession([
            config('shopper.cart.session.key', 'shopper_cart') => $this->cart->id,
            'zone_country_code' => 'ID',
        ]);
        $this->record();

        $this->delete(route('shop.cart.coupon.destroy'))->assertRedirect();

        $this->assertNull($this->cart->fresh()->coupon_code);
        $this->assertCartLockedFirst('/^update "sh_carts" set "coupon_code"/', 'the coupon removal');
        $this->assertCartLockedFirst('/^delete from "sh_cart_line_adjustments"/', 'the adjustment removal');
    }

    public function test_removing_the_coupon_in_the_app_locks_the_cart_first(): void
    {
        $this->record();

        $this->deleteJson('/api/v1/cart/coupon')->assertOk();

        $this->assertNull($this->cart->fresh()->coupon_code);
        $this->assertCartLockedFirst('/^update "sh_carts" set "coupon_code"/', 'the coupon removal');
        $this->assertCartLockedFirst('/^delete from "sh_cart_line_adjustments"/', 'the adjustment removal');
    }

    public function test_saving_an_address_locks_the_cart_before_the_checkout_row(): void
    {
        $this->record();

        CartCheckout::saveAddress($this->cart, [...self::ADDRESS, 'country_id' => $this->country->id]);

        $this->assertCartLockedFirst('/^update "cart_checkouts"/', 'the checkout write');
    }

    public function test_applying_the_default_address_locks_the_cart_before_the_checkout_row(): void
    {
        CartCheckout::query()->create(['cart_id' => $this->cart->id, 'revision' => 0]);
        $this->record();

        $this->assertTrue(CartCheckout::of($this->cart)->applyDefaultAddress($this->cart, [...self::ADDRESS, 'country_id' => $this->country->id]));

        $this->assertCartLockedFirst('/^update "cart_checkouts"/', 'the checkout write');
    }

    /**
     * Records every statement from here on with the transaction level it ran
     * at, and where each transaction began.
     */
    private function record(): void
    {
        $this->baseLevel = DB::transactionLevel();
        $this->events = [];

        Event::listen(TransactionBeginning::class, function (): void {
            $this->events[] = ['begin', DB::transactionLevel()];
        });
        Event::listen(QueryExecuted::class, function (QueryExecuted $query): void {
            $this->events[] = ['sql', DB::transactionLevel(), $query->sql];
        });
    }

    /**
     * The first statement matching $pattern runs in a transaction whose first
     * statement locks the cart row.
     */
    private function assertCartLockedFirst(string $pattern, string $what): void
    {
        $target = null;

        foreach ($this->events as $index => $event) {
            if ($event[0] === 'sql' && preg_match($pattern, $event[2]) === 1) {
                $target = $index;
                break;
            }
        }

        $this->assertNotNull($target, "Nothing ran {$what}.");
        $this->assertGreaterThan($this->baseLevel, $this->events[$target][1], "{$what} runs outside a transaction: nothing holds the cart while it writes.");

        // The outermost transaction around it: the latest begin at the first
        // level above the test's own, with no statement outside it since.
        $begin = null;

        for ($index = $target; $index >= 0; $index--) {
            [$kind, $level] = $this->events[$index];

            if ($kind === 'begin' && $level === $this->baseLevel + 1) {
                $begin = $index;
                break;
            }

            $this->assertGreaterThan($this->baseLevel, $level, "{$what} runs in a transaction that began before recording.");
        }

        $this->assertNotNull($begin);
        $first = null;

        for ($index = $begin + 1; $index <= $target; $index++) {
            if ($this->events[$index][0] === 'sql') {
                $first = $this->events[$index][2];
                break;
            }
        }

        $lock = DB::getDriverName() === 'pgsql' ? ' for update' : '( for update)?';
        $this->assertMatchesRegularExpression(
            '/^select "id" from "sh_carts" where "sh_carts"\."id" = \? limit 1'.$lock.'$/',
            (string) $first,
            "The transaction of {$what} takes the cart row before anything else.",
        );
    }

    private function coupon(string $code, int $percent): void
    {
        Discount::query()->create([
            'code' => $code, 'is_active' => true, 'type' => DiscountType::Percentage, 'value' => $percent,
            'apply_to' => DiscountApplyTo::Order->value, 'min_required' => DiscountRequirement::None->value,
            'eligibility' => DiscountEligibility::Everyone->value, 'usage_limit' => null, 'total_use' => 0,
            'start_at' => now()->subDay(), 'end_at' => now()->addDay(),
        ]);
    }
}
