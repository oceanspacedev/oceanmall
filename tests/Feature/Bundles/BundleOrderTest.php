<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Models\CartCheckout;
use App\Models\OrderShipment;
use App\Stock\BundleContents;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;
use Tests\TestCase;

/**
 * An order of a bundle takes its components' stock, in the warehouse the
 * plan ships the bundle from. Everything above the stock keeps the bundle:
 * the order item, the plan and the parcel line name the SKU that was sold.
 */
final class BundleOrderTest extends TestCase
{
    use BundleStore;
    use RefreshDatabase;

    public function test_an_order_of_two_bundles_takes_their_components_in_the_planned_warehouse(): void
    {
        foreach ([$this->cirebon, $this->bandung] as $warehouse) {
            $this->stockIn($this->case, $warehouse, 20);
            $this->stockIn($this->glass, $warehouse, 10);
        }
        $this->linkBundle(glasses: 2);

        $this->buyer();
        $this->checkoutOf([[$this->bundle, 2]]);
        $plan = CartCheckout::query()->sole()->allocation_plan;
        $this->placeOrder()->assertCreated();
        $order = Order::query()->sole();

        $this->assertSame([18, 20], $this->own($this->case), 'One case per bundle, in Cirebon only.');
        $this->assertSame([6, 10], $this->own($this->glass), 'Two glasses per bundle.');
        $this->assertSame([0, 0], $this->own($this->bundle), 'The bundle holds no stock of its own.');
        $this->assertSame(8, $this->bundle->fresh()->stock, 'Cirebon makes 3 more, Bandung 5.');

        $item = $order->items()->sole();
        $this->assertSame([$this->bundle->getMorphClass(), $this->bundle->id, 2], [$item->product_type, (int) $item->product_id, (int) $item->quantity]);
        $this->assertSame([$this->cirebon->id => [[$this->bundle->getMorphClass(), $this->bundle->id, 2]]], collect($plan['shipments'])->mapWithKeys(static fn (array $shipment): array => [
            (int) $shipment['inventory_id'] => array_map(static fn (array $line): array => [$line['purchasable_type'], (int) $line['purchasable_id'], (int) $line['qty']], $shipment['lines']),
        ])->all());
        $parcel = OrderShipment::query()->with('lines')->where('order_id', $order->id)->sole();
        $this->assertSame($this->cirebon->id, (int) $parcel->inventory_id);
        $this->assertSame([[$this->bundle->getMorphClass(), $this->bundle->id, 2]], $parcel->lines->map(static fn ($line): array => [$line->purchasable_type, (int) $line->purchasable_id, (int) $line->qty])->all());

        // The order keeps what it was sold with, whatever staff link later.
        $contents = BundleContents::ofOrders([$order->id])[$order->id]['variant:'.$this->bundle->id];
        $this->assertSame([['SET-19', 1], ['SET-27', 2]], array_map(static fn ($item): array => [$item->sku, $item->quantity], $contents));
    }

    public function test_a_bundle_and_its_glass_sold_on_its_own_share_the_glasses(): void
    {
        $this->stockIn($this->case, $this->cirebon, 20);
        $this->stockIn($this->glass, $this->cirebon, 4);
        $this->linkBundle();

        $this->buyer();
        $this->checkoutOf([[$this->bundle, 2], [$this->glass, 2]]);

        // Another buyer took a glass after the courier was picked.
        $this->glass->decreaseStock($this->cirebon->id, 1);
        $rows = InventoryHistory::query()->count();

        $lines = collect($this->getJson('/api/v1/cart')->assertOk()->json('data.lines'))->keyBy('purchasable_id');
        $this->assertNull($lines[$this->bundle->id]['stock_left'], 'The bundle line alone fits.');
        $this->assertSame(1, $lines[$this->glass->id]['stock_left'], 'One glass is left beside the two bundles.');

        $this->placeOrder()->assertStatus(422)->assertJsonPath('message', __('Some items in your cart are no longer in stock. Please update your cart and try again.'));
        $this->assertSame(0, Order::query()->count());
        $this->assertSame($rows, InventoryHistory::query()->count(), 'Nothing was reserved.');
        $this->assertSame([3, 0], $this->own($this->glass));
        $this->assertSame([20, 0], $this->own($this->case));
    }

    public function test_exactly_enough_glasses_for_the_bundle_and_the_single_glass_place_the_order(): void
    {
        $this->stockIn($this->case, $this->cirebon, 20);
        $this->stockIn($this->glass, $this->cirebon, 4);
        $this->linkBundle();

        $this->buyer();
        $this->checkoutOf([[$this->bundle, 2], [$this->glass, 2]]);
        $this->assertSame([null, null], collect($this->getJson('/api/v1/cart')->json('data.lines'))->pluck('stock_left')->all());
        $this->placeOrder()->assertCreated();

        $this->assertSame([0, 0], $this->own($this->glass));
        $this->assertSame([18, 0], $this->own($this->case));
        $this->assertSame(0, $this->bundle->fresh()->stock);
    }

    public function test_the_plan_never_counts_the_glasses_twice(): void
    {
        $this->stockIn($this->case, $this->cirebon, 20);
        $this->stockIn($this->glass, $this->cirebon, 3);
        $this->linkBundle();

        $this->buyer();
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->listing->id, 'variant_id' => $this->bundle->id, 'quantity' => 2])->assertOk();
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->listing->id, 'variant_id' => $this->glass->id, 'quantity' => 2])->assertOk();
        $this->postJson('/api/v1/checkout/shipping-address', [
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'phone_number' => '081234567890',
        ])->assertOk();

        // Four glasses asked, three in stock: no warehouse can ship the cart.
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->courier->id])->assertStatus(422);
        $this->assertNull(CartCheckout::query()->sole()->allocation_plan);
    }

    /**
     * Staff changed the bundle's components while the order waited for its
     * stock rows: the rows it holds are not the ones the bundle takes now.
     */
    public function test_an_order_whose_bundle_changed_while_it_waited_is_refused(): void
    {
        $this->stockIn($this->case, $this->cirebon, 20);
        $this->stockIn($this->glass, $this->cirebon, 10);
        $this->linkBundle();
        $this->buyer();
        $this->checkoutOf([[$this->bundle, 1]]);
        $rows = InventoryHistory::query()->count();

        // What a save of the bundle commits while place order waits at its rows.
        $changed = false;
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$changed): void {
            if (! $changed && preg_match('/^select "id" from "'.preg_quote(shopper_table('product_variants'), '/').'" where "id" in \(.+\) order by "id" asc( for update)?$/', $query->sql) === 1) {
                $changed = true;
                DB::table('bundle_components')->where('bundle_id', $this->bundle->id)->where('component_id', $this->glass->id)->update(['quantity' => 2]);
            }
        });

        $this->placeOrder()->assertStatus(422)->assertJsonPath('message', 'Isi paket Set iPhone 17 / Bundle Case + TG baru saja diubah. Periksa lagi keranjangmu.');
        $this->assertTrue($changed);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame($rows, InventoryHistory::query()->count(), 'Nothing was reserved.');
        $this->assertFalse(Cart::query()->sole()->completed_at !== null);
    }
}
