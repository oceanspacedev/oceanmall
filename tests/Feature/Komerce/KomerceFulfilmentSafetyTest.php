<?php

declare(strict_types=1);

namespace Tests\Feature\Komerce;

use App\Actions\Orders\CancelOrderWithProviders;
use App\Actions\Warehouse\OverrideAllocation;
use App\Integrations\Komerce\Actions\Shipping\ReconcileKomerceShipment;
use App\Integrations\Komerce\Jobs\CreateRajaOngkirDeliveryForShipment;
use App\Integrations\Komerce\Livewire\KomerceOrderShipping;
use App\Jobs\CancelShipmentBooking;
use App\Jobs\FulfillOrderShipment;
use App\Models\OrderNote;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\User;
use App\Shipping\InventoryOrigins;
use App\Shipping\ParcelHandover;
use App\Shipping\ShipmentFulfillment;
use App\Shipping\ShipmentMetadata;
use App\Shipping\ShipmentNotFulfillable;
use App\Shipping\ShippingCapabilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Shipping\Facades\Shipping;
use Tests\Support\FulfilmentSafetyFixtures;
use Tests\TestCase;

/**
 * Go-live QA "fulfilment-safety" (shared fixtures: Tests\Support\FulfilmentSafetyFixtures).
 *
 * Komerce Delivery has no provider-side idempotency: a Store Order / pickup
 * is never re-sent blindly, overlapping runs book a shipment once, and
 * closed or historic orders are never booked.
 */
final class KomerceFulfilmentSafetyTest extends TestCase
{
    use FulfilmentSafetyFixtures;
    use RefreshDatabase;

    private const DELIVERY = 'https://delivery.example.invalid';

    private int $storeCalls = 0;

    /** @var (callable(int): void)|null */
    private $duringStore = null;

    /** @var (callable(): void)|null */
    private $duringPickup = null;

