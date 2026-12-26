<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Actions\Checkout\FetchDeliveryRates;
use App\Actions\Orders\CancelOrderWithProviders;
use App\Actions\Shipping\MirrorManualShopperShipping;
use App\Actions\Warehouse\OverrideAllocation;
use App\Jobs\CancelShipmentBooking;
use App\Listeners\CancelShipmentsOnOrderCancelled;
use App\Livewire\Shopper\OrderNotes;
use App\Livewire\Shopper\Pages\OrderDetail;
use App\Models\OrderNote;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\User;
use App\Shipping\Contracts\CancelsShipments;
use App\Shipping\ParcelHandover;
use App\Shipping\ShipmentMetadata;
use App\Support\FinanceReportService;
use App\Support\ProviderBusy;
use Closure;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Events\Orders\OrderCancelled;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\OrderShipping;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Shipping\DataTransferObjects\Address;
use Shopper\Shipping\Drivers\Driver;
use Shopper\Shipping\Facades\Shipping;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * QA 2026-12-26 ISSUE-4: staff cancelled paid orders whose parcel was booked
 * with the courier (it had a resi) but not collected. The cancel leaves a
 * booked resi to its driver, the driver withdrew the booking, and nothing put
 * the units back: Oraimo Watch 5N stayed at 21 in Cirebon, and the finance
 * report charged the cost of a unit that never left.
 */
final class WithdrawnParcelStockTest extends TestCase
{
    use RefreshDatabase;

