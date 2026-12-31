<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Livewire\Shopper\Products\StockHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Shopper\Core\Models\InventoryHistory;
use Tests\TestCase;

/**
 * How staff read an order's bundle in the stock history: the bundle's row
 * shows the bundles sold (it moves none of its own stock), each component's
 * row says which bundle it was sold in.
 */
final class BundleStockHistoryTest extends TestCase
{
    use BundleStore;
    use RefreshDatabase;

    public function test_the_stock_history_names_the_bundle_a_component_was_sold_in(): void
    {
        $this->stockIn($this->case, $this->cirebon, 20);
        $this->stockIn($this->glass, $this->cirebon, 10);
        $this->linkBundle(glasses: 2);
        $order = $this->ordered([[$this->bundle, 2]]);

        $rows = InventoryHistory::query()->with(StockHistory::RELATIONS)->where('reference_id', $order->id)->get()->keyBy('stockable_id');

        $this->assertSame('-2 paket', StockHistory::movement($rows[$this->bundle->id]));
        $this->assertSame('-4', StockHistory::movement($rows[$this->glass->id]));
        $this->assertStringEndsWith('(isi paket SET-10)', (string) StockHistory::note($rows[$this->glass->id]));
        $this->assertStringNotContainsString('isi paket', (string) StockHistory::note($rows[$this->bundle->id]));

        $this->bundle->delete();
        $rows = InventoryHistory::query()->with(StockHistory::RELATIONS)->where('reference_id', $order->id)->get()->keyBy('stockable_id');
        $this->assertStringEndsWith('(isi paket yang sudah dihapus)', (string) StockHistory::note($rows[$this->case->id]));
    }
}
