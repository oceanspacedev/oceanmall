<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Actions\Checkout\FetchDeliveryRates;
use App\Actions\Warehouse\OverrideAllocation;
use App\Models\OrderShipment;
use App\Models\OrderShipmentLine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Shopper\Core\Models\Order;
use Tests\TestCase;

/**
 * Staff move a bundle's line to another warehouse: its components move with
 * it, as the order took them. A bundle and its glass moved together take
 * from the same glasses at the destination.
 */
final class BundleStaffMoveTest extends TestCase
{
    use BundleStore;
    use RefreshDatabase;

    public function test_moving_a_bundle_moves_its_components_between_warehouses(): void
    {
        $this->stockIn($this->case, $this->cirebon, 20);
        $this->stockIn($this->glass, $this->cirebon, 10);
        $this->stockIn($this->case, $this->bandung, 5);
        $this->stockIn($this->glass, $this->bandung, 5);
        $this->linkBundle(glasses: 2);
        $order = $this->ordered([[$this->bundle, 2]]);
        $this->assertSame([18, 5], $this->own($this->case));
        $this->assertSame([6, 5], $this->own($this->glass));

        // Staff link another glass count meanwhile: the order moves what it took.
        $this->linkBundle(glasses: 3);

        $this->staffMove()->handle($order, [$this->move($order, $this->bundle->id, 2)], User::factory()->create());

        $this->assertSame([20, 3], $this->own($this->case));
        $this->assertSame([10, 1], $this->own($this->glass));
        $this->assertSame([0, 0], $this->own($this->bundle));
        $this->assertSame($this->bandung->id, (int) OrderShipment::query()->where('order_id', $order->id)->sole()->inventory_id);
    }

    public function test_a_bundle_and_its_glass_moved_together_must_fit_the_destinations_glasses(): void
    {
        $this->stockIn($this->case, $this->cirebon, 20);
        $this->stockIn($this->glass, $this->cirebon, 10);
        $this->stockIn($this->case, $this->bandung, 5);
        $this->stockIn($this->glass, $this->bandung, 1);
        $this->linkBundle();
        $order = $this->ordered([[$this->bundle, 1], [$this->glass, 1]]);
        $moves = [$this->move($order, $this->bundle->id, 1), $this->move($order, $this->glass->id, 1)];

        $refusal = null;

        try {
            $this->staffMove()->handle($order, $moves, User::factory()->create());
        } catch (ValidationException $e) {
            $refusal = $e->errors();
        }

        $this->assertSame(['stock' => [__('Destination inventory does not have enough stock for this allocation.')]], $refusal, 'Bandung has one glass, the two moves need two.');
        $this->assertSame([19, 5], $this->own($this->case), 'Nothing moved.');
        $this->assertSame([8, 1], $this->own($this->glass));

        // One of them fits.
        $this->staffMove()->handle($order, [$moves[0]], User::factory()->create());
        $this->assertSame([20, 4], $this->own($this->case));
        $this->assertSame([9, 0], $this->own($this->glass));
    }

    /** The staff move, with the courier re-quoting each parcel it changes. */
    private function staffMove(): OverrideAllocation
    {
        $this->app->instance(FetchDeliveryRates::class, new class
        {
            /** @return list<array<string, mixed>> */
            public function handle(): array
            {
                return [['carrier_code' => 'jne', 'carrier_name' => 'JNE', 'service_code' => 'REG', 'service_name' => 'REG', 'amount' => 15000, 'currency' => 'IDR']];
            }
        });

        return resolve(OverrideAllocation::class);
    }

    /**
     * @return array<string, int>
     */
    private function move(Order $order, int $variantId, int $qty): array
    {
        $line = OrderShipmentLine::query()
            ->whereIn('order_shipment_id', OrderShipment::query()->where('order_id', $order->id)->select('id'))
            ->where('purchasable_id', $variantId)
            ->sole();

        return [
            'shipment_line_id' => $line->id, 'purchasable_type' => $line->purchasable_type, 'purchasable_id' => $variantId,
            'qty' => $qty, 'from_inventory_id' => $this->cirebon->id, 'to_inventory_id' => $this->bandung->id,
        ];
    }
}
