<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Actions\Product\SaveBundle;
use App\Models\ProductVariant;
use App\Stock\StockRecipes;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;
use Tests\TestCase;

/**
 * A cart whose lines share a component's units. A plain SKU may ship from
 * any warehouse, a bundle's units all from one, and a line sold without
 * stock needs none that is there: the plan and the cart's stock check serve
 * the bundle first and the line sold without stock last, from the same
 * warehouses, so they agree and the answer never depends on which line the
 * buyer added first.
 */
final class BundleCartLineOrderTest extends TestCase
{
    use BundleStore;
    use RefreshDatabase;

    private ProductVariant $twin;

    /**
     * @return array<string, array{0: Closure(self): void, 1: list<array{0: string, 1: int}>}>
     */
    public static function cartsThatFit(): array
    {
        $bundleInCirebon = static function (self $test): void {
            $test->stockIn($test->case, $test->cirebon, 1);
            $test->stockIn($test->glass, $test->cirebon, 1);
            $test->stockIn($test->glass, $test->bandung, 2);
            $test->linkBundle();
        };
        $bundleInBandung = static function (self $test): void {
            $test->stockIn($test->glass, $test->cirebon, 1);
            $test->stockIn($test->case, $test->bandung, 1);
            $test->stockIn($test->glass, $test->bandung, 2);
            $test->linkBundle(glasses: 2);
        };
        $twoBundlesInCirebon = static function (self $test): void {
            $test->stockIn($test->case, $test->cirebon, 2);
            $test->stockIn($test->glass, $test->cirebon, 2);
            $test->stockIn($test->glass, $test->bandung, 5);
            $test->linkBundle();
        };
        $caseInBandung = static function (self $test): void {
            $test->stockIn($test->case, $test->cirebon, 1);
            $test->stockIn($test->glass, $test->cirebon, 1);
            $test->stockIn($test->case, $test->bandung, 1);
            $test->linkBundle();
        };

        return [
            'bundle in Cirebon, glass first' => [$bundleInCirebon, [['glass', 1], ['bundle', 1]]],
            'bundle in Cirebon, bundle first' => [$bundleInCirebon, [['bundle', 1], ['glass', 1]]],
            'bundle in Bandung, glass first' => [$bundleInBandung, [['glass', 1], ['bundle', 1]]],
            'bundle in Bandung, bundle first' => [$bundleInBandung, [['bundle', 1], ['glass', 1]]],
            'two bundles in Cirebon, a glass in Bandung, glass first' => [$twoBundlesInCirebon, [['glass', 1], ['bundle', 2]]],
            'bundle in Cirebon, a case in Bandung, case first' => [$caseInBandung, [['case', 1], ['bundle', 1]]],
        ];
    }

