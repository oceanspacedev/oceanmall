<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Actions\Product\ImportBundles;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * What a bundle import clears of a SKU's own stock is what its summary
 * lists, also for a SKU that is a bundle already.
 */
final class BundleImportOwnStockTest extends TestCase
{
    use BundleStore;
    use RefreshDatabase;

    /**
     * An order placed before SET-10 became a bundle is cancelled after: its
     * units come back to SET-10's own stock. Changing the contents clears
     * them again, and the summary says so.
     */
    public function test_own_units_a_bundle_got_back_are_listed_before_an_import_clears_them(): void
    {
        $this->stockIn($this->bundle, $this->cirebon, 2);
        $order = $this->ordered([[$this->bundle, 2]]);
        $this->linkBundle();
        $this->postJson("/api/v1/orders/{$order->number}/cancel")->assertOk();
        $this->assertSame([2, 0], $this->own($this->bundle));
        $csv = "sku_bundle,sku_isi,jumlah\nSET-10,SET-19,1\nSET-10,SET-27,2\n";

        $check = resolve(ImportBundles::class)->check($csv);

        $this->assertSame(1, $check->changed);
        $this->assertSame([['sku' => 'SET-10', 'name' => 'Set iPhone 17 / Bundle Case + TG', 'units' => 2]], $check->cleared);

        $applied = resolve(ImportBundles::class)->apply($csv, $check->fingerprint, null);

        $this->assertTrue($applied->applied);
        $this->assertSame($check->cleared, $applied->cleared);
        $this->assertSame([0, 0], $this->own($this->bundle));
    }

    /**
     * The cancel lands while the import saves, after it compared the store
     * with the summary: its units are cleared too, and the result names what
     * was cleared.
     */
    public function test_the_result_names_the_units_that_were_cleared_not_those_of_the_summary(): void
    {
        $this->stockIn($this->bundle, $this->cirebon, 10);
        $order = $this->ordered([[$this->bundle, 3]]);
        $csv = "sku_bundle,sku_isi,jumlah\nSET-10,SET-19,1\nSET-10,SET-27,1\n";
        $check = resolve(ImportBundles::class)->check($csv);
        $this->assertSame(7, $check->clearedUnits());
        $cancelled = false;
        DB::listen(function (QueryExecuted $query) use (&$cancelled, $order): void {
            if (! $cancelled && str_starts_with($query->sql, 'delete from "bundle_components"')) {
                $cancelled = true;
                $this->bundle->mutateStock($this->cirebon->id, 3, event: 'payment_expired', reference: $order);
            }
        });

        $applied = resolve(ImportBundles::class)->apply($csv, $check->fingerprint, null);

        $this->assertTrue($cancelled);
        $this->assertTrue($applied->applied);
        $this->assertSame(10, $applied->clearedUnits());
        $this->assertSame([0, 0], $this->own($this->bundle));
    }
}