    private ParcelCoDriver $parcelCo;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->parcelCo = new ParcelCoDriver;
        $parcelCo = $this->parcelCo;
        Shipping::extend('parcelco', static fn (): ParcelCoDriver => $parcelCo);
        config()->set('shopper.shipping.drivers.parcelco.enabled', true);
    }

    public function test_staff_cancel_puts_the_units_of_a_withdrawn_booking_back_in_its_own_warehouse(): void
    {
        [$order, $product, $cirebon, $bandung] = $this->paidOrderWithBookedParcel();

        Livewire::actingAs($this->admin())
            ->test(OrderDetail::class, ['order' => $order])
            ->callAction('cancelOrder', data: ['reason' => 'Stok rusak']);

        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame(1, $this->parcelCo->asked);
        $this->assertSame(5, $product->stockInventory($bandung->id), 'The unit is back where the parcel was packed.');
        $this->assertSame(7, $product->stockInventory($cirebon->id));
        $this->assertSame(0, FinanceReportService::costOfGoods($order->refresh()->load('items')), 'Nothing was sold.');
        $this->assertContains('Stok paket resi RESI-1 kembali ke Gudang Bandung: penyedia pengiriman membatalkan paketnya.', $this->notes($order));
        $this->assertSame([], array_filter($this->notes($order), static fn (string $note): bool => str_contains($note, 'belum kembali')));
    }

    public function test_nothing_comes_back_while_the_provider_refuses_and_staff_read_why(): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel();
        $this->parcelCo->answer = 'refuse';

        resolve(CancelOrderWithProviders::class)->handle($order);

        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame(4, $product->stockInventory($bandung->id));
        $this->assertSame(300000, FinanceReportService::costOfGoods($order->load('items')));
        $this->assertContains(
            'Stok paket resi RESI-1 belum kembali ke Gudang Bandung: penyedia pengiriman belum membatalkan paketnya. Stok kembali sendiri begitu pembatalannya dikonfirmasi. Bila kurir sudah membawa paketnya, tambahkan stoknya setelah paket kembali ke toko.',
            $this->notes($order),
        );
    }

    public function test_the_queued_retry_puts_the_units_back_once(): void
    {
        Queue::fake();
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel();
        $this->parcelCo->answer = 'busy';

        resolve(CancelOrderWithProviders::class)->handle($order);
        $this->assertSame(4, $product->stockInventory($bandung->id));

        $this->parcelCo->answer = 'confirm';
        $job = Queue::pushed(CancelShipmentBooking::class)->sole();
        $this->app->call([$job, 'handle']);
        $this->assertSame(5, $product->stockInventory($bandung->id));

        // A second confirmation (a webhook after the retry) returns nothing more.
        $shipment = OrderShipment::query()->where('order_id', $order->id)->sole();
        OrderShipment::query()->whereKey($shipment->id)->update(['status' => 'labeled']);
        $shipment->refresh()->forceFill(['status' => 'cancelled'])->save();
        $this->assertSame(5, $product->stockInventory($bandung->id));
    }

    public function test_a_cancellation_confirmed_later_puts_the_units_back(): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel();
        $this->parcelCo->answer = 'later';

        resolve(CancelOrderWithProviders::class)->handle($order);
        $this->assertSame(4, $product->stockInventory($bandung->id));

        // What a provider webhook or the tracking sync writes once it confirms.
        OrderShipment::query()->where('order_id', $order->id)->sole()->forceFill(['status' => 'cancelled'])->save();

        $this->assertSame(5, $product->stockInventory($bandung->id));
    }

    public function test_a_parcel_withdrawn_while_its_order_stays_open_keeps_the_units_for_the_order(): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel();

        OrderShipment::query()->where('order_id', $order->id)->sole()->forceFill(['status' => 'cancelled'])->save();

        $this->assertSame(OrderStatus::Processing, $order->refresh()->status);
        $this->assertSame(4, $product->stockInventory($bandung->id));
    }

    public function test_a_parcel_the_courier_collected_gives_nothing_back(): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel(['status' => 'picked_up']);

        Livewire::actingAs($this->admin())
            ->test(OrderDetail::class, ['order' => $order])
            ->callAction('cancelOrder', data: ['parcel_with_courier' => true]);

        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame(1, $this->parcelCo->asked);
        $this->assertSame('cancelled', OrderShipment::query()->where('order_id', $order->id)->value('status'));
        $this->assertSame(4, $product->stockInventory($bandung->id), 'Staff add a recalled parcel back themselves.');
    }

    public function test_only_the_withdrawn_parcel_of_a_split_order_comes_back(): void
    {
        [$order, $product, $cirebon, $bandung] = $this->paidOrderWithBookedParcel();
        $order->items()->sole()->update(['quantity' => 2]);
        $product->decreaseStock($cirebon->id, 1, 0, 'order_reserved', null, null, $order);
        $onTheRoad = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $cirebon->id,
            'driver' => 'parcelco',
            'external_reference' => 'PC-2',
            'awb' => 'RESI-2',
            'status' => 'in_transit',
            'cost' => 9000,
        ]);
        $onTheRoad->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'qty' => 1]);
        $this->parcelCo->refuse = ['RESI-2'];

        resolve(CancelOrderWithProviders::class)->handle($order);

        $this->assertSame(5, $product->stockInventory($bandung->id));
        $this->assertSame(6, $product->stockInventory($cirebon->id), 'The parcel on the road stays out of stock.');
        $this->assertSame('in_transit', $onTheRoad->refresh()->status);
    }

    public function test_every_withdrawn_parcel_of_a_split_order_comes_back(): void
    {
        [$order, $product, $cirebon, $bandung] = $this->paidOrderWithBookedParcel();
        $order->items()->sole()->update(['quantity' => 2]);
        $product->decreaseStock($cirebon->id, 1, 0, 'order_reserved', null, null, $order);
        $second = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $cirebon->id,
            'driver' => 'parcelco',
            'external_reference' => 'PC-2',
            'awb' => 'RESI-2',
            'status' => 'labeled',
            'cost' => 9000,
        ]);
        $second->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'qty' => 1]);
        $this->parcelCo->answer = 'later';

        resolve(CancelOrderWithProviders::class)->handle($order);
        OrderShipment::query()->where('awb', 'RESI-1')->sole()->forceFill(['status' => 'cancelled'])->save();
        $second->refresh()->forceFill(['status' => 'cancelled'])->save();

        $this->assertSame(5, $product->stockInventory($bandung->id));
        $this->assertSame(7, $product->stockInventory($cirebon->id));
    }

    /**
     * Review 3 finding 1: the provider dropped the Bandung parcel while the
     * order was open (its units stayed with the order), then staff cancelled
     * the order and the provider withdrew the Cirebon parcel.
     */
    public function test_a_parcel_withdrawn_while_the_order_was_open_comes_back_at_the_cancel_next_to_a_booked_one(): void
    {
        [$order, $product, $cirebon, $bandung] = $this->paidOrderWithBookedParcel();
        $this->secondParcel($order, $product, $cirebon, ['status' => 'labeled']);
        OrderShipment::query()->where('awb', 'RESI-1')->sole()->forceFill(['status' => 'cancelled'])->save();
        $this->assertSame(4, $product->stockInventory($bandung->id), 'Still the open order\'s unit.');

        resolve(CancelOrderWithProviders::class)->handle($order);

        $this->assertSame(5, $product->stockInventory($bandung->id));
        $this->assertSame(7, $product->stockInventory($cirebon->id));
        $this->assertContains('Stok paket resi RESI-1 kembali ke Gudang Bandung: penyedia pengiriman membatalkan paketnya.', $this->notes($order));
        $this->assertContains('Stok paket resi RESI-2 kembali ke OceanMall Cirebon: penyedia pengiriman membatalkan paketnya.', $this->notes($order));

        // A late webhook for either parcel and a second cancel give nothing more.
        foreach (OrderShipment::query()->where('order_id', $order->id)->get() as $parcel) {
            OrderShipment::query()->whereKey($parcel->id)->update(['status' => 'labeled']);
            $parcel->refresh()->forceFill(['status' => 'cancelled'])->save();
        }
        resolve(CancelOrderWithProviders::class)->handle($order->refresh());

        $this->assertSame(5, $product->stockInventory($bandung->id));
        $this->assertSame(7, $product->stockInventory($cirebon->id));
    }

    public function test_a_parcel_withdrawn_while_the_order_was_open_comes_back_at_the_cancel_next_to_one_not_booked(): void
    {
        [$order, $product, $cirebon, $bandung] = $this->paidOrderWithBookedParcel();
        $this->secondParcel($order, $product, $cirebon, ['status' => 'pending', 'awb' => null, 'external_reference' => null]);
        OrderShipment::query()->where('awb', 'RESI-1')->sole()->forceFill(['status' => 'cancelled'])->save();

        resolve(CancelOrderWithProviders::class)->handle($order);

        $this->assertSame(5, $product->stockInventory($bandung->id));
        $this->assertSame(7, $product->stockInventory($cirebon->id));
    }

    public function test_a_parcel_its_provider_cancelled_after_the_courier_collected_it_stays_out_at_the_cancel(): void
    {
        [$order, $product, $cirebon, $bandung] = $this->paidOrderWithBookedParcel(['status' => 'picked_up']);
        $this->secondParcel($order, $product, $cirebon, ['status' => 'pending', 'awb' => null, 'external_reference' => null]);
        OrderShipment::query()->where('awb', 'RESI-1')->sole()->forceFill(['status' => 'cancelled'])->save();

        resolve(CancelOrderWithProviders::class)->handle($order);

        $this->assertSame(4, $product->stockInventory($bandung->id), 'The courier had it: staff add it back once it is in the store.');
        $this->assertSame(7, $product->stockInventory($cirebon->id));
    }

    /**
     * The Bandung parcel failed, its reship was withdrawn while the order
     * was open, and staff reshipped the failed parcel again: the second
     * reship holds those units now.
     */
    public function test_a_withdrawn_reship_whose_units_a_later_reship_took_over_gives_nothing_back(): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel(['status' => 'delivery_failed']);
        $failed = OrderShipment::query()->where('order_id', $order->id)->sole();
        $first = $this->reshipOf($failed, $product, 'labeled', 'RESI-9');
        $first->forceFill(['status' => 'cancelled'])->save();
        $second = $this->reshipOf($failed, $product, 'pending');

        resolve(CancelOrderWithProviders::class)->handle($order);

        $this->assertSame('cancelled', $second->refresh()->status);
        $this->assertSame(5, $product->stockInventory($bandung->id), 'Back once, through the reship that held the units.');
    }

    /** The courier still has the first reship's unit: the second one, never collected, has none to give back. */
    public function test_a_reship_collected_and_then_cancelled_keeps_its_unit_out_after_the_next_reship(): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel(['status' => 'returned']);
        $failed = OrderShipment::query()->where('order_id', $order->id)->sole();
        $first = $this->reshipOf($failed, $product, 'picked_up', 'RESI-9');
        $first->forceFill(['status' => 'cancelled'])->save();
        $second = $this->reshipOf($failed, $product, 'pending');

        resolve(CancelOrderWithProviders::class)->handle($order);

        $this->assertSame('cancelled', $second->refresh()->status);
        $this->assertSame(4, $product->stockInventory($bandung->id));
        $this->assertContains(
            'Stok paket resi RESI-9 belum kembali ke Gudang Bandung: kurir sudah menjemput paketnya sebelum penyedia pengiriman membatalkannya. Tambahkan stoknya setelah paket kembali ke toko.',
            $this->notes($order),
        );
    }

    /** What staff read about a live parcel whose units stay out, whoever has it. */
    #[DataProvider('liveParcelsWhoseStockStaysOut')]
    public function test_staff_read_why_a_live_parcel_keeps_its_units_out(array $parcel, bool $driverOn, string $why): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel($parcel);
        config()->set('shopper.shipping.drivers.parcelco.enabled', $driverOn);
        $this->parcelCo->answer = 'refuse';

        resolve(CancelOrderWithProviders::class)->handle($order);

        $this->assertSame(4, $product->stockInventory($bandung->id));
        $this->assertSame([$why], array_values(array_filter(
            array_map(static fn (string $note): string => explode('belum kembali ke Gudang Bandung: ', $note)[1] ?? '', $this->notes($order)),
        )));
    }

    /** @return iterable<string, array{array<string, mixed>, bool, string}> */
    public static function liveParcelsWhoseStockStaysOut(): iterable
    {
        $collected = 'kurir sudah membawa paketnya. Tambahkan stoknya setelah paket kembali ke toko.';

        yield 'collected, its driver switched off' => [['status' => 'picked_up'], false, $collected];
        yield 'collected, its provider refuses' => [['status' => 'in_transit'], true, $collected];
        yield 'not delivered, its driver switched off' => [['status' => 'delivery_failed'], false, $collected];
        yield 'not delivered, its provider refuses' => [['status' => 'delivery_failed'], true, $collected];
        yield 'sent back to the store' => [['status' => 'returned'], true, 'paketnya sudah dikirim balik ke toko. Tambahkan stoknya bila barangnya sudah diterima dan masih layak dijual.'];
        $typed = 'resinya diketik staf, jadi paketnya dianggap sudah diserahkan ke kurir. Tambahkan stoknya bila paketnya kembali ke toko.';

        yield 'a resi staff typed in' => [['driver' => null, 'external_reference' => null, 'awb' => 'MAN-1'], true, $typed];
        yield 'a resi staff typed in for a provider parcel' => [['external_reference' => null, 'awb' => 'MAN-1'], true, $typed];
    }

    /** Bandung's unit is with its courier; the one staff shipped by hand was Cirebon's. */
    public function test_the_note_names_the_warehouse_the_units_were_reserved_in(): void
    {
        [$order, $product, $cirebon] = $this->paidOrderWithBookedParcel(['status' => 'picked_up']);
        OrderShipment::query()->where('order_id', $order->id)->sole()->forceFill(['status' => 'cancelled'])->save();
        $this->secondParcel($order, $product, $cirebon, ['status' => 'labeled'])->forceFill(['status' => 'cancelled'])->save();
        $this->shipByHand($order, 'MAN-1');
        OrderShipment::query()->where('awb', 'MAN-1')->sole()->forceFill(['status' => 'picked_up'])->save();
        OrderShipment::query()->where('awb', 'MAN-1')->sole()->forceFill(['status' => 'cancelled'])->save();

        resolve(CancelOrderWithProviders::class)->handle($order->refresh());

        $out = implode("\n", $this->notes($order));
        $this->assertStringContainsString('Stok paket resi RESI-1 belum kembali ke Gudang Bandung:', $out);
        $this->assertStringContainsString('Stok paket resi MAN-1 belum kembali ke OceanMall Cirebon:', $out);
    }

    /** Codex re-check: the reship reserves nothing itself, but a unit staff move into it is reserved for it. */
    public function test_a_unit_staff_moved_into_a_reship_comes_back_with_it(): void
    {
        [$order, $product, $cirebon, $bandung] = $this->paidOrderWithBookedParcel(['status' => 'delivery_failed']);
        $reship = $this->reshipOf(OrderShipment::query()->where('order_id', $order->id)->sole(), $product, 'pending');
        $this->moveSecondUnitTo($bandung, $order, $product, $cirebon);
        $this->assertSame([2], $reship->lines()->pluck('qty')->map(static fn ($qty): int => (int) $qty)->all());
        $this->assertSame([7, 3], [$product->stockInventory($cirebon->id), $product->stockInventory($bandung->id)]);

        resolve(CancelOrderWithProviders::class)->handle($order);

        $this->assertSame([7, 5], [$product->stockInventory($cirebon->id), $product->stockInventory($bandung->id)]);
    }

    /** The reship was withdrawn with the moved unit in it; the courier has only the failed parcel's unit, in a later reship. */
    public function test_a_unit_moved_into_a_withdrawn_reship_comes_back_while_a_later_reship_is_out(): void
    {
        [$order, $product, $cirebon, $bandung] = $this->paidOrderWithBookedParcel(['status' => 'delivery_failed']);
        $failed = OrderShipment::query()->where('order_id', $order->id)->sole();
        $first = $this->reshipOf($failed, $product, 'pending');
        $this->moveSecondUnitTo($bandung, $order, $product, $cirebon);
        $first->refresh()->forceFill(['status' => 'cancelled'])->save();
        $this->reshipOf($failed, $product, 'picked_up', 'RESI-9');

        resolve(CancelOrderWithProviders::class)->handle($order);

        $this->assertSame([7, 4], [$product->stockInventory($cirebon->id), $product->stockInventory($bandung->id)]);
    }

    /**
     * Review 3 finding 2: the tracking sync records the courier's pickup scan
     * while the cancel call is in flight; the driver then saves the copy it
     * read before the scan.
     */
    public function test_a_pickup_scan_recorded_while_the_cancel_call_is_in_flight_keeps_the_units_out(): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel();
        $this->parcelCo->duringCall = static function (OrderShipment $held): void {
            OrderShipment::query()->whereKey($held->id)->sole()->forceFill(['status' => 'picked_up'])->save();
        };

        resolve(CancelOrderWithProviders::class)->handle($order);

        $this->assertSame('cancelled', OrderShipment::query()->where('order_id', $order->id)->value('status'));
        $this->assertSame(4, $product->stockInventory($bandung->id));
        $this->assertContains(
            'Stok paket resi RESI-1 belum kembali ke Gudang Bandung: kurir sudah menjemput paketnya sebelum penyedia pengiriman membatalkannya. Tambahkan stoknya setelah paket kembali ke toko.',
            $this->notes($order),
        );
    }

    public function test_staff_read_that_the_units_are_out_when_the_courier_collected_the_parcel_before_its_cancel(): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel();
        Event::fake([OrderCancelled::class]);
        $cancelled = resolve(CancelOrderWithProviders::class)->handle($order);

        // The scan lands after the cancel committed, before its listener runs.
        OrderShipment::query()->where('order_id', $order->id)->sole()->forceFill(['status' => 'picked_up'])->save();
        resolve(CancelShipmentsOnOrderCancelled::class)->handle(new OrderCancelled($cancelled));

        $this->assertSame('cancelled', OrderShipment::query()->where('order_id', $order->id)->value('status'));
        $this->assertSame(4, $product->stockInventory($bandung->id));
        $this->assertContains(
            'Stok paket resi RESI-1 belum kembali ke Gudang Bandung: kurir sudah menjemput paketnya sebelum penyedia pengiriman membatalkannya. Tambahkan stoknya setelah paket kembali ke toko.',
            $this->notes($order),
        );
    }

    public function test_a_lone_parcel_its_provider_cancelled_after_pickup_stays_out_and_staff_read_why(): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel(['status' => 'in_transit']);
        OrderShipment::query()->where('order_id', $order->id)->sole()->forceFill(['status' => 'cancelled'])->save();

        resolve(CancelOrderWithProviders::class)->handle($order);

        $this->assertSame(4, $product->stockInventory($bandung->id));
        $this->assertContains(
            'Stok paket resi RESI-1 belum kembali ke Gudang Bandung: kurir sudah menjemput paketnya sebelum penyedia pengiriman membatalkannya. Tambahkan stoknya setelah paket kembali ke toko.',
            $this->notes($order),
        );
    }

    /** A parcel cancelled by a release that did not record whether its courier had it. */
    public function test_staff_check_a_parcel_whose_pickup_was_not_recorded(): void
    {
        [$order, $product, $cirebon, $bandung] = $this->paidOrderWithBookedParcel();
        OrderShipment::query()->where('order_id', $order->id)->update(['status' => 'cancelled']);
        $this->secondParcel($order, $product, $cirebon, ['status' => 'labeled']);

        resolve(CancelOrderWithProviders::class)->handle($order);

        $this->assertSame(4, $product->stockInventory($bandung->id));
        $this->assertSame(7, $product->stockInventory($cirebon->id));
        $this->assertContains(
            'Stok paket resi RESI-1 belum kembali ke Gudang Bandung: penyedia pengiriman sudah membatalkannya, tetapi tidak tercatat apakah kurir sudah menjemputnya. Tambahkan stoknya bila barangnya ada di toko.',
            $this->notes($order),
        );
    }

    /**
     * Review 4 finding 1: the booking was withdrawn, staff shipped the same
     * unit by hand under their own resi, then cancelled the order.
     */
    public function test_a_unit_staff_shipped_by_hand_after_its_booking_was_withdrawn_stays_out(): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel();
        OrderShipment::query()->where('order_id', $order->id)->sole()->forceFill(['status' => 'cancelled'])->save();
        $this->shipByHand($order, 'MAN-1');

        $this->assertSame([1], $this->unitsUnder('MAN-1'));

        resolve(CancelOrderWithProviders::class)->handle($order->refresh());

        $this->assertSame(4, $product->stockInventory($bandung->id), 'The unit is on the road under MAN-1.');
    }

    public function test_a_unit_packed_by_hand_but_not_handed_over_comes_back_once(): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel();
        OrderShipment::query()->where('order_id', $order->id)->sole()->forceFill(['status' => 'cancelled'])->save();
        $this->shipByHand($order, null, [$order->items()->sole()]);

        $this->assertSame(2, OrderShipment::query()->where('order_id', $order->id)->count());

        resolve(CancelOrderWithProviders::class)->handle($order->refresh());

        $this->assertSame(5, $product->stockInventory($bandung->id));
    }

    public function test_only_what_staff_shipped_by_hand_stays_out(): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel();
        $cable = Product::factory()->standard()->create(['name' => 'Kabel']);
        $cable->mutateStock($bandung->id, 9);
        OrderItem::query()->create([
            'order_id' => $order->id,
            'name' => 'Kabel',
            'sku' => 'KBL-1',
            'product_type' => $cable->getMorphClass(),
            'product_id' => $cable->id,
            'quantity' => 2,
            'unit_price_amount' => 10000,
        ]);
        $cable->decreaseStock($bandung->id, 2, 0, 'order_reserved', null, null, $order);
        $booked = OrderShipment::query()->where('order_id', $order->id)->sole();
        $booked->lines()->create(['purchasable_type' => $cable->getMorphClass(), 'purchasable_id' => $cable->id, 'qty' => 2]);
        $booked->forceFill(['status' => 'cancelled'])->save();
        $this->shipByHand($order, 'MAN-1', [$order->items()->where('sku', 'KBL-1')->sole()]);

        $this->assertSame([2], $this->unitsUnder('MAN-1'));

        resolve(CancelOrderWithProviders::class)->handle($order->refresh());

        $this->assertSame(7, $cable->stockInventory($bandung->id), 'Shipped by hand.');
        $this->assertSame(5, $product->stockInventory($bandung->id), 'Never left the store.');
    }

    public function test_a_unit_shipped_by_hand_twice_is_still_one_unit(): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel();
        OrderShipment::query()->where('order_id', $order->id)->sole()->forceFill(['status' => 'cancelled'])->save();
        $this->shipByHand($order, 'MAN-1');
        OrderShipment::query()->where('awb', 'MAN-1')->sole()->forceFill(['status' => 'cancelled'])->save();
        $this->shipByHand($order, 'MAN-2');

        $this->assertSame([1], $this->unitsUnder('MAN-2'));

        OrderShipment::query()->where('awb', 'MAN-2')->sole()->forceFill(['status' => 'cancelled'])->save();
        resolve(CancelOrderWithProviders::class)->handle($order->refresh());

        // MAN-1 left under the resi staff typed and was cancelled with no
        // record of whether its courier had it: its unit waits for staff.
        $this->assertSame(4, $product->stockInventory($bandung->id));
        $this->assertSame(
            ['Stok paket resi MAN-1 belum kembali ke Gudang Bandung: penyedia pengiriman sudah membatalkannya, tetapi tidak tercatat apakah kurir sudah menjemputnya. Tambahkan stoknya bila barangnya ada di toko.'],
            array_values(array_filter($this->notes($order), static fn (string $note): bool => str_contains($note, 'belum kembali'))),
        );
    }

    public function test_a_komerce_delivery_cancelled_for_a_cancelled_order_puts_the_units_back(): void
    {
        $this->requireModules('Komerce');
        config()->set('komerce.shipping_delivery_api_key', 'test-komerce-key');
        config()->set('komerce.rajaongkir.delivery_base_url', 'https://delivery.example.invalid');
        Http::fake(['https://delivery.example.invalid/order/api/v1/orders/cancel' => Http::response([
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => ['order_no' => 'RO-QA-122'],
        ])]);
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel([
            'driver' => 'rajaongkir',
            'external_reference' => 'RO-QA-122',
            'metadata' => ['komerce' => ['order_id' => '122', 'order_no' => 'RO-QA-122']],
        ]);

        resolve(CancelOrderWithProviders::class)->handle($order);

        $this->assertSame('cancelled', OrderShipment::query()->where('order_id', $order->id)->value('status'));
        $this->assertSame(5, $product->stockInventory($bandung->id));
    }

    /**
     * Review 6 S1: the courier had the Bandung parcel when its provider
     * cancelled it, the Cirebon booking was withdrawn, and staff shipped one
     * unit by hand. Only the Cirebon unit was in the store to ship: both are out.
     */
    public function test_a_unit_shipped_by_hand_stands_for_a_unit_that_was_in_the_store(): void
    {
        [$order, $product, $cirebon, $bandung] = $this->paidOrderWithBookedParcel(['status' => 'picked_up']);
        $this->secondParcel($order, $product, $cirebon, ['status' => 'labeled']);
        $first = $order->items()->sole();
        $first->update(['quantity' => 1]);
        $second = $first->replicate();
        $second->save();
        foreach (OrderShipment::query()->where('order_id', $order->id)->get() as $parcel) {
            $parcel->forceFill(['status' => 'cancelled'])->save();
        }
        $this->shipByHand($order, 'MAN-1', [$second]);

        resolve(CancelOrderWithProviders::class)->handle($order->refresh());

        $this->assertSame(4, $product->stockInventory($bandung->id), 'With the courier of RESI-1.');
        $this->assertSame(6, $product->stockInventory($cirebon->id), 'On the road under MAN-1.');
    }

    /**
     * Review 6 S2: the provider withdraws the Bandung booking while staff's
     * cancel gives the unbooked Cirebon parcel back.
     */
    #[DataProvider('momentsDuringTheCancel')]
    public function test_a_booking_withdrawn_while_the_cancel_runs_still_comes_back(string $statement): void
    {
        [$order, $product, $cirebon, $bandung] = $this->paidOrderWithBookedParcel();
        $booked = OrderShipment::query()->where('order_id', $order->id)->sole();
        $this->secondParcel($order, $product, $cirebon, ['status' => 'pending', 'awb' => null, 'driver' => 'manual', 'external_reference' => null]);
        $withdrawn = false;
        DB::listen(static function (QueryExecuted $query) use (&$withdrawn, $booked, $statement): void {
            if (! $withdrawn && str_contains($query->sql, $statement)) {
                $withdrawn = true;
                $booked->fresh()->forceFill(['status' => 'cancelled'])->save();
            }
        });

        resolve(CancelOrderWithProviders::class)->handle($order);

        $this->assertTrue($withdrawn);
        $this->assertSame(5, $product->stockInventory($bandung->id));
        $this->assertSame(7, $product->stockInventory($cirebon->id));
    }

    /** @return array<string, array{string}> */
    public static function momentsDuringTheCancel(): array
    {
        return [
            'before it reads the parcels' => ['from "order_shipment_lines"'],
            'while it writes the stock back' => ['insert into "sh_inventory_histories"'],
        ];
    }

    /**
     * Review 6 S3: the tracking sync saves the history of a copy it read
     * before the provider withdrew the booking (KiriminAjaTracker does).
     */
    public function test_a_save_of_an_older_copy_keeps_the_withdrawal_on_record(): void
    {
        [$order, $product, $cirebon, $bandung] = $this->paidOrderWithBookedParcel();
        $this->secondParcel($order, $product, $cirebon, ['status' => 'in_transit']);
        $older = OrderShipment::query()->where('awb', 'RESI-1')->sole();
        $older->fresh()->forceFill(['status' => 'cancelled'])->save();

        $older->forceFill(['metadata' => [ShipmentMetadata::TRACKING_HISTORY => [['description' => 'Paket dibatalkan']]]])->save();

        $stored = $older->fresh();
        $this->assertSame('cancelled', $stored->status);
        $this->assertTrue(ParcelHandover::withdrawnBeforePickup($stored));
        $this->assertSame([['description' => 'Paket dibatalkan']], $stored->metadata[ShipmentMetadata::TRACKING_HISTORY]);

        resolve(CancelOrderWithProviders::class)->handle($order->refresh());

        $this->assertSame(5, $product->stockInventory($bandung->id));
        $this->assertSame(6, $product->stockInventory($cirebon->id), 'On the road.');
    }

    /** Review 6 S4: both bookings were withdrawn and staff packed both units by hand, no resi yet. */
    public function test_units_packed_by_hand_go_back_to_the_warehouses_they_were_reserved_in(): void
    {
        [$order, $product, $cirebon, $bandung] = $this->paidOrderWithBookedParcel();
        $this->secondParcel($order, $product, $cirebon, ['status' => 'labeled']);
        foreach (OrderShipment::query()->where('order_id', $order->id)->get() as $parcel) {
            $parcel->forceFill(['status' => 'cancelled'])->save();
        }
        $this->shipByHand($order, null, [$order->items()->sole()]);

        resolve(CancelOrderWithProviders::class)->handle($order->refresh());

        $this->assertSame(5, $product->stockInventory($bandung->id));
        $this->assertSame(7, $product->stockInventory($cirebon->id));
    }

    /**
     * Review 6 S5: the provider took the booking but has not issued its resi,
     * and refuses the cancel. Its stock waits for the provider, and staff
     * read why on the order page.
     */
    public function test_a_booking_without_a_resi_keeps_its_units_out_until_its_provider_withdraws_it(): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel(['awb' => null, 'status' => 'pending']);
        $this->parcelCo->answer = 'refuse';

        resolve(CancelOrderWithProviders::class)->handle($order);

        $parcel = OrderShipment::query()->where('order_id', $order->id)->sole();
        $this->assertSame('pending', $parcel->status);
        $this->assertSame(4, $product->stockInventory($bandung->id));
        Livewire::actingAs($this->admin())
            ->test(OrderNotes::class, ['order' => $order->refresh()])
            ->assertSee('Stok paket resi PC-1 belum kembali ke Gudang Bandung: penyedia pengiriman belum membatalkan paketnya. Stok kembali sendiri begitu pembatalannya dikonfirmasi.');

        // The tracking sync or a webhook confirms the withdrawal later.
        $parcel->forceFill(['status' => 'cancelled'])->save();

        $this->assertSame(5, $product->stockInventory($bandung->id));
    }

    /**
     * Review 6 S6: a lone parcel an older release cancelled without recording
     * whether its courier had it. Staff check; nothing comes back by itself.
     */
    public function test_a_booking_whose_driver_is_switched_off_keeps_its_units_out_until_its_provider_withdraws_it(): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel(['awb' => null, 'status' => 'pending']);
        config()->set('shopper.shipping.drivers.parcelco.enabled', false);

        resolve(CancelOrderWithProviders::class)->handle($order);

        $parcel = OrderShipment::query()->where('order_id', $order->id)->sole();
        $this->assertSame(0, $this->parcelCo->asked);
        $this->assertSame('pending', $parcel->status, 'nobody told the provider: a courier may still come');
        $this->assertSame(4, $product->stockInventory($bandung->id));
        $this->assertStringContainsString('belum kembali ke Gudang Bandung', implode("\n", $this->notes($order)));
        $this->assertStringContainsString('Batalkan paketnya di dasbor penyedia', implode("\n", $this->notes($order)));

        $parcel->forceFill(['status' => 'cancelled'])->save();
        $this->assertSame(5, $product->stockInventory($bandung->id));
    }

    /** The provider answered the booking right after the cancel had read the parcel. */
    public function test_a_booking_that_lands_while_the_cancel_runs_stays_with_its_provider(): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel(['awb' => null, 'status' => 'pending', 'external_reference' => null]);
        $this->parcelCo->answer = 'refuse';
        $booked = false;

        DB::listen(static function (QueryExecuted $query) use (&$booked, $order): void {
            if (! $booked && str_contains($query->sql, 'from "order_shipments"')) {
                $booked = true;
                OrderShipment::query()->where('order_id', $order->id)->sole()->forceFill(['external_reference' => 'PC-2'])->save();
            }
        });

        resolve(CancelOrderWithProviders::class)->handle($order);

        $this->assertTrue($booked);
        $this->assertSame(1, $this->parcelCo->asked);
        $this->assertSame('pending', OrderShipment::query()->where('order_id', $order->id)->sole()->status);
        $this->assertSame(4, $product->stockInventory($bandung->id));
    }

    /**
     * The booking landed after the cancel had closed its parcel and given the
     * units back, but before the provider was asked: the parcel is open again
     * until the provider lets go.
     */
    #[DataProvider('bookingsThatLandOnAClosedParcel')]
    public function test_a_booking_that_lands_on_a_closed_parcel_is_withdrawn_or_staff_read_about_it(string $answer, bool $driverOn, string $status, bool $warned): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel(['awb' => null, 'status' => 'pending', 'external_reference' => null]);
        $this->parcelCo->answer = $answer;
        Event::fakeFor(static fn (): Order => resolve(CancelOrderWithProviders::class)->handle($order), [OrderCancelled::class]);
        config()->set('shopper.shipping.drivers.parcelco.enabled', $driverOn);

        $parcel = OrderShipment::query()->where('order_id', $order->id)->sole();
        $this->assertSame('cancelled', $parcel->status);
        $parcel->forceFill(['external_reference' => 'PC-2'])->save();
        $this->assertSame('pending', $parcel->status);

        resolve(CancelShipmentsOnOrderCancelled::class)->handle(new OrderCancelled($order->refresh()));

        $this->assertSame($status, $parcel->refresh()->status);
        $this->assertSame(5, $product->stockInventory($bandung->id), 'back once');
        $this->assertSame($warned, in_array('Stok paket resi PC-2 sudah kembali, tetapi bookingnya masih ada di penyedia pengiriman. Pastikan di dasbor penyedia bahwa booking itu batal, dan jangan serahkan paketnya ke kurir.', $this->notes($order), true));

        $parcel->forceFill(['status' => 'cancelled'])->save();
        $this->assertSame(5, $product->stockInventory($bandung->id), 'still once');
    }

    /** @return iterable<string, array{string, bool, string, bool}> */
    public static function bookingsThatLandOnAClosedParcel(): iterable
    {
        yield 'its provider withdraws it' => ['confirm', true, 'cancelled', false];
        yield 'its provider refuses' => ['refuse', true, 'pending', true];
        yield 'its driver is switched off' => ['confirm', false, 'pending', true];
    }

    public function test_the_units_of_a_product_deleted_meanwhile_go_back_to_its_stock(): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel();
        $product->delete();

        resolve(CancelOrderWithProviders::class)->handle($order);

        $product->restore();
        $this->assertSame(1, $product->stockInventory($bandung->id), 'deleting cleared the stock on record, then this unit came back');
        $this->assertStringContainsString('kembali ke Gudang Bandung', implode("\n", $this->notes($order)));
    }

    public function test_a_lone_parcel_whose_pickup_was_not_recorded_stays_out_and_staff_check_it(): void
    {
        [$order, $product, , $bandung] = $this->paidOrderWithBookedParcel();
        OrderShipment::query()->where('order_id', $order->id)->update(['status' => 'cancelled']);

        resolve(CancelOrderWithProviders::class)->handle($order->refresh());

        $this->assertSame(4, $product->stockInventory($bandung->id));
        Livewire::actingAs($this->admin())
            ->test(OrderNotes::class, ['order' => $order->refresh()])
            ->assertSee('Stok paket resi RESI-1 belum kembali ke Gudang Bandung: penyedia pengiriman sudah membatalkannya, tetapi tidak tercatat apakah kurir sudah menjemputnya. Tambahkan stoknya bila barangnya ada di toko.');
    }

    /**
     * A paid order of one Oraimo watch (cost Rp300.000) packed in Bandung under
     * a ParcelCo booking that has its resi and waits for the courier.
     *
     * @param  array<string, mixed>  $parcel
     * @return array{0: Order, 1: Product, 2: Inventory, 3: Inventory}
     */
    private function paidOrderWithBookedParcel(array $parcel = []): array
    {
        $cirebon = Inventory::factory()->create(['name' => 'OceanMall Cirebon', 'is_default' => true]);
        $bandung = Inventory::factory()->create(['name' => 'Gudang Bandung', 'is_default' => false]);
        $product = Product::factory()->standard()->create(['name' => 'Oraimo Watch 5N']);
        $product->mutateStock($cirebon->id, 7);
        $product->mutateStock($bandung->id, 5);

        $order = Order::factory()->create([
            'number' => 'ORD-QA-'.uniqid(),
            'customer_id' => User::factory()->create()->id,
            'currency_code' => 'IDR',
            'price_amount' => 330900,
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => 'shipped',
            'payment_method_id' => PaymentMethod::factory()->create(['driver' => 'manual', 'is_enabled' => true])->id,
        ]);
        OrderItem::query()->create([
            'order_id' => $order->id,
            'name' => 'Oraimo Watch 5N',
            'sku' => 'OSW-806N',
            'product_type' => $product->getMorphClass(),
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price_amount' => 319900,
            'unit_cost_amount' => 300000,
        ]);
        $product->decreaseStock($bandung->id, 1, 0, 'order_reserved', null, null, $order);

        $shipment = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $bandung->id,
            'driver' => 'parcelco',
            'external_reference' => 'PC-1',
            'awb' => 'RESI-1',
            'status' => 'labeled',
            'cost' => 11000,
            'currency_code' => 'IDR',
            ...$parcel,
        ]);
        $shipment->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'qty' => 1]);

        return [$order, $product, $cirebon, $bandung];
    }

    /**
     * A second unit of the order, reserved in Cirebon and packed there.
     *
     * @param  array<string, mixed>  $parcel
     */
    private function secondParcel(Order $order, Product $product, Inventory $cirebon, array $parcel): OrderShipment
    {
        $order->items()->sole()->update(['quantity' => 2]);
        $product->decreaseStock($cirebon->id, 1, 0, 'order_reserved', null, null, $order);
        $shipment = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $cirebon->id,
            'driver' => 'parcelco',
            'external_reference' => 'PC-2',
            'awb' => 'RESI-2',
            'cost' => 9000,
            ...$parcel,
        ]);
        $shipment->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'qty' => 1]);

        return $shipment;
    }

    /** Staff move the order's second unit, reserved in Cirebon, to the parcel of another warehouse. */
    private function moveSecondUnitTo(Inventory $warehouse, Order $order, Product $product, Inventory $cirebon): void
    {
        $line = $this->secondParcel($order, $product, $cirebon, ['status' => 'pending', 'awb' => null, 'external_reference' => null])->lines()->sole();

        $this->app->instance(FetchDeliveryRates::class, new class
        {
            /** @return list<array<string, mixed>> */
            public function handle(): array
            {
                return [['driver' => 'parcelco', 'carrier_code' => 'jne', 'carrier_name' => 'JNE', 'service_code' => 'REG', 'service_name' => 'Reguler', 'amount' => 9000, 'currency' => 'IDR']];
            }
        });

        resolve(OverrideAllocation::class)->handle($order, [[
            'shipment_line_id' => $line->id,
            'qty' => 1,
            'from_inventory_id' => $cirebon->id,
            'to_inventory_id' => $warehouse->id,
        ]]);
    }

    /** What ReshipOrderShipment writes: a new parcel for the same units, no new reservation. */
    private function reshipOf(OrderShipment $failed, Product $product, string $status, ?string $resi = null): OrderShipment
    {
        $reship = OrderShipment::query()->create([
            'order_id' => $failed->order_id,
            'inventory_id' => $failed->inventory_id,
            'driver' => 'parcelco',
            'external_reference' => $resi === null ? null : 'PC-'.$resi,
            'awb' => $resi,
            'status' => $status,
            'cost' => 0,
            'metadata' => [ShipmentMetadata::RESHIP_OF_SHIPMENT_ID => $failed->id],
        ]);
        $reship->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'qty' => 1]);
        $failed->forceFill(['metadata' => [ShipmentMetadata::RESHIPPED_TO_SHIPMENT_ID => $reship->id]])->saveQuietly();

        return $reship;
    }

    /**
     * Shopper's "Buat Label Pengiriman" with the resi staff typed, if any.
     *
     * @param  list<OrderItem>  $items  the items ticked in it
     */
    private function shipByHand(Order $order, ?string $resi, array $items = []): void
    {
        $row = OrderShipping::query()->create([
            'order_id' => $order->id,
            'carrier_id' => Carrier::factory()->create()->id,
            'shipped_at' => now(),
            'tracking_number' => $resi,
        ]);

        foreach ($items as $item) {
            $item->forceFill(['order_shipping_id' => $row->id])->save();
        }

        resolve(MirrorManualShopperShipping::class)->handle($row->refresh());
    }

    /** @return list<int> */
    private function unitsUnder(string $resi): array
    {
        return OrderShipment::query()->where('awb', $resi)->sole()->lines()->pluck('qty')->map(static fn ($qty): int => (int) $qty)->all();
    }

    /** @return list<string> */
    private function notes(Order $order): array
    {
        return OrderNote::query()->where('order_id', $order->id)->pluck('body')->all();
    }

    private function admin(): User
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }
}

