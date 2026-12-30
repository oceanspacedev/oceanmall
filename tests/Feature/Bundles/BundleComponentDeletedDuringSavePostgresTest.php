<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Models\BundleComponent;
use App\Stock\BundleRefused;
use Illuminate\Support\Facades\DB;
use Tests\PostgresRaceTestCase;

/**
 * Staff delete the glass while another staff member makes a SKU a bundle of
 * it, with two real sessions (PostgresRaceTestCase; the second one is
 * cart-race-actor.php). The save holds the SKU and its components
 * (StockLock) before it writes, so it waits at the glass the delete holds,
 * reads the components again once it has them, and finds the glass gone:
 * nothing is linked and the SKU keeps its own stock.
 */
final class BundleComponentDeletedDuringSavePostgresTest extends PostgresRaceTestCase
{
    use BundleStore;

    public function test_a_component_deleted_while_the_save_waits_is_refused(): void
    {
        $this->stockIn($this->bundle, $this->cirebon, 8);
        $this->stockIn($this->glass, $this->cirebon, 3);
        $actor = $this->actor(['save-bundle', (string) $this->bundle->id, (string) $this->glass->id]);

        $waitedAt = DB::transaction(function () use ($actor): ?string {
            $this->glass->delete();
            $actor->start();

            return $this->lockWaitOf($actor, $this->backendPid());
        });
        $actor->wait();

        $variants = preg_quote(shopper_table('product_variants'), '/');
        $this->assertMatchesRegularExpression(
            '/^select "id" from "'.$variants.'" where "id" in \(.+\) order by "id" asc for update$/',
            (string) $waitedAt,
            'The save waits at the glass the delete holds. Actor: '.$actor->getErrorOutput().$actor->getOutput(),
        );
        $this->assertSame(
            ['error' => BundleRefused::class, 'message' => 'Ada barang isi paket yang sudah dihapus. Muat ulang halaman.'],
            $this->lastJsonLine($actor->getOutput()),
        );
        $this->assertSame(0, BundleComponent::query()->count(), 'Nothing was linked.');
        $this->assertSame([8, 0], $this->own($this->bundle), 'The SKU keeps its own stock.');
    }
}
