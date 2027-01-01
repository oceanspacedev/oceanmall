<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Actions\Cpanel\ProcessReturnRequest;
use App\Actions\Product\SaveBundle;
use App\Models\BundleComponent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Stock\BundleContents;
use App\Stock\BundleRefused;
use App\Support\FinanceReportService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Staff delete a SKU an order of a bundle holds. The order still knows what
 * it was made of: it gives back, lists and counts that, never what the
 * bundle holds now, and writes nothing for a SKU that is gone for good.
 */
final class BundleDeletedSkuTest extends TestCase
{
    use BundleStore;
    use RefreshDatabase;

    private ProductVariant $privacy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->privacy = $this->variant('Glass Privacy', 'SET-28', 30000, 10000);
    }

    /**
     * @return array<string, array{0: bool, 1: Closure(self): void}>
     */
    public static function changesOnceTheGlassIsGone(): array
    {
        $privacy = static fn (self $test) => resolve(SaveBundle::class)->handle($test->bundle, [
            ['type' => 'variant', 'id' => $test->privacy->id, 'quantity' => 3],
        ]);
        $plain = static function (self $test): void {
            resolve(SaveBundle::class)->handle($test->bundle, []);
            $test->stockIn($test->bundle, $test->cirebon, 10);
        };

        return [
            'a case and two glasses, now three privacy glasses' => [true, $privacy],
            'two glasses, now three privacy glasses' => [false, $privacy],
            'two glasses, now plain with its own stock counted in' => [false, $plain],
        ];
    }

    /**
     * Backorder says staff will get the goods; nobody gets a SKU that no
     * longer exists. The bundle is short in the cart with none left, and
     * neither the courier pick nor place order sells it.
     */
    public function test_a_backorder_bundle_whose_component_was_deleted_is_not_sold(): void
    {
        ProductVariant::query()->whereKey($this->bundle->id)->update(['allow_backorder' => true]);
        $this->stockIn($this->case, $this->cirebon, 1);
        $this->linkBundle(glasses: 2);
        $this->buyer();
        $this->checkoutOf([[$this->bundle, 1]]);

        $this->glass->delete();

        $this->assertSame([0], array_column($this->getJson('/api/v1/cart')->assertOk()->json('data.lines'), 'stock_left'));
        $this->placeOrder()->assertStatus(422);
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->courier->id])->assertStatus(422);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame([1, 0], $this->own($this->case));
    }

    /**
     * @param  Closure(self): void  $change
     */
    #[DataProvider('changesOnceTheGlassIsGone')]
    public function test_a_cancel_after_a_component_was_deleted_gives_back_only_what_the_order_took(bool $withCase, Closure $change): void
    {
        $order = $this->orderOfABundleWhoseGlassIsDeleted($withCase);
        $change($this);
        $bundle = $this->own($this->bundle);

        $this->postJson("/api/v1/orders/{$order->number}/cancel")->assertOk();

        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame([7, 0], $this->own($this->case), 'The case is back, or was never taken.');
        $this->assertSame([9, 0], $this->own($this->privacy), 'The order never took a privacy glass.');
        $this->assertSame($bundle, $this->own($this->bundle), 'Nor any of the SKU\'s own stock.');
        $this->assertSame(0, $this->rowsOf($this->glass), 'No row for a SKU deleted for good.');
    }

    public function test_a_trashed_component_gets_its_units_back_for_staff_to_restore(): void
    {
        $charger = Product::factory()->standard()->create(['name' => 'Charger 20W', 'sku' => 'CHG-20']);
        $this->stockIn($this->case, $this->cirebon, 7);
        $this->stockIn($charger, $this->cirebon, 5);
        resolve(SaveBundle::class)->handle($this->bundle, [
            ['type' => 'variant', 'id' => $this->case->id, 'quantity' => 1],
            ['type' => 'product', 'id' => $charger->id, 'quantity' => 2],
        ]);
        $order = $this->ordered([[$this->bundle, 1]]);

        // Shopper empties a trashed product's stock.
        $charger->delete();
        $this->assertSame([0, 0], $this->own($charger));

        $this->postJson("/api/v1/orders/{$order->number}/cancel")->assertOk();

        $this->assertSame([2, 0], $this->own($charger), 'The two chargers the order took are back.');
        $this->assertSame([7, 0], $this->own($this->case));
        $charger->restore();
        $this->assertSame(2, $charger->fresh()->stock);
    }

    public function test_an_order_whose_component_was_deleted_still_lists_it_and_cannot_be_moved(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        $this->stockIn($this->privacy, $this->bandung, 9);
        $order = $this->orderOfABundleWhoseGlassIsDeleted(withCase: true, bandung: true);
        resolve(SaveBundle::class)->handle($this->bundle, [['type' => 'variant', 'id' => $this->privacy->id, 'quantity' => 3]]);
        Order::query()->whereKey($order->id)->update(['status' => OrderStatus::Processing->value, 'payment_status' => PaymentStatus::Paid->value]);
        $customer = User::query()->findOrFail($order->customer_id);
        $item = $order->items()->sole();
        $contents = [['name' => 'Case Clear', 'quantity' => 1], ['name' => 'Tempered Glass', 'quantity' => 2]];

        $warehouses = $this->actingAs($admin, 'web')->get(route('shopper.orders.warehouse.pick-list', ['orders' => (string) $order->id]))->assertOk()->viewData('warehouses');
        $this->assertSame([
            ['name' => 'Set iPhone 17 / Case Clear', 'sku' => 'SET-19', 'qty' => 1, 'orders' => [$order->number]],
            ['name' => 'Tempered Glass', 'sku' => 'SET-27', 'qty' => 2, 'orders' => [$order->number]],
        ], $warehouses[0]['items']);
        $this->assertSame(['1 × Case Clear (SET-19)', '2 × Tempered Glass (SET-27)'], $warehouses[0]['bundles'][0]['contents']);
        $this->actingAs($admin, 'web')->get(route('shopper.orders.warehouse.packing-slip', $order))
            ->assertOk()
            ->assertSeeInOrder(['Isi per paket:', '1 × Case Clear (SET-19)', '2 × Tempered Glass (SET-27)']);
        $this->actingAs($admin, 'web')->get(route('shopper.orders.detail', $order))
            ->assertOk()
            ->assertSeeInOrder(['Isi per paket:', '1 × Case Clear (SET-19)', '2 × Tempered Glass (SET-27)']);

        $this->actingAs($customer)->get(route('account.orders.show', $order))
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($contents): void {
                $shown = $page->toArray()['props']['order']['items'][0];

                $this->assertSame($contents, $shown['bundle_items']);
                $this->assertArrayNotHasKey(BundleContents::COLUMN, $shown, 'Buyers read bundle_items, not the stored SKUs.');
            });
        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/orders/'.$order->number)->assertOk()->assertJsonPath('data.items.0.bundle_items', $contents);

        $rows = InventoryHistory::query()->count();
        $refusal = null;

        try {
            $this->staffMove()->handle($order, [$this->move($order, $this->bundle->id, 1)], $admin);
        } catch (ValidationException $e) {
            $refusal = $e->errors();
        }

        $this->assertSame(['purchasable' => [__('Unable to find the allocated product.')]], $refusal, 'Refused as a deleted SKU is.');
        $this->assertSame($rows, InventoryHistory::query()->count(), 'Nothing was written.');
        $this->assertSame([9, 9], $this->own($this->privacy));
        $this->assertSame($item->id, $order->items()->sole()->id);
    }

    public function test_a_staff_move_after_the_only_component_was_deleted_is_refused(): void
    {
        $this->stockIn($this->privacy, $this->bandung, 9);
        $order = $this->orderOfABundleWhoseGlassIsDeleted(withCase: false, bandung: true);
        resolve(SaveBundle::class)->handle($this->bundle, [['type' => 'variant', 'id' => $this->privacy->id, 'quantity' => 1]]);
        $rows = InventoryHistory::query()->count();
        $refusal = null;

        try {
            $this->staffMove()->handle($order, [$this->move($order, $this->bundle->id, 1)], User::factory()->create());
        } catch (ValidationException $e) {
            $refusal = $e->errors();
        }

        $this->assertSame(['purchasable' => [__('Unable to find the allocated product.')]], $refusal, 'The order never held a privacy glass to move.');
        $this->assertSame($rows, InventoryHistory::query()->count(), 'Nothing was written.');
        $this->assertSame([9, 9], $this->own($this->privacy));
    }

    public function test_a_restock_after_the_only_component_was_deleted_gives_back_only_what_the_order_took(): void
    {
        $order = $this->delivered($this->orderOfABundleWhoseGlassIsDeleted(withCase: false));
        resolve(SaveBundle::class)->handle($this->bundle, [['type' => 'variant', 'id' => $this->privacy->id, 'quantity' => 3]]);

        resolve(ProcessReturnRequest::class)->restock($this->approvedReturn($order, [[$order->items()->sole(), 1]]), User::factory()->create());

        $this->assertSame([7, 0], $this->own($this->case));
        $this->assertSame([9, 0], $this->own($this->privacy));
        $this->assertSame(0, $this->rowsOf($this->glass));
    }

    public function test_returns_of_a_deleted_bundle_still_stop_at_what_each_warehouse_shipped(): void
    {
        foreach ([$this->cirebon, $this->bandung] as $warehouse) {
            $this->stockIn($this->case, $warehouse, 1);
            $this->stockIn($this->glass, $warehouse, 1);
        }
        $this->linkBundle();
        $order = $this->delivered($this->ordered([[$this->bundle, 2]]));
        $item = $order->items()->sole();
        $staff = User::factory()->create();
        $restock = fn (int $warehouse) => resolve(ProcessReturnRequest::class)->restock($this->approvedReturn($order, [[$item, 1]]), $staff, $warehouse);

        $restock($this->cirebon->id);
        $this->bundle->delete();

        $refusal = null;

        try {
            $restock($this->cirebon->id);
        } catch (RuntimeException $e) {
            $refusal = $e->getMessage();
        }

        $this->assertSame(__('Gudang ini hanya mengirim :units unit barang retur ini yang belum kembali. Pilih gudang yang mengirimnya.', ['units' => 0]), $refusal);
        $this->assertSame([1, 0], $this->own($this->case), 'Cirebon got its bundle back once.');

        $restock($this->bandung->id);
        $this->assertSame([1, 1], $this->own($this->case));
        $this->assertSame([1, 1], $this->own($this->glass));
        $this->assertSame(0, FinanceReportService::costOfGoods(Order::query()->with('items')->findOrFail($order->id)), 'Both bundles came back: nothing is sold.');

        $this->expectExceptionMessage(__('Barang retur ini melebihi yang diterima pelanggan: tinggal :units unit yang bisa dikembalikan ke stok.', ['units' => 0]));
        $restock($this->bandung->id);
    }

    public function test_a_component_whose_listing_is_trashed_counts_as_deleted_until_restored(): void
    {
        $glasses = Product::factory()->create(['name' => 'Tempered Glass', 'type' => ProductType::Variant, 'is_visible' => true, 'published_at' => now()->subDay()]);
        $this->glass->update(['product_id' => $glasses->id]);
        $this->stockIn($this->case, $this->cirebon, 5);
        $this->stockIn($this->glass, $this->cirebon, 5);
        $this->linkBundle();
        $order = $this->ordered([[$this->bundle, 1]]);
        $links = BundleComponent::query()->orderBy('id')->get(['component_type', 'component_id', 'quantity'])->toArray();

        // Shopper keeps the stock of a trashed listing's variants.
        $glasses->delete();

        $this->assertSame([4, 0], $this->own($this->glass));
        $this->assertSame(0, $this->bundle->fresh()->stock, 'Staff can no longer open the glass to count it.');

        $refusal = null;

        try {
            resolve(SaveBundle::class)->handle($this->bundle, [['type' => 'variant', 'id' => $this->glass->id, 'quantity' => 2]]);
        } catch (BundleRefused $e) {
            $refusal = $e->getMessage();
        }

        $this->assertSame('Ada barang isi paket yang sudah dihapus. Muat ulang halaman.', $refusal);
        $this->assertSame($links, BundleComponent::query()->orderBy('id')->get(['component_type', 'component_id', 'quantity'])->toArray(), 'Nothing was stored.');

        $this->postJson("/api/v1/orders/{$order->number}/cancel")->assertOk();

        $this->assertSame([5, 0], $this->own($this->glass), 'The glass the order took is back.');
        $this->assertSame([5, 0], $this->own($this->case));
        $glasses->restore();
        $this->assertSame(5, $this->bundle->fresh()->stock);
    }

    /**
     * A bundle of two glasses (and a case), ordered once from Cirebon, then
     * the glass SKU is deleted. Cirebon also holds nine privacy glasses;
     * Bandung holds cases and glasses too when asked.
     */
    private function orderOfABundleWhoseGlassIsDeleted(bool $withCase, bool $bandung = false): Order
    {
        $this->stockIn($this->case, $this->cirebon, 7);
        $this->stockIn($this->glass, $this->cirebon, 4);
        $this->stockIn($this->privacy, $this->cirebon, 9);

        if ($bandung) {
            $this->stockIn($this->case, $this->bandung, 7);
            $this->stockIn($this->glass, $this->bandung, 4);
        }

        resolve(SaveBundle::class)->handle($this->bundle, [
            ...($withCase ? [['type' => 'variant', 'id' => $this->case->id, 'quantity' => 1]] : []),
            ['type' => 'variant', 'id' => $this->glass->id, 'quantity' => 2],
        ]);
        $order = $this->ordered([[$this->bundle, 1]]);
        $this->assertSame([2, $bandung ? 4 : 0], $this->own($this->glass));
        $this->glass->delete();

        return $order;
    }

    private function rowsOf(ProductVariant $sku): int
    {
        return InventoryHistory::query()->where('stockable_type', $sku->getMorphClass())->where('stockable_id', $sku->id)->count();
    }

    private function admin(): User
    {
        $this->configureShopperCpanel();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin = User::factory()->create();
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }
}