    /**
     * @param  Closure(self): void  $stock
     * @param  list<array{0: string, 1: int}>  $lines
     */
    #[DataProvider('cartsThatFit')]
    public function test_a_cart_that_fits_is_ordered_whatever_line_was_added_first(Closure $stock, array $lines): void
    {
        $this->withoutVite();
        $stock($this);
        $buyer = $this->buyer();
        $this->add($lines);

        $this->assertSame(array_fill(0, count($lines), null), $this->stockLeft(), 'The app shows no shortage.');
        $this->actingAs($buyer, 'web')->get(route('shop.cart'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('shortages', []));
        Sanctum::actingAs($buyer);
        $this->pickCourier()->assertOk();
        $this->placeOrder()->assertCreated();

        $taken = [];

        foreach ($lines as [$sku, $quantity]) {
            foreach (StockRecipes::of($this->{$sku})->take($quantity) as $unit => $units) {
                $taken[$unit] = ($taken[$unit] ?? 0) + $units;
            }
        }

        foreach ([$this->case, $this->glass] as $unit) {
            $own = $this->own($unit);
            $this->assertGreaterThanOrEqual(0, min($own), 'No warehouse went below zero.');
            $this->assertSame((int) $unit->fresh()->stock, array_sum($own));
            $this->assertSame($taken['variant:'.$unit->id] ?? 0, $this->stockedIn($unit) - array_sum($own), 'The order took exactly what it sold.');
        }
    }

    public function test_a_real_shortage_still_names_its_line(): void
    {
        $this->stockIn($this->case, $this->cirebon, 1);
        $this->stockIn($this->glass, $this->cirebon, 1);
        $this->stockIn($this->glass, $this->bandung, 1);
        $this->linkBundle();
        $this->buyer();
        $this->add([['glass', 2], ['bundle', 1]]);

        $this->assertSame([1, null], $this->stockLeft(), 'One glass is left beside the bundle.');
        $this->pickCourier()->assertStatus(422);
        $this->assertSame(0, Order::query()->count());
    }

    /**
     * @return array<string, array{0: list<array{0: string, 1: int}>}>
     */
    public static function bothLineOrders(): array
    {
        return [
            'bundle first' => [[['bundle', 1], ['glass', 1]]],
            'glass first' => [[['glass', 1], ['bundle', 1]]],
        ];
    }

    /**
     * The bundle sells without stock (backorder), so the one glass that is
     * there goes to the buyer of the glass alone; the bundle's own two are
     * owed.
     *
     * @param  list<array{0: string, 1: int}>  $lines
     */
    #[DataProvider('bothLineOrders')]
    public function test_a_backorder_bundle_leaves_the_last_glass_to_the_glass_sold_alone(array $lines): void
    {
        $this->stockIn($this->case, $this->cirebon, 5);
        $this->stockIn($this->glass, $this->cirebon, 1);
        $this->linkBundle(glasses: 2);
        $this->sellWithoutStock($this->bundle);
        $this->buyer();
        $this->add($lines);

        $this->assertSame([null, null], $this->stockLeft());
        $this->pickCourier()->assertOk();
        $this->placeOrder()->assertCreated();
        $this->assertSame([4, 0], $this->own($this->case));
        $this->assertSame([-2, 0], $this->own($this->glass), 'One glass sold alone, two owed to the bundle.');
    }

    /**
     * The default warehouse holds nothing: the glasses sold alone ship from
     * Bandung, and the bundle sold without stock is owed in Cirebon.
     *
     * @param  list<array{0: string, 1: int}>  $lines
     */
    #[DataProvider('bothLineOrders')]
    public function test_a_backorder_bundle_leaves_the_glasses_of_another_warehouse(array $lines): void
    {
        $this->stockIn($this->glass, $this->bandung, 1);
        $this->linkBundle(glasses: 2);
        $this->sellWithoutStock($this->bundle);
        $this->buyer();
        $this->add($lines);

        $this->assertSame([null, null], $this->stockLeft());
        $this->pickCourier()->assertOk();
        $this->placeOrder()->assertCreated();
        $this->assertSame([-1, 0], $this->own($this->case));
        $this->assertSame([-2, 0], $this->own($this->glass));
    }

    /**
     * The other way round: the glass sells without stock, the bundle gets
     * the one that is there.
     *
     * @param  list<array{0: string, 1: int}>  $lines
     */
    #[DataProvider('bothLineOrders')]
    public function test_a_backorder_glass_next_to_the_bundle_is_never_short(array $lines): void
    {
        $this->stockIn($this->case, $this->cirebon, 1);
        $this->stockIn($this->glass, $this->cirebon, 1);
        $this->linkBundle();
        $this->sellWithoutStock($this->glass);
        $this->buyer();
        $this->add($lines);

        $this->assertSame([null, null], $this->stockLeft());
        $this->pickCourier()->assertOk();
        $this->placeOrder()->assertCreated();
        $this->assertSame([0, 0], $this->own($this->case));
        $this->assertSame([-1, 0], $this->own($this->glass), 'One glass in the bundle, one sold below zero.');
    }

    /**
     * The plan was made with three glasses; two were sold meanwhile. The one
     * left is enough for the glass sold alone, and the bundle needs none.
     * Once it is sold too the glass is short: the cart says so and the order
     * is refused. Whichever line the buyer added first.
     *
     * @param  list<array{0: string, 1: int}>  $lines
     */
    #[DataProvider('bothLineOrders')]
    public function test_stock_sold_after_the_courier_pick_refuses_only_the_order_the_cart_calls_short(array $lines): void
    {
        $this->stockIn($this->case, $this->cirebon, 1);
        $this->stockIn($this->glass, $this->cirebon, 3);
        $this->linkBundle(glasses: 2);
        $this->sellWithoutStock($this->bundle);
        $this->buyer();
        $this->add($lines);
        $this->pickCourier()->assertOk();

        $this->glass->decreaseStock($this->cirebon->id, 3);

        $left = array_combine(array_column($lines, 0), $this->stockLeft());
        $this->assertSame(['bundle' => null, 'glass' => 0], [...['bundle' => null, 'glass' => null], ...$left]);
        $this->placeOrder()->assertStatus(422);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame([0, 0], $this->own($this->glass), 'Nothing was reserved.');
        $this->assertSame([1, 0], $this->own($this->case));

        $this->stockIn($this->glass, $this->cirebon, 1);

        $this->assertSame([null, null], $this->stockLeft());
        $this->placeOrder()->assertCreated();
        $this->assertSame([-2, 0], $this->own($this->glass));
        $this->assertSame([0, 0], $this->own($this->case));
    }

    /**
     * @return array<string, array{0: string, 1: list<array{0: string, 1: int}>}>
     */
    public static function twinAndItsItem(): array
    {
        return [
            'twin without stock, twin first' => ['twin', [['twin', 1], ['glass', 1]]],
            'twin without stock, glass first' => ['twin', [['glass', 1], ['twin', 1]]],
            'glass without stock, twin first' => ['glass', [['twin', 1], ['glass', 1]]],
            'glass without stock, glass first' => ['glass', [['glass', 1], ['twin', 1]]],
        ];
    }

    /**
     * Two SKUs of one glass, one of them sold without stock: the glass that
     * is there goes to the other.
     *
     * @param  list<array{0: string, 1: int}>  $lines
     */
    #[DataProvider('twinAndItsItem')]
    public function test_a_second_sku_and_its_item_do_not_compete_when_one_sells_without_stock(string $withoutStock, array $lines): void
    {
        $this->stockIn($this->glass, $this->cirebon, 1);
        $this->linkTwin();
        $this->sellWithoutStock($this->{$withoutStock});
        $this->buyer();
        $this->add($lines);

        $this->assertSame([null, null], $this->stockLeft());
        $this->pickCourier()->assertOk();
        $this->placeOrder()->assertCreated();
        $this->assertSame([-1, 0], $this->own($this->glass));
    }

    /**
     * Two lines that each need several units in one warehouse: the bundle
     * can be made in both, and takes the default one although Bandung has
     * more, so Bandung keeps the two glasses of the second line. The cart
     * takes from the same warehouses as the plan.
     */
    public function test_the_cart_takes_from_the_warehouses_the_plan_takes_from(): void
    {
        $this->stockIn($this->case, $this->cirebon, 1);
        $this->stockIn($this->case, $this->bandung, 2);
        $this->stockIn($this->glass, $this->cirebon, 1);
        $this->stockIn($this->glass, $this->bandung, 2);
        $this->linkBundle();
        $this->linkTwin(glasses: 2);
        $this->buyer();
        $this->add([['twin', 1], ['bundle', 1]]);

        $this->assertSame([null, null], $this->stockLeft());
        $this->pickCourier()->assertOk();
        $this->placeOrder()->assertCreated();
        $this->assertSame([0, 0], $this->own($this->glass));
        $this->assertSame([0, 2], $this->own($this->case));
    }

    /**
     * An earlier backorder left Cirebon owing a glass. Bandung still ships
     * its two: the cart counts them as the courier pick does, and never
     * takes the debt of one warehouse off the stock of another.
     *
     * @param  list<array{0: string, 1: int}>  $lines
     */
    #[DataProvider('twinAndItsItemOrders')]
    public function test_units_one_warehouse_owes_are_not_taken_off_another(array $lines): void
    {
        $this->stockIn($this->glass, $this->cirebon, -1);
        $this->stockIn($this->glass, $this->bandung, 2);
        $this->linkTwin();
        $this->buyer();
        $this->add($lines);

        $this->assertSame([null, null], $this->stockLeft());
        $this->pickCourier()->assertOk();
        $this->placeOrder()->assertCreated();
        $this->assertSame([-1, 0], $this->own($this->glass));
    }

    /**
     * @return array<string, array{0: list<array{0: string, 1: int}>}>
     */
    public static function twinAndItsItemOrders(): array
    {
        return [
            'twin first' => [[['twin', 1], ['glass', 1]]],
            'glass first' => [[['glass', 1], ['twin', 1]]],
        ];
    }

    /**
     * @return array<string, array{0: list<string>}>
     */
    public static function twinAndBundle(): array
    {
        return [
            'twin first' => [['twin', 'bundle']],
            'bundle first' => [['bundle', 'twin']],
        ];
    }

    /**
     * A second SKU for the glass (one glass, once) may take any glass; the
     * bundle needs its case and glass in one warehouse. The bundle takes
     * Cirebon, the only warehouse that makes it, and the twin a glass in
     * Bandung, whichever line was added first.
     *
     * @param  list<string>  $lines
     */
    #[DataProvider('twinAndBundle')]
    public function test_a_second_sku_for_a_component_leaves_the_bundle_its_warehouse(array $lines): void
    {
        $this->stockIn($this->glass, $this->cirebon, 1);
        $this->stockIn($this->glass, $this->bandung, 2);
        $this->stockIn($this->case, $this->cirebon, 1);
        $this->linkBundle();
        $this->linkTwin();
        $this->buyer();
        $this->add(array_map(static fn (string $sku): array => [$sku, 1], $lines));

        $this->assertSame([null, null], $this->stockLeft());
        $this->pickCourier()->assertOk();
        $this->placeOrder()->assertCreated();
        $this->assertSame([0, 0], $this->own($this->case));
        $this->assertSame([0, 1], $this->own($this->glass), 'The bundle took the glass in Cirebon, the twin one in Bandung.');
    }

    /** A second SKU made of the glass alone. */
    private function linkTwin(int $glasses = 1): void
    {
        $this->twin = $this->variant('Tempered Glass (kode lama)', 'GG', 30000, 10000);
        resolve(SaveBundle::class)->handle($this->twin, [['type' => 'variant', 'id' => $this->glass->id, 'quantity' => $glasses]]);
    }

    private function sellWithoutStock(ProductVariant $sku): void
    {
        ProductVariant::query()->whereKey($sku->id)->update(['allow_backorder' => true]);
    }

    /** @param  list<array{0: string, 1: int}>  $lines  "case", "glass", "bundle" or "twin", in the order the buyer adds them */
    private function add(array $lines): void
    {
        foreach ($lines as [$sku, $quantity]) {
            $this->postJson('/api/v1/cart/items', ['product_id' => $this->listing->id, 'variant_id' => $this->{$sku}->id, 'quantity' => $quantity])->assertOk();
        }
    }

    /** @return list<int|null> stock_left of each line, in the order they were added */
    private function stockLeft(): array
    {
        return collect($this->getJson('/api/v1/cart')->assertOk()->json('data.lines'))->sortBy('id')->pluck('stock_left')->values()->all();
    }

    private function pickCourier(): TestResponse
    {
        $this->postJson('/api/v1/checkout/shipping-address', [
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'phone_number' => '081234567890',
        ])->assertOk();

        return $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->courier->id]);
    }

    /** Units staff counted in, over both warehouses. */
    private function stockedIn(ProductVariant $sku): int
    {
        return (int) InventoryHistory::query()
            ->where('stockable_type', $sku->getMorphClass())
            ->where('stockable_id', $sku->id)
            ->whereNull('reference_type')
            ->sum('quantity');
    }
}
