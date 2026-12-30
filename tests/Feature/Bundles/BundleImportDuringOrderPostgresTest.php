<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Actions\Product\ImportBundles;
use App\Models\BundleComponent;
use Illuminate\Support\Facades\DB;
use Tests\PostgresRaceTestCase;

/**
 * Staff confirm a bundle CSV while an order takes units of the SKU it makes
 * a bundle, with two real sessions (PostgresRaceTestCase; the import runs in
 * cart-race-actor.php). The import waits at the SKU the order holds and
 * compares what it checked with the store once it holds the rows: the
 * order took 3 of the 10 own units the summary listed, so it stores nothing
 * and shows the summary again with the 7 it would clear.
 */
final class BundleImportDuringOrderPostgresTest extends PostgresRaceTestCase
{
    use BundleStore;

    public function test_an_import_whose_own_units_an_order_took_meanwhile_stores_nothing(): void
    {
        $this->stockIn($this->bundle, $this->cirebon, 10);
        $csv = "sku_bundle,sku_isi,jumlah\nSET-10,SET-19,1\n";
        $check = resolve(ImportBundles::class)->check($csv);
        $this->assertSame(10, $check->clearedUnits());
        $actor = $this->actor(['import-bundles', $csv, $check->fingerprint]);
        $this->buyer();
        $this->checkoutOf([[$this->bundle, 3]]);

        $waitedAt = DB::transaction(function () use ($actor): ?string {
            $this->placeOrder()->assertCreated();
            $actor->start();

            return $this->lockWaitOf($actor, $this->backendPid());
        });
        $actor->wait();

        $this->assertNotNull($waitedAt, 'The import waits for the order. Actor: '.$actor->getErrorOutput().$actor->getOutput());
        $this->assertSame(
            ['applied' => false, 'cleared' => [['sku' => 'SET-10', 'name' => 'Set iPhone 17 / Bundle Case + TG', 'units' => 7]], 'errors' => []],
            $this->lastJsonLine($actor->getOutput()),
            $actor->getErrorOutput(),
        );
        $this->assertSame(0, BundleComponent::query()->count(), 'Nothing was linked.');
        $this->assertSame([7, 0], $this->own($this->bundle));

        $again = resolve(ImportBundles::class)->check($csv);
        $this->assertTrue(resolve(ImportBundles::class)->apply($csv, $again->fingerprint, null)->applied);
        $this->assertSame([0, 0], $this->own($this->bundle));
    }
}
