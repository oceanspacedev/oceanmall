<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Cart\ApplyCartCoupon;
use App\Actions\Cart\ChangeCartLines;
use App\Actions\Cart\CouponOutcome;
use App\Actions\Cart\RefreshCartLines;
use App\Actions\CreateOrder;
use App\DTO\AllocationPlan;
use App\DTO\ShipmentDraft;
use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Cart\CartManager;
use Shopper\Cart\Exceptions\CartCompletedException;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLineAdjustment;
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
use Tests\Support\OwnerLocks;
use Tests\TestCase;

/**
 * Every transaction that writes a cart's coupon, its line adjustments, its
 * checkout row or its address takes the cart row first (App\Support\CartLock),
 * before any discount row, adjustment or checkout row; only its owner (the
 * customer's users row, an owner key) and the lookup of the cart come
 * before it (CartOwner). Two of them on one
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

        // The store checks out in IDR only (CheckoutCurrency): the default
        // currency is rupiah, as in production.
        $currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $currency->id]);
        Cache::flush();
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

        $this->delete(route('shop.cart.coupon.destroy'), ['cart_id' => $this->shownCartId()])->assertRedirect();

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
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function lineChanges(): iterable
    {
        yield 'app: add to a line' => ['app-add', '/^update "sh_cart_lines" set "quantity"/'];
        yield 'app: buy now sets a line' => ['app-set', '/^update "sh_cart_lines" set "quantity"/'];
        yield 'app: change a quantity' => ['app-update', '/^update "sh_cart_lines" set "quantity"/'];
        yield 'app: remove a line' => ['app-remove', '/^delete from "sh_cart_lines"/'];
        yield 'app: empty the cart' => ['app-clear', '/^delete from "sh_cart_lines"/'];
        yield 'web: add to a line' => ['web-add', '/^update "sh_cart_lines" set "quantity"/'];
        yield 'web: change a quantity' => ['web-update', '/^update "sh_cart_lines" set "quantity"/'];
        yield 'web: remove a line' => ['web-remove', '/^delete from "sh_cart_lines"/'];
        yield 'web: empty the cart' => ['web-clear', '/^delete from "sh_cart_lines"/'];
    }

    /**
     * Removing a discounted line cascades to its adjustments, which an order
     * or a coupon change rewrites under the cart lock: the line change takes
     * the cart row first too, and voids the delivery in the same transaction.
     */
    #[DataProvider('lineChanges')]
    public function test_a_line_change_locks_the_cart_first(string $change, string $write): void
    {
        $line = $this->cart->lines()->sole();
        $this->actingAs($this->buyer)->withSession([
            config('shopper.cart.session.key', 'shopper_cart') => $this->cart->id,
            'zone_country_code' => 'ID',
        ]);
        $this->record();

        match ($change) {
            'app-add' => $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertOk(),
            'app-set' => $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 3, 'replace' => true])->assertOk(),
            'app-update' => $this->patchJson('/api/v1/cart/items/'.$line->id, ['quantity' => 2])->assertOk(),
            'app-remove' => $this->deleteJson('/api/v1/cart/items/'.$line->id)->assertOk(),
            'app-clear' => $this->deleteJson('/api/v1/cart')->assertOk(),
            'web-add' => $this->post(route('shop.cart.add'), ['product_id' => $this->product->id, 'quantity' => 1])->assertSessionHasNoErrors(),
            'web-update' => $this->patch(route('shop.cart.update', $line->id), ['quantity' => 2])->assertSessionHasNoErrors(),
            'web-remove' => $this->delete(route('shop.cart.destroy', $line->id))->assertSessionHasNoErrors(),
            'web-clear' => $this->delete(route('shop.cart.clear'), ['cart_id' => $this->shownCartId()])->assertSessionHasNoErrors(),
        };

        $this->assertCartLockedFirst($write, 'the line change');
        $this->assertCartLockedFirst('/^update "cart_checkouts"/', 'voiding the delivery for the old contents');
    }

    /**
     * A signed-in app read (GET /cart, the checkout read) of a cart that
     * exists holds nothing of the account, so it waits for no other write
     * of the customer; only a read that creates the cart holds the customer
     * first (CartOwner::read()). Before (round-25 review, finding 5), both
     * reads held the customer's users row on every call.
     */
    public function test_a_signed_in_app_read_of_an_existing_cart_holds_no_lock_of_the_account(): void
    {
        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $this->getJson('/api/v1/cart')->assertOk()->assertJsonPath('data.id', $this->cart->id);
        $this->getJson('/api/v1/checkout')->assertOk()->assertJsonPath('data.cart.id', $this->cart->id);

        $held = array_filter($statements, static fn (string $sql): bool => preg_match('/^select "id" from "users" where "users"\."id" = \? limit 1/', $sql) === 1);
        $this->assertSame([], array_values($held), 'A read of the customer\'s existing cart holds the customer.');
    }

    public function test_a_line_change_on_a_cart_ordered_meanwhile_changes_nothing(): void
    {
        $line = $this->cart->lines()->sole();
        $read = Cart::query()->findOrFail($this->cart->id);
        $this->cart->forceFill(['completed_at' => now()])->save();

        try {
            resolve(ChangeCartLines::class)->remove($read, $line->id);
            $this->fail('The ordered cart was changed.');
        } catch (CartCompletedException) {
        }

        $this->assertTrue($line->newQuery()->whereKey($line->id)->exists());
        $this->assertSame('LAMA10', $this->cart->fresh()->coupon_code);
    }

    public function test_a_lapsed_coupon_is_taken_off_on_page_load_with_the_cart_locked_first(): void
    {
        Discount::query()->where('code', 'LAMA10')->update(['end_at' => now()->subMinute()]);
        $this->record();

        $this->getJson('/api/v1/cart')->assertOk()->assertJsonPath('data.coupon_code', null);

        $this->assertNull($this->cart->fresh()->coupon_code);
        $this->assertSame(0, CartLineAdjustment::query()->count());
        $this->assertCartLockedFirst('/^update "sh_carts" set "coupon_code"/', 'taking the lapsed coupon off');
        $this->assertCartLockedFirst('/^delete from "sh_cart_line_adjustments"/', 'deleting its adjustments');
    }

    /**
     * A cart page read the cart with coupon LAMA10, which has since ended,
     * while another tab put BARU20 on the cart. The page's cleanup decides on
     * the cart as stored once it holds it: BARU20 and its discount stay.
     */
    public function test_a_page_that_read_a_lapsed_coupon_keeps_the_coupon_another_tab_applied_since(): void
    {
        $page = Cart::query()->with('lines.purchasable')->findOrFail($this->cart->id);
        Discount::query()->where('code', 'LAMA10')->update(['end_at' => now()->subMinute()]);
        $this->assertSame(
            CouponOutcome::Applied,
            resolve(ApplyCartCoupon::class)->handle(Cart::query()->findOrFail($this->cart->id), Discount::query()->where('code', 'BARU20')->sole()),
        );

        $this->assertSame([], resolve(RefreshCartLines::class)->handle($page));

        $this->assertSame('BARU20', $this->cart->fresh()->coupon_code);
        $this->assertSame('BARU20', $page->coupon_code, 'The page shows the coupon the cart has.');
        $this->assertSame(['BARU20'], CartLineAdjustment::query()->pluck('code')->unique()->values()->all());
        $this->assertSame(10000, (int) resolve(CartManager::class)->calculate($this->cart->fresh())->discountTotal);
    }

    public function test_a_page_that_read_the_cart_before_it_was_ordered_leaves_the_order_s_coupon(): void
    {
        $page = Cart::query()->with('lines.purchasable')->findOrFail($this->cart->id);
        Discount::query()->where('code', 'LAMA10')->update(['end_at' => now()->subMinute()]);
        $this->cart->forceFill(['completed_at' => now()])->save();

        $this->assertSame([], resolve(RefreshCartLines::class)->handle($page));

        $this->assertSame('LAMA10', $this->cart->fresh()->coupon_code);
        $this->assertGreaterThan(0, CartLineAdjustment::query()->count());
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
            $this->events[] = ['sql', DB::transactionLevel(), $query->sql, $query->bindings];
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

        // Only the owner comes before the cart (CartLock, steps 0 and 1:
        // the customer's users row, the owner key), and plain reads, which
        // lock nothing (CartOwner's lookup, a page read of the customer's
        // own cart): no write, no other lock.
        for ($index = $begin + 1; $index <= $target; $index++) {
            if ($this->events[$index][0] === 'sql' && ! self::beforeTheCart($this->events[$index][2], $this->events[$index][3])) {
                $first = $this->events[$index][2];
                break;
            }
        }

        // SQLite takes no row locks and writes none.
        $lock = DB::getDriverName() === 'sqlite' ? '' : ' for update';
        $this->assertMatchesRegularExpression(
            '/^select "id" from "sh_carts" where "sh_carts"\."id" = \? limit 1'.$lock.'$/',
            (string) $first,
            "The transaction of {$what} takes the cart row before anything else.",
        );
    }

    /**
     * A statement a transaction may run before it holds the cart: the owner
     * held (the customer's users row, an owner key), or a plain read, which
     * takes no row lock (not the cart's lock itself, a plain select on
     * SQLite).
     *
     * @param  array<int, mixed>  $bindings
     */
    private static function beforeTheCart(string $sql, array $bindings): bool
    {
        if (preg_match('/^select "id" from "sh_carts" where "sh_carts"\."id" = \? limit 1( for update)?$/', $sql) === 1) {
            return false;
        }

        return OwnerLocks::holds($sql, $bindings)
            || (str_starts_with($sql, 'select ') && preg_match('/ (for (update|share|no key update|key share)|lock in share mode)( |$)/', $sql) !== 1);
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