/**
 * A courier provider that withdraws a booking (as Komerce and Biteship do),
 * refuses it, is too busy to be asked, or only takes the request and confirms
 * later (as KiriminAja does).
 */
final class ParcelCoDriver extends Driver implements CancelsShipments
{
    public string $answer = 'confirm';

    /** @var list<string> resis it refuses, whatever the answer */
    public array $refuse = [];

    public int $asked = 0;

    /** @var (Closure(OrderShipment): void)|null what another process writes while the call is in flight */
    public ?Closure $duringCall = null;

    public function code(): string
    {
        return 'parcelco';
    }

    public function name(): string
    {
        return 'ParcelCo';
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function calculateRates(Address $from, Address $to, array $packages): Collection
    {
        return collect();
    }

    public function cancelShipment(OrderShipment $shipment): void
    {
        $this->asked++;

        if ($this->duringCall !== null) {
            ($this->duringCall)($shipment);
        }

        if (in_array($shipment->awb, $this->refuse, true) || $this->answer === 'refuse') {
            throw new RuntimeException('Paket sudah dijemput kurir.');
        }

        match ($this->answer) {
            'busy' => throw new ProviderBusy(new PsrRequest('PUT', 'https://parcelco.invalid/cancel')),
            'later' => null,
            default => $shipment->forceFill(['status' => 'cancelled'])->save(),
        };
    }
}
