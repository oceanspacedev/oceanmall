<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Livewire\Shopper\Products\StockHistory;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\ProductVariant;
use Tests\TestCase;

/**
 * The stock history says in Indonesian what happened, shows the movement of
 * each row (never the stock before it) and names staff only when staff moved
 * the stock. What is stored stays as written: other code reads those events.
 */
final class StockHistoryLabelsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    private Inventory $inventory;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        $this->inventory = Inventory::factory()->create(['is_default' => true, 'name' => 'Gudang Jakarta']);
        $this->admin = User::factory()->create(['first_name' => 'Sinta', 'last_name' => 'Gudang']);
        $this->admin->assignRole(config('shopper.admin.roles.admin'));
        $this->customer = User::factory()->create(['first_name' => 'Budi', 'last_name' => 'Pembeli']);
        $this->order = Order::factory()->create(['customer_id' => $this->customer->id, 'currency_code' => 'IDR']);
    }

    public function test_the_product_stock_history_reads_what_happened(): void
    {
        $product = Product::factory()->create();
        $this->orderLifecycle($product);

        $page = Livewire::actingAs($this->admin)
            ->test('shopper-products.form.inventory', ['product' => $product])
            ->callTableAction('stock', data: ['inventory' => $this->inventory->id, 'quantity' => 5, 'reason' => 'Stock opname']);

        $page->assertSee('Dipesan untuk pesanan')
            ->assertSee('Kembali dari pesanan batal')
            ->assertSee('Pesanan '.$this->order->number.' dibatalkan')
            ->assertSee('Stock opname')
            ->assertSee('Sinta Gudang')
            ->assertDontSee('Budi Pembeli')
            ->assertDontSee('payment_expired')
            ->assertDontSee('Release stock after')
            ->assertDontSee('Reserved for order')
            ->assertSee('-1')
            ->assertDontSee('+37')
            ->assertDontSee(__('shopper::words.adjustment'));

        $this->assertStoredAsWritten($product);
    }

    public function test_naming_staff_asks_for_the_permissions_of_all_rows_at_once(): void
    {
        $product = Product::factory()->create();

        foreach (User::factory()->count(4)->create() as $customer) {
            $product->mutateStock($this->inventory->id, -1, 0, 'reserved', 'Reserved', $customer->id, $this->order);
        }

        DB::enableQueryLog();

        InventoryHistory::query()->with(StockHistory::RELATIONS)->get()
            ->each(fn (InventoryHistory $row) => $this->assertNull(StockHistory::staff($row)));

        $perUser = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'model_has_permissions'));
        DB::disableQueryLog();
        $this->assertLessThanOrEqual(1, count($perUser));
    }

    public function test_the_variant_stock_history_reads_what_happened(): void
    {
        $variant = ProductVariant::factory()->create(['product_id' => Product::factory()->create()->id]);
        $this->orderLifecycle($variant);

        Livewire::actingAs($this->admin)
            ->test('shopper-products.variant-stock', ['variant' => $variant])
            ->callAction('stock', data: ['inventory' => $this->inventory->id, 'quantity' => 5, 'reason' => 'Stock opname'])
            ->assertSee('Kejadian')
            ->assertSee('Dipesan untuk pesanan')
            ->assertSee('Kembali dari pesanan batal')
            ->assertSee('Pesanan '.$this->order->number.' dibatalkan')
            ->assertSee('Sinta Gudang')
            ->assertDontSee('Budi Pembeli')
            ->assertDontSee('Release stock after')
            ->assertDontSee('Reserved for order');

        $this->assertStoredAsWritten($variant);
    }

    public function test_a_staff_warehouse_move_reads_in_indonesian(): void
    {
        $product = Product::factory()->create();
        $product->mutateStock(
            $this->inventory->id,
            2,
            0,
            'allocation_override_restore',
            'Restore stock at source inventory after allocation override (stok rusak)',
            $this->admin->id,
            $this->order,
        );

        Livewire::actingAs($this->admin)
            ->test('shopper-products.form.inventory', ['product' => $product])
            ->assertSee('Pindah gudang: stok kembali')
            ->assertSee('Pesanan '.$this->order->number.': alokasi gudang dipindah staf (stok rusak)')
            ->assertSee('Sinta Gudang')
            ->assertDontSee('Restore stock at source');
    }

    /**
     * An order reserves one unit (Shopper stores the stock before, 37, and the
     * customer as the row's user), then the order is cancelled and the unit
     * comes back. The reservation was stored while the locale was English.
     */
    private function orderLifecycle(Product|ProductVariant $stockable): void
    {
        $stockable->mutateStock($this->inventory->id, 38, 38, 'Initial inventory', null, $this->admin->id);
        $stockable->decreaseStock(
            inventoryId: $this->inventory->id,
            quantity: 1,
            oldQuantity: 37,
            event: __('shopper-core::status.stock.reserved', [], 'en'),
            userId: $this->customer->id,
            reference: $this->order,
        );
        $stockable->mutateStock(
            $this->inventory->id,
            1,
            0,
            'payment_expired',
            'Release stock after unpaid order expired or was cancelled',
            null,
            $this->order,
        );
    }

    private function assertStoredAsWritten(Product|ProductVariant $stockable): void
    {
        $events = InventoryHistory::query()
            ->where('stockable_id', $stockable->id)
            ->pluck('event')
            ->all();

        $this->assertContains('payment_expired', $events);
        $this->assertContains('Reserved for order', $events);
    }
}