    /** @var (callable(): void)|null */
    private $duringCancel = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->startFulfilmentSafety();
    }

    protected function tearDown(): void
    {
        $this->endFulfilmentSafety();

        parent::tearDown();
    }

    // ---- Komerce Store Order / pickup are never re-sent blindly --------------

    public function test_store_order_is_not_resent_by_the_http_client_after_a_read_timeout(): void
    {
        $this->configureKomerce();
        [, $shipment] = $this->komerceShipment();

        Http::fake([
            self::DELIVERY.'/order/api/v1/orders/store' => Http::sequence()
                ->pushFailedConnection('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received')
                ->push($this->storeOk('RO-2')),
            self::DELIVERY.'/order/api/v1/pickup/request' => Http::response($this->pickupOk('RO-2', 'AWB-2')),
            self::DELIVERY.'/order/api/v1/orders/print-label*' => Http::response($this->labelOk()),
        ]);

        $this->runJobExpectingFailure($shipment);

        $this->assertSame(1, $this->sent('/orders/store'), 'A store order that may exist at Komerce must not be POSTed again.');
        $shipment->refresh();
        $this->assertNull($shipment->awb);
        $this->assertNotNull(data_get($shipment->metadata, ShipmentMetadata::BOOKING_UNANSWERED_AT));
        $this->assertStringContainsString('dashboard Komerce', (string) ShipmentMetadata::fulfillmentError($shipment));

        // Neither the queued retry nor the 5-minute sweep re-POSTs it.
        $this->runJobExpectingFailure($shipment);
        $this->artisan('shipping:fulfill-paid')->assertSuccessful();

        $this->assertSame(1, $this->sent('/orders/store'));
        $this->assertNull($shipment->refresh()->awb);
    }

    public function test_store_order_server_error_is_held_for_reconciliation(): void
    {
        $this->configureKomerce();
        [, $shipment] = $this->komerceShipment();

        Http::fake([
            self::DELIVERY.'/order/api/v1/orders/store' => Http::sequence()
                ->push(['meta' => ['status' => 'error', 'code' => 502, 'message' => 'Bad Gateway']], 502)
                ->push($this->storeOk('RO-2')),
        ]);

        $this->runJobExpectingFailure($shipment);
        $this->runJobExpectingFailure($shipment);

        $this->assertSame(1, $this->sent('/orders/store'));
    }

    /** The connection broke while Komerce told the order number. */
    public function test_a_store_order_answer_cut_off_on_the_way_is_held_for_reconciliation(): void
    {
        $this->configureKomerce();
        [, $shipment] = $this->komerceShipment();
        Http::fake([
            self::DELIVERY.'/order/api/v1/orders/store' => Http::sequence()
                ->push('{"meta":{"status":"success","code":201},"data":{"order_no":"RO-1"', 200)
                ->push($this->storeOk('RO-2')),
        ]);

        $this->runJobExpectingFailure($shipment);
        $this->runJobExpectingFailure($shipment);

        $this->assertSame(1, $this->sent('/orders/store'));
        $this->assertTrue(ShipmentMetadata::bookingUnanswered($shipment->refresh()));
    }

    public function test_a_store_order_an_older_release_left_unanswered_stays_held(): void
    {
        $this->configureKomerce();
        $this->fakeKomerceDelivery();
        [, $shipment] = $this->komerceShipment();
        $shipment->forceFill(['metadata' => [...$shipment->metadata, 'komerce' => ['store_order_pending_at' => '2026-12-25T10:00:00+07:00']]])->save();

        $this->runJobExpectingFailure($shipment);

        $this->assertSame(0, $this->sent('/orders/store'));
        $this->assertTrue(ShipmentMetadata::bookingUnanswered($shipment->refresh()));
    }

    public function test_store_order_connect_failure_is_retried_because_it_was_never_sent(): void
    {
        $this->configureKomerce();
        [, $shipment] = $this->komerceShipment();

        Http::fake([
            self::DELIVERY.'/order/api/v1/orders/store' => Http::sequence()
                ->pushFailedConnection('cURL error 7: Failed to connect to delivery.example.invalid port 443: Connection refused')
                ->push($this->storeOk('RO-1')),
            self::DELIVERY.'/order/api/v1/pickup/request' => Http::response($this->pickupOk('RO-1', 'AWB-1')),
            self::DELIVERY.'/order/api/v1/orders/print-label*' => Http::response($this->labelOk()),
        ]);

        (new FulfillOrderShipment((int) $shipment->id))->handle(resolve(ShippingCapabilities::class));

        $this->assertSame(2, $this->sent('/orders/store'));
        $shipment->refresh();
        $this->assertSame('AWB-1', $shipment->awb);
        $this->assertNull(data_get($shipment->metadata, ShipmentMetadata::BOOKING_UNANSWERED_AT));
    }

    public function test_a_definite_store_order_rejection_can_be_retried(): void
    {
        $this->configureKomerce();
        [, $shipment] = $this->komerceShipment();

        Http::fake([
            self::DELIVERY.'/order/api/v1/orders/store' => Http::sequence()
                ->push(['meta' => ['status' => 'error', 'code' => 422, 'message' => 'Please fill correct payment method']], 422)
                ->push($this->storeOk('RO-1')),
            self::DELIVERY.'/order/api/v1/pickup/request' => Http::response($this->pickupOk('RO-1', 'AWB-1')),
            self::DELIVERY.'/order/api/v1/orders/print-label*' => Http::response($this->labelOk()),
        ]);

        $this->runJobExpectingFailure($shipment);
        $this->assertNull(data_get($shipment->refresh()->metadata, ShipmentMetadata::BOOKING_UNANSWERED_AT));

        (new FulfillOrderShipment((int) $shipment->id))->handle(resolve(ShippingCapabilities::class));

        $this->assertSame(2, $this->sent('/orders/store'));
        $this->assertSame('AWB-1', $shipment->refresh()->awb);
    }

    public function test_pickup_request_is_not_resent_by_the_http_client_after_a_read_timeout(): void
    {
        $this->configureKomerce();
        [, $shipment] = $this->komerceShipment();

        Http::fake([
            self::DELIVERY.'/order/api/v1/orders/store' => Http::response($this->storeOk('RO-1')),
            self::DELIVERY.'/order/api/v1/pickup/request' => Http::sequence()
                ->pushFailedConnection('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received')
                ->push($this->pickupOk('RO-1', 'AWB-1')),
            self::DELIVERY.'/order/api/v1/orders/print-label*' => Http::response($this->labelOk()),
        ]);

        $this->runJobExpectingFailure($shipment);

        $this->assertSame(1, $this->sent('/pickup/request'));
        $this->assertSame('RO-1', data_get($shipment->refresh()->metadata, 'komerce.order_no'));
    }

    public function test_delivery_reads_still_retry_on_any_connection_failure(): void
    {
        $this->configureKomerce();
        $shipment = $this->komerceShipment()[1];
        $shipment->forceFill(['metadata' => [...$shipment->metadata, 'komerce' => ['order_id' => '7', 'order_no' => 'RO-7']]])->save();

        Http::fake([
            self::DELIVERY.'/order/api/v1/orders/detail*' => Http::sequence()
                ->pushFailedConnection('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received')
                ->push(['meta' => ['status' => 'success'], 'data' => ['order_no' => 'RO-7', 'order_status' => 'Diajukan', 'awb' => null]]),
            self::DELIVERY.'/order/api/v1/pickup/request' => Http::response($this->pickupOk('RO-7', 'AWB-7')),
            self::DELIVERY.'/order/api/v1/orders/print-label*' => Http::response($this->labelOk()),
        ]);

        (new FulfillOrderShipment((int) $shipment->id))->handle(resolve(ShippingCapabilities::class));

        $this->assertSame(2, $this->sent('/orders/detail'));
        $this->assertSame('AWB-7', $shipment->refresh()->awb);
    }

    // ---- Overlapping runs book a shipment once -------------------------------

    public function test_overlapping_sweep_runs_store_one_komerce_order(): void
    {
        $this->configureKomerce();
        $this->fakeKomerceDelivery();
        [, $shipment] = $this->komerceShipment();

        $this->duringStore = function (int $n): void {
            if ($n === 1) {
                Artisan::call('shipping:fulfill-paid'); // a second, overlapping cron run
            }
        };

        $this->artisan('shipping:fulfill-paid')->assertSuccessful();

        $this->assertSame(1, $this->storeCalls);
        $this->assertSame(1, $this->sent('/pickup/request'));
        $this->assertSame('AWB-RO-1', $shipment->refresh()->awb);
    }

    public function test_queued_job_during_the_sweep_stores_one_komerce_order(): void
    {
        $this->configureKomerce();
        $this->fakeKomerceDelivery();
        [, $shipment] = $this->komerceShipment();

        $this->duringStore = function (int $n) use ($shipment): void {
            if ($n === 1) {
                (new FulfillOrderShipment((int) $shipment->id))->handle(resolve(ShippingCapabilities::class));
            }
        };

        $this->artisan('shipping:fulfill-paid')->assertSuccessful();

        $this->assertSame(1, $this->storeCalls);
        $this->assertSame('AWB-RO-1', $shipment->refresh()->awb);
    }

    public function test_cpanel_driver_call_during_the_job_stores_one_komerce_order(): void
    {
        $this->configureKomerce();
        $this->fakeKomerceDelivery();
        [, $shipment] = $this->komerceShipment();

        // The cpanel "Proses" button calls the driver directly, bypassing the
        // neutral gate: the Komerce service's own lock still holds.
        $this->duringStore = function (int $n) use ($shipment): void {
            if ($n === 1) {
                Shipping::driver('komerce')->fulfillShipment(OrderShipment::query()->findOrFail($shipment->id));
            }
        };

        (new FulfillOrderShipment((int) $shipment->id))->handle(resolve(ShippingCapabilities::class));

        $this->assertSame(1, $this->storeCalls);
        $this->assertSame('AWB-RO-1', $shipment->refresh()->awb);
    }

    public function test_a_shipment_locked_by_another_process_is_left_alone(): void
    {
        $this->configureKomerce();
        $this->fakeKomerceDelivery();
        [, $shipment] = $this->komerceShipment();

        $lock = Cache::lock(ShipmentFulfillment::lockKey((int) $shipment->id), 60);
        $this->assertTrue($lock->get());

        $this->artisan('shipping:fulfill-paid')->assertSuccessful();
        (new FulfillOrderShipment((int) $shipment->id))->handle(resolve(ShippingCapabilities::class));

        $this->assertSame(0, $this->storeCalls);
        $lock->release();

        $this->artisan('shipping:fulfill-paid')->assertSuccessful();
        $this->assertSame(1, $this->storeCalls);
    }

    // ---- Closed / historic orders are never booked ---------------------------

    /** A job an older release queued. */
    public function test_an_old_job_leaves_a_shipment_another_process_is_at(): void
    {
        $this->configureKomerce();
        $this->fakeKomerceDelivery();
        [, $shipment] = $this->komerceShipment();

        ShipmentFulfillment::whileIdle([(int) $shipment->id], static function () use ($shipment): bool {
            (new CreateRajaOngkirDeliveryForShipment((int) $shipment->id))->handle();

            return true;
        });

        $this->assertSame(0, $this->sent('/orders/store'));
        (new CreateRajaOngkirDeliveryForShipment((int) $shipment->id))->handle();
        $this->assertSame('AWB-RO-1', $shipment->refresh()->awb);
    }

    public function test_completed_delivered_historic_order_is_not_booked_by_the_sweep(): void
    {
        $this->configureKomerce();
        $this->fakeKomerceDelivery();
        $this->komerceShipment([
            'status' => OrderStatus::Completed,
            'shipping_status' => ShippingStatus::Delivered,
            'created_at' => now()->subDays(90),
        ]);

        $this->artisan('shipping:fulfill-paid')->assertSuccessful();

        $this->assertSame(0, $this->storeCalls, 'A completed / delivered order must not get a new courier pickup.');
    }

    public function test_completed_order_is_not_booked_by_a_queued_retry_or_the_cpanel(): void
    {
        $this->configureKomerce();
        $this->fakeKomerceDelivery();
        [, $shipment] = $this->komerceShipment(['status' => OrderStatus::Completed]);

        (new FulfillOrderShipment((int) $shipment->id))->handle(resolve(ShippingCapabilities::class));

        try {
            Shipping::driver('komerce')->fulfillShipment($shipment);
            $this->fail('A completed order must not be booked from the cpanel either.');
        } catch (ShipmentNotFulfillable) {
        }

        $this->assertSame(0, $this->storeCalls);
        $this->assertNull(ShipmentMetadata::fulfillmentError($shipment->refresh()));
    }

    public function test_sweep_leaves_orders_older_than_max_age_to_staff(): void
    {
        $this->configureKomerce();
        $this->fakeKomerceDelivery();
        [, $shipment] = $this->komerceShipment();
        $shipment->forceFill(['created_at' => now()->subDays(45)])->save();

        $this->artisan('shipping:fulfill-paid')->assertSuccessful();
        $this->assertSame(0, $this->storeCalls);

        $this->artisan('shipping:fulfill-paid', ['--max-age' => 0])->assertSuccessful();
        $this->assertSame(1, $this->storeCalls);
        $this->assertSame('AWB-RO-1', $shipment->refresh()->awb);
    }

    public function test_delivered_shipment_without_awb_is_not_booked_again(): void
    {
        $this->configureKomerce();
        $this->fakeKomerceDelivery();
        [, $shipment] = $this->komerceShipment();
        $shipment->forceFill(['status' => 'delivered'])->save();

        $this->artisan('shipping:fulfill-paid')->assertSuccessful();
        (new FulfillOrderShipment((int) $shipment->id))->handle(resolve(ShippingCapabilities::class));

        $this->assertSame(0, $this->storeCalls);
    }

    public function test_order_cancelled_during_the_store_order_round_trip_gets_no_pickup(): void
    {
        [$order, $shipment, $product] = $this->cancelledWhileBooking('duringStore');

        $this->assertSame(1, $this->storeCalls);
        $this->assertSame(0, $this->sent('/pickup/request'), 'The pickup is re-checked right before it is requested.');
        $this->assertSame(0, $this->sent('/orders/cancel'), 'A parcel is not withdrawn while it is being booked.');
        $this->assertSame(['pending', 'RO-1'], [$shipment->refresh()->status, $shipment->external_reference], 'Komerce holds it: it is open again.');

        $this->runQueuedCancels();

        $this->assertSame(1, $this->sent('/orders/cancel'));
        $this->assertSame('cancelled', $shipment->refresh()->status);
        $this->assertSame(5, $product->stockInventory($shipment->inventory_id), 'back once');
        $this->assertStringNotContainsString('dasbor', $this->notes($order));
    }

    public function test_order_cancelled_during_the_pickup_request_is_withdrawn_once(): void
    {
        [$order, $shipment, $product] = $this->cancelledWhileBooking('duringPickup');

        $this->assertSame(0, $this->sent('/orders/cancel'));
        $this->assertSame(['labeled', 'AWB-RO-1'], [$shipment->refresh()->status, $shipment->awb]);
        $this->assertSame(3, $product->stockInventory($shipment->inventory_id), 'Komerce still holds the parcel.');

        $this->runQueuedCancels();

        $this->assertSame(1, $this->sent('/orders/cancel'), 'Komerce refuses a second cancel of one delivery.');
        $this->assertSame('cancelled', $shipment->refresh()->status);
        $this->assertSame(5, $product->stockInventory($shipment->inventory_id), 'back once');
        $this->assertStringContainsString('kembali ke', $this->notes($order));
    }

    /** A booking job retried while Komerce answers the withdrawal starts no other one. */
    public function test_a_booking_retried_after_the_cancel_asks_for_no_second_withdrawal(): void
    {
        [, $shipment] = $this->cancelledWhileBooking('duringStore');

        $this->assertSame(ShipmentFulfillment::SKIPPED, $this->book($shipment));
        $this->duringCancel = function () use ($shipment): void {
            $this->duringCancel = null;
            $this->book($shipment);
            $this->app->call([Queue::pushed(CancelShipmentBooking::class)->last(), 'handle']);
        };
        $this->runQueuedCancels();

        $this->assertSame(1, $this->sent('/orders/cancel'));
    }

    public function test_staff_repeating_the_cancel_while_komerce_answers_send_no_second_request(): void
    {
        [$order] = $this->cancelledWhileBooking('duringStore');
        $this->duringCancel = function () use ($order): void {
            $this->duringCancel = null;
            resolve(CancelOrderWithProviders::class)->handle($order->fresh());
        };

        $this->runQueuedCancels();

        $this->assertSame(1, $this->sent('/orders/cancel'));
    }

    public function test_a_late_booking_whose_driver_is_switched_off_sends_staff_to_the_dashboard(): void
    {
        [$order, $shipment] = $this->cancelledWhileBooking('duringStore');
        config()->set('shopper.shipping.drivers.komerce.enabled', false);

        $this->runQueuedCancels();

        $this->assertSame(0, $this->sent('/orders/cancel'));
        $this->assertSame('pending', $shipment->refresh()->status);
        $this->assertStringContainsString('Stok paket resi RO-1 sudah kembali, tetapi bookingnya masih ada di penyedia pengiriman.', $this->notes($order));
    }

    /** Komerce's own cancel (its webhook or dashboard) while it still answers the pickup request. */
    public function test_a_pickup_answer_does_not_reopen_a_delivery_komerce_cancelled_meanwhile(): void
    {
        $this->configureKomerce();
        $this->fakeKomerceDelivery();
        [, $shipment] = $this->komerceShipment();
        $this->duringPickup = static fn (): bool => OrderShipment::query()->findOrFail($shipment->id)->forceFill(['status' => 'cancelled'])->save();

        $this->assertSame(ShipmentFulfillment::SKIPPED, $this->book($shipment));

        $this->assertSame('cancelled', $shipment->refresh()->status);
        $this->assertNull(ShipmentMetadata::fulfillmentError($shipment));
    }

    /**
     * What Komerce answered to the pickup request is older than what a
     * tracking sync stored while it answered.
     *
     * @param  array<string, mixed>  $parcel
     */
    #[DataProvider('olderPickupAnswers')]
    public function test_a_late_pickup_answer_takes_nothing_back(array $parcel, string $answeredAwb): void
    {
        $this->configureKomerce();
        [, $shipment] = $this->komerceShipment();
        OrderShipment::query()->whereKey($shipment->id)->update($parcel);
        $scans = [['description' => 'Dikirim ke Jakarta', 'datetime' => '2026-12-26 10:00:00', 'location' => 'Cirebon']];
        Http::fake(function (Request $request) use ($shipment, $answeredAwb, $scans) {
            if (str_contains($request->url(), '/orders/store')) {
                return Http::response($this->storeOk('RO-1'));
            }

            if (! str_contains($request->url(), '/pickup/request')) {
                return Http::response(['meta' => ['status' => 'success'], 'data' => ['order_no' => 'RO-1', 'order_status' => 'Diajukan', 'awb' => null]]);
            }

            $synced = OrderShipment::query()->findOrFail($shipment->id);
            $synced->forceFill(['status' => 'in_transit', 'awb' => 'AWB-LIVE', 'tracking_number' => 'AWB-LIVE', 'metadata' => [...$synced->metadata, 'tracking_history' => $scans]])->save();

            return Http::response($this->pickupOk('RO-1', $answeredAwb));
        });

        $this->assertSame(ShipmentFulfillment::BOOKED, $this->book($shipment));

        $this->assertSame(['in_transit', 'AWB-LIVE', 'AWB-LIVE', 'RO-1'], array_values($shipment->refresh()->only(['status', 'awb', 'tracking_number', 'external_reference'])));
        $this->assertSameJson($scans, $shipment->metadata['tracking_history']);
        $this->assertNotNull(data_get($shipment->metadata, 'komerce.pickup_response'), 'What the answer adds is stored.');
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function olderPickupAnswers(): array
    {
        return [
            'without an AWB' => [[], ''],
            'without an AWB, for a parcel read as ready with empty AWB fields' => [['status' => 'ready', 'awb' => '', 'tracking_number' => ''], ''],
            'with the AWB the sync stored' => [[], 'AWB-LIVE'],
            'with an AWB the courier replaced since' => [[], 'AWB-OLD'],
        ];
    }

    /** The pickup named none, so Komerce is asked for it after a sync stored one. */
    public function test_a_resi_asked_for_after_the_pickup_replaces_the_one_stored_before_it(): void
    {
        $this->configureKomerce();
        [, $shipment] = $this->komerceShipment();
        Http::fake(function (Request $request) use ($shipment) {
            if (str_contains($request->url(), '/orders/store')) {
                return Http::response($this->storeOk('RO-1'));
            }

            if (! str_contains($request->url(), '/pickup/request')) {
                return Http::response(['meta' => ['status' => 'success'], 'data' => ['order_no' => 'RO-1', 'order_status' => 'Diajukan', 'awb' => 'AWB-NEW']]);
            }

            OrderShipment::query()->findOrFail($shipment->id)->forceFill(['awb' => 'AWB-OLD', 'tracking_number' => 'AWB-OLD'])->save();

            return Http::response($this->pickupOk('RO-1', ''));
        });

        $this->assertSame(ShipmentFulfillment::BOOKED, $this->book($shipment));

        $this->assertSame(['labeled', 'AWB-NEW', 'AWB-NEW'], array_values($shipment->refresh()->only(['status', 'awb', 'tracking_number'])));
    }

    /** A sync read the parcel before its pickup was answered, and asked Komerce after it. */
    public function test_a_resi_the_courier_replaced_replaces_the_one_of_the_pickup(): void
    {
        $this->configureKomerce();
        $this->fakeKomerceDelivery();
        [, $shipment] = $this->komerceShipment();
        $read = null;
        $this->duringPickup = static function () use ($shipment, &$read): void {
            $read = $shipment->fresh();
        };
        $this->book($shipment);
        $this->assertSame('AWB-RO-1', $shipment->refresh()->awb);
        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['meta' => ['status' => 'success'], 'data' => ['order_no' => 'RO-1', 'order_status' => 'Dikirim', 'awb' => 'AWB-LIVE']])]);

        resolve(ReconcileKomerceShipment::class)->handle($read);

        $this->assertSame(['in_transit', 'AWB-LIVE', 'AWB-LIVE'], array_values($shipment->refresh()->only(['status', 'awb', 'tracking_number'])));
    }

    /** Komerce was asked for the parcel's detail before the cancel and answered after it. */
    public function test_a_detail_answered_after_the_withdrawal_does_not_bring_the_parcel_back(): void
    {
        $this->configureKomerce();
        [$order, $shipment] = $this->komerceShipment();
        $shipment->forceFill(['status' => 'labeled', 'awb' => 'AWB-RO-1', 'tracking_number' => 'AWB-RO-1', 'metadata' => [...$shipment->metadata, 'komerce' => ['order_id' => 1, 'order_no' => 'RO-1']]])->save();
        Http::fake(function (Request $request) use ($order) {
            if (str_contains($request->url(), '/orders/cancel')) {
                return Http::response(['meta' => ['code' => 200, 'status' => 'success'], 'data' => null]);
            }

            if (str_contains($request->url(), '/orders/detail')) {
                resolve(CancelOrderWithProviders::class)->handle($order->fresh());
            }

            return Http::response(['meta' => ['status' => 'success'], 'data' => ['order_no' => 'RO-1', 'order_status' => 'Dikirim', 'awb' => 'AWB-RO-1']]);
        });

        resolve(ReconcileKomerceShipment::class)->handle($shipment);
        resolve(CancelOrderWithProviders::class)->handle($order->fresh());

        $this->assertSame('cancelled', $shipment->refresh()->status);
        $this->assertTrue(ParcelHandover::withdrawnBeforePickup($shipment));
        $this->assertSame(1, $this->sent('/orders/cancel'));
        $this->assertSame(ShippingStatus::Unfulfilled, $order->refresh()->shipping_status);
    }

    public function test_the_buyer_of_an_order_cancelled_during_the_booking_reads_nothing_about_a_resi(): void
    {
        $this->configureKomerce();
        $this->fakeKomerceDelivery();
        Queue::fake([CancelShipmentBooking::class]);
        $buyer = User::factory()->create();
        [$order, $shipment] = $this->komerceShipment(['customer_id' => $buyer->id]);
        $this->duringPickup = static fn (): Order => resolve(CancelOrderWithProviders::class)->handle($order->fresh());

        $this->book($shipment);
        $this->runQueuedCancels();

        $this->assertSame(['cancelled'], $buyer->notifications->pluck('data.type')->all());
    }

    /** The move would delete the parcel Komerce is about to answer a booking for. */
    public function test_staff_cannot_move_a_parcel_while_it_is_being_booked(): void
    {
        $this->configureKomerce();
        $this->fakeKomerceDelivery();
        [$order, $shipment] = $this->komerceShipment();
        $line = $shipment->lines->sole();
        $other = Inventory::factory()->create();
        Product::query()->findOrFail($line->purchasable_id)->mutateStock($other->id, 5);
        $refused = null;
        $this->duringStore = function () use ($order, $shipment, $line, $other, &$refused): void {
            try {
                resolve(OverrideAllocation::class)->handle($order, [['shipment_line_id' => $line->id, 'qty' => $line->qty, 'from_inventory_id' => $shipment->inventory_id, 'to_inventory_id' => $other->id]]);
            } catch (ValidationException $e) {
                $refused = $e->errors();
            }
        };

        $this->book($shipment);

        $this->assertSame(['shipment' => ['Paket pesanan ini sedang didaftarkan ke layanan pengiriman. Coba lagi sebentar lagi.']], $refused);
        $this->assertSame('RO-1', $shipment->refresh()->external_reference);
        $this->assertSame((int) $line->qty, (int) $shipment->lines()->sole()->qty);
    }

    public function test_staff_read_that_a_parcel_cancelled_meanwhile_was_not_booked(): void
    {
        $this->configureKomerce();
        $this->fakeKomerceDelivery();
        Queue::fake([CancelShipmentBooking::class]);
        [$order] = $this->komerceShipment();
        $this->duringStore = static fn (): Order => resolve(CancelOrderWithProviders::class)->handle($order->fresh());
        Gate::before(static fn (): bool => true);

        Livewire::actingAs(User::factory()->create())
            ->test(KomerceOrderShipping::class, ['order' => $order])
            ->call('processDeliveryOrder')
            ->assertSet('successMessage', null)
            ->assertSet('overrideError', 'Gagal menjadwalkan jemput di Komerce: Pesanan sudah dibatalkan, selesai, atau diarsipkan; pengiriman tidak dipesan ke kurir.');
    }

    public function test_store_order_on_a_real_refused_connection_is_retried_and_not_held(): void
    {
        $this->configureKomerce();
        // Port 1 on loopback refuses the TCP connect: the request never leaves.
        config()->set('komerce.rajaongkir.delivery_base_url', 'http://127.0.0.1:1');
        config()->set('komerce.timeout', 2);
        Http::allowStrayRequests();
        [, $shipment] = $this->komerceShipment();

        $failedAttempts = 0;
        EventFacade::listen(ConnectionFailed::class, static function () use (&$failedAttempts): void {
            $failedAttempts++;
        });

        $this->runJobExpectingFailure($shipment);

        $this->assertGreaterThan(1, $failedAttempts, 'A Store Order that never left the server is retried by the client.');
        $shipment->refresh();
        $this->assertNull(data_get($shipment->metadata, ShipmentMetadata::BOOKING_UNANSWERED_AT), 'A refused connection must not hold the shipment for reconciliation.');
        $this->assertStringNotContainsString('dashboard Komerce', (string) ShipmentMetadata::fulfillmentError($shipment));
    }

    // ---- Fixtures --------------------------------------------------------------

    private function configureKomerce(): void
    {
        config()->set('komerce.shipping_delivery_api_key', 'test-komerce-key');
        config()->set('komerce.rajaongkir.delivery_base_url', self::DELIVERY);
        config()->set('komerce.pickup_time', '10:00:00');
        config()->set('komerce.pickup_vehicle', 'Motor');
        config()->set('shopper.shipping.drivers.komerce.enabled', true);
    }

    private function fakeKomerceDelivery(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/order/api/v1/orders/store')) {
                $n = ++$this->storeCalls;

                if ($this->duringStore !== null) {
                    ($this->duringStore)($n);
                }

                return Http::response($this->storeOk('RO-'.$n));
            }

            if (str_contains($url, '/order/api/v1/pickup/request')) {
                $orderNo = (string) data_get($request->data(), 'orders.0.order_no');

                if ($this->duringPickup !== null) {
                    ($this->duringPickup)();
                }

                return Http::response($this->pickupOk($orderNo, 'AWB-'.$orderNo));
            }

            if (str_contains($url, '/order/api/v1/orders/print-label')) {
                return Http::response($this->labelOk());
            }

            if (str_contains($url, '/order/api/v1/orders/cancel')) {
                if ($this->duringCancel !== null) {
                    ($this->duringCancel)();
                }

                return Http::response(['meta' => ['code' => 200, 'status' => 'success', 'message' => 'Success cancel order'], 'data' => null]);
            }

            return Http::response(['meta' => ['code' => 404, 'status' => 'error', 'message' => 'unexpected '.$url]], 404);
        });
    }

    /**
     * Staff cancel the paid order while Komerce answers one of the two booking
     * requests, and the booking runs on.
     *
     * @return array{0: Order, 1: OrderShipment, 2: Product}
     */
    private function cancelledWhileBooking(string $moment): array
    {
        $this->configureKomerce();
        $this->fakeKomerceDelivery();
        Queue::fake([CancelShipmentBooking::class]);
        [$order, $shipment] = $this->komerceShipment();
        $product = Product::query()->findOrFail($shipment->lines->sole()->purchasable_id);
        $product->mutateStock($shipment->inventory_id, 5);
        $product->decreaseStock($shipment->inventory_id, 2, 0, 'order_reserved', null, null, $order);
        $this->{$moment} = static fn (): Order => resolve(CancelOrderWithProviders::class)->handle($order->fresh());

        $this->book($shipment);

        return [$order, $shipment, $product];
    }

    private function book(OrderShipment $shipment): string
    {
        return (new FulfillOrderShipment((int) $shipment->id))->handle(resolve(ShippingCapabilities::class));
    }

    /** Every withdrawal queued so far, and those queued while they run. */
    private function runQueuedCancels(): void
    {
        for ($i = 0; $i < Queue::pushed(CancelShipmentBooking::class)->count(); $i++) {
            $this->app->call([Queue::pushed(CancelShipmentBooking::class)->values()[$i], 'handle']);
        }

        $this->assertGreaterThan(0, $i);
    }

    private function notes(Order $order): string
    {
        return OrderNote::query()->where('order_id', $order->id)->pluck('body')->join("\n");
    }

    /**
     * A paid, open order with one Komerce Delivery shipment (the shape of
     * tests/Feature/Komerce/ShippingDeliveryTest).
     *
     * @param  array<string, mixed>  $orderOverrides
     * @return array{0: Order, 1: OrderShipment}
     */
    private function komerceShipment(array $orderOverrides = []): array
    {
        [$order, $shipment] = $this->paidOrderShipment(
            [
                'driver' => 'komerce',
                'carrier_code' => 'jne',
                'carrier_name' => 'JNE',
                'service_code' => 'REG',
                'service_name' => 'Reguler',
                'cost' => 18000,
                'metadata' => ['rate' => [
                    'provider' => 'shipping_delivery', 'shipping_name' => 'JNE', 'service_name' => 'REG23',
                    'shipping_cost' => 18000, 'shipping_cashback' => 4500, 'service_fee' => 0, 'additional_cost' => 0,
                    'grandtotal' => 118000, 'cod_value' => 0, 'insurance_value' => 0,
                ]],
            ],
            [
                'status' => OrderStatus::Processing,
                'shipping_status' => ShippingStatus::Unfulfilled,
                'metadata' => json_encode([
                    'komerce' => ['payment_type' => 'bank_transfer'],
                    'shipping_address' => ['country_id' => 1, 'rajaongkir_destination_id' => '152'],
                ], JSON_THROW_ON_ERROR),
                ...$orderOverrides,
            ],
        );

        $order->shippingAddress?->forceFill(['phone' => '081234567890'])->save();
        resolve(InventoryOrigins::class)->put((int) $shipment->inventory_id, 'rajaongkir', '501', 'Cirebon');

        return [$order->refresh(), $shipment->refresh()];
    }

    /**
     * @return array<string, mixed>
     */
    private function storeOk(string $orderNo): array
    {
        return ['meta' => ['message' => 'Success Create New Order', 'code' => 201, 'status' => 'success'], 'data' => ['order_id' => 1, 'order_no' => $orderNo]];
    }

    /**
     * @return array<string, mixed>
     */
    private function pickupOk(string $orderNo, string $awb): array
    {
        return ['meta' => ['message' => 'Success Request Pickup', 'code' => 201, 'status' => 'success'], 'data' => [['status' => 'success', 'order_no' => $orderNo, 'awb' => $awb]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function labelOk(): array
    {
        return ['meta' => ['code' => 200, 'status' => 'success'], 'data' => ['path' => self::DELIVERY.'/label.pdf']];
    }
}
