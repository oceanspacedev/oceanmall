<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Actions\Product\SaveBundle;
use App\Actions\Warehouse\SuggestAllocation;
use App\Models\Product;
use App\Models\ProductVariant;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Cart\Models\Cart;
use Tests\TestCase;

/**
 * A request reads the recipes of the SKUs it shows or sells together: a page
 * or an order with more bundles on it costs no further recipe query.
 */
final class BundleRecipeReadsTest extends TestCase
{
    use BundleStore;
    use RefreshDatabase;

    public function test_a_page_of_cards_reads_the_recipes_once_however_many_bundles_it_shows(): void
    {
        $this->linkBundle();
        $few = $this->recipeReads(fn () => $this->get('/search?q=Set')->assertOk());

        $this->moreBundles(4);
        $many = $this->recipeReads(fn () => $this->get('/search?q=Set')->assertOk());

        $this->assertSame($few, $many);
    }

    public function test_an_order_reads_the_recipes_once_however_many_lines_it_has(): void
    {
        $this->linkBundle();
        foreach ([$this->case, $this->glass] as $component) {
            $this->stockIn($component, $this->cirebon, 50);
        }

        $this->buyer();
        $this->checkoutOf([[$this->bundle, 1], [$this->glass, 1]]);
        $few = $this->recipeReads(fn () => $this->placeOrder()->assertCreated());

        $this->buyer();
        $lines = [[$this->bundle, 1], [$this->glass, 1], [$this->case, 1]];
        foreach ($this->moreBundles(3) as $bundle) {
            $lines[] = [$bundle, 1];
        }
        $this->checkoutOf($lines);
        $many = $this->recipeReads(fn () => $this->placeOrder()->assertCreated());

        $this->assertSame($few, $many);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function withAndWithoutABundle(): array
    {
        return ['a cart without a bundle' => [false], 'a cart with a bundle' => [true]];
    }

    #[DataProvider('withAndWithoutABundle')]
    public function test_a_plan_costs_the_same_queries_however_many_variants_it_ships(bool $bundle): void
    {
        foreach ([$this->case, $this->glass] as $sku) {
            $this->stockIn($sku, $this->cirebon, 50);
        }

        if ($bundle) {
            $this->linkBundle();
        } else {
            $this->stockIn($this->bundle, $this->cirebon, 50);
        }

        $this->buyer();
        $this->checkoutOf([[$this->bundle, 1], [$this->glass, 1]]);
        $few = $this->stockReads();

        $lines = [[$this->bundle, 1], [$this->glass, 1], [$this->case, 1]];
        foreach (range(1, 4) as $i) {
            $lines[] = [$this->variant("Case $i", "SET-C$i", 50000, 20000), 1];
            $this->stockIn($lines[$i + 2][0], $this->cirebon, 5);
        }
        $this->buyer();
        $this->checkoutOf($lines);

        $this->assertSame($few, $this->stockReads());
    }

    /**
     * Queries that plan the newest cart.
     */
    private function stockReads(): int
    {
        $cart = Cart::query()->latest('id')->firstOrFail();
        DB::flushQueryLog();
        DB::enableQueryLog();
        resolve(SuggestAllocation::class)->handle($cart, []);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    }

    /**
     * Bundles of one case and one glass, as variants of the listing.
     *
     * @return list<ProductVariant>
     */
    private function moreBundles(int $count): array
    {
        $bundles = [];
        foreach (range(1, $count) as $i) {
            $bundle = $this->variant("Bundle $i", "SET-B$i", 70000, 30000);
            resolve(SaveBundle::class)->handle($bundle, [
                ['type' => 'variant', 'id' => $this->case->id, 'quantity' => 1],
                ['type' => 'variant', 'id' => $this->glass->id, 'quantity' => 1],
            ]);
            $bundles[] = $bundle;
        }

        return $bundles;
    }

    /**
     * Queries of the request that read the recipes: today's links and the
     * contents an order item stores.
     *
     * @return array{links: int, item_contents: int}
     */
    private function recipeReads(Closure $request): array
    {
        // Eloquent makes a class's accessors on the first model it
        // serializes in a process: forget them, so this request is that
        // first one, as after every deploy.
        Closure::bind(static fn () => Product::$mutatorCache = [], null, Product::class)();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return [
            'links' => count(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'bundle_components'))),
            'item_contents' => count(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'bundle_contents')
                && str_starts_with(strtolower(ltrim($sql)), 'select'))),
        ];
    }
}
