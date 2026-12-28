<?php

declare(strict_types=1);

namespace Tests\Feature\KiriminAja;

use App\Actions\Orders\CancelOrderWithProviders;
use App\Integrations\KiriminAja\Services\KiriminAjaTracker;
use App\Jobs\CancelShipmentBooking;
use App\Jobs\FulfillOrderShipment;
use App\Models\OrderNote;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Shipping\ShipmentMetadata;
use App\Shipping\ShippingCapabilities;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Tests\Support\FulfilmentSafetyFixtures;
use Tests\TestCase;

/**
 * Go-live QA "fulfilment-safety" (shared fixtures: Tests\Support\FulfilmentSafetyFixtures).
 *
 * A paid KiriminAja shipment is booked through the neutral job, never for a
 * cancelled order.
 */
final class KiriminAjaFulfilmentSafetyTest extends TestCase
{
    use FulfilmentSafetyFixtures;
    use InteractsWithKiriminAja;
    use RefreshDatabase;

    /** @var array{0: string|null, 1: int, 2?: bool, 3?: string} */
    private array $tracked = [null, 101];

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

    public function test_cancelled_paid_order_is_never_booked_with_kiriminaja(): void
    {
        $this->configureKiriminAja();
        $this->fakeKiriminAja();
        [$order, $shipment] = $this->paidShipment([], ['shipping_status' => ShippingStatus::Unfulfilled]);

        resolve(CancelOrderWithProviders::class)->handle($order);
        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);

        $this->artisan('shipping:fulfill-paid')->assertSuccessful();
        (new FulfillOrderShipment((int) $shipment->id))->handle(resolve(ShippingCapabilities::class));

        $this->assertSame(0, $this->sent('request_pickup'), 'A courier pickup must never be booked for a cancelled order.');
        $this->assertNull($shipment->refresh()->external_reference);
    }

    public function test_open_paid_kiriminaja_order_is_still_booked(): void
    {
        $this->configureKiriminAja();
        $this->fakeKiriminAja();
        [, $shipment] = $this->paidShipment([], ['shipping_status' => ShippingStatus::Unfulfilled]);

        $this->artisan('shipping:fulfill-paid')->assertSuccessful();

        $this->assertSame(1, $this->sent('request_pickup'));
        $this->assertNotNull($shipment->refresh()->external_reference);
    }

    /** KiriminAja books and calls the courier in one request, so its answer may come after the cancel. */
    public function test_a_booking_answered_after_the_order_was_cancelled_is_withdrawn(): void
    {
        [$order, $shipment, $product] = $this->cancelledWhileBooking('JNE0009');

        $this->assertSame(1, $this->sent('request_pickup'));
        $this->assertSame(1, $this->sent('cancel_shipment'));
        $this->assertStringContainsString('Stok paket resi JNE0009 sudah kembali, tetapi bookingnya masih ada di penyedia pengiriman.', $this->notes($order), 'KiriminAja voids within 48 hours.');

        $shipment->refresh()->forceFill(['status' => 'cancelled'])->save();
        $this->assertSame(5, $product->stockInventory($shipment->inventory_id), 'back once');
    }

    public function test_staff_read_that_a_courier_took_the_parcel_after_the_last_withdrawal(): void
    {
        [$order, $shipment] = $this->cancelledWhileBooking('JNE0009');
        $this->tracked = ['JNE0009', 106, false, '2026-11-19 18:34:00'];

        resolve(KiriminAjaTracker::class)->reconcile($shipment->fresh());

        $this->assertStringContainsString('Stok paket resi JNE0009 sudah kembali, tetapi kurir sudah membawa paketnya. Kurangi stok di ', $this->notes($order));
    }

    /** @param  array<string, mixed>|null  $answer  null for no answer */
    #[TestWith([null, 0, true], 'no answer')]
    #[TestWith([[], 502, true], 'a server error')]
    #[TestWith([['status' => false, 'text' => 'Saldo tidak cukup'], 200, false], 'a refusal')]
    public function test_a_parcel_kiriminaja_may_hold_is_remembered(?array $answer, int $status, bool $unanswered): void
    {
        $this->configureKiriminAja();
        [, $shipment] = $this->paidShipment([], ['shipping_status' => ShippingStatus::Unfulfilled]);
        Http::fake([
            self::BASE_URL.'/api/mitra/v6.1/request_pickup' => $answer === null
                ? Http::failedConnection('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received')
                : Http::response($answer, $status),
            self::BASE_URL.'/api/mitra/tracking' => Http::response(['status' => false, 'text' => 'Data tidak ditemukan'], 404),
        ]);
        $this->fakeKiriminAja();

        $this->runJobExpectingFailure($shipment);

        $this->assertSame($unanswered, ShipmentMetadata::bookingUnanswered($shipment->refresh()));
    }

    /** KiriminAja cancels by AWB only: without one, only staff can withdraw the pickup in its dashboard. */
    public function test_a_late_booking_the_app_cannot_withdraw_sends_staff_to_the_dashboard(): void
    {
        [$order, $shipment, $product] = $this->cancelledWhileBooking(null);

        $this->assertSame(0, $this->sent('cancel_shipment'));
        $this->assertStringContainsString('Stok paket resi '.$shipment->refresh()->external_reference.' sudah kembali, tetapi bookingnya masih ada di penyedia pengiriman. Pastikan di dasbor penyedia bahwa booking itu batal, dan jangan serahkan paketnya ke kurir.', $this->notes($order));
        $this->assertSame(5, $product->stockInventory($shipment->inventory_id));
    }

    // ---- Fixtures --------------------------------------------------------------

    /**
     * Staff cancel the paid order while KiriminAja answers the pickup request;
     * the queue withdraws the booking after it.
     *
     * @return array{0: Order, 1: OrderShipment, 2: Product}
     */
    private function cancelledWhileBooking(?string $awb): array
    {
        $this->configureKiriminAja();
        Queue::fake([CancelShipmentBooking::class]);
        $this->fakeKiriminAja($awb, static function () use (&$order): void {
            resolve(CancelOrderWithProviders::class)->handle($order->fresh());
        });
        [$order, $shipment] = $this->paidShipment([], ['shipping_status' => ShippingStatus::Unfulfilled]);
        $product = Product::query()->findOrFail($shipment->lines->sole()->purchasable_id);
        $product->mutateStock($shipment->inventory_id, 5);
        $product->decreaseStock($shipment->inventory_id, 2, 0, 'order_reserved', null, null, $order);

        (new FulfillOrderShipment((int) $shipment->id))->handle(resolve(ShippingCapabilities::class));
        $this->app->call([Queue::pushed(CancelShipmentBooking::class)->sole(), 'handle']);

        return [$order, $shipment, $product];
    }

    private function notes(Order $order): string
    {
        return OrderNote::query()->where('order_id', $order->id)->pluck('body')->join("\n");
    }

    private function fakeKiriminAja(?string $awb = null, ?Closure $duringPickup = null): void
    {
        Http::fake([
            self::BASE_URL.'/api/mitra/v2/schedules' => Http::response([
                'status' => true,
                'method' => 'schedules',
                'text' => 'Success',
                'schedules' => [
                    ['clock' => '2026-11-19 14:00:00', 'until' => '16:00', 'expired' => now()->addHours(4)->getTimestamp(), 'libur' => false],
                ],
            ]),
            self::BASE_URL.'/api/mitra/v6.1/request_pickup' => static function (Request $request) use ($awb, $duringPickup) {
                if ($duringPickup !== null) {
                    $duringPickup();
                }

                $orderId = (string) $request->data()['packages'][0]['order_id'];

                return Http::response([
                    'status' => true,
                    'text' => 'Request pickup berhasil',
                    'method' => 'request_pickup',
                    'payment_status' => 'paid',
                    'details' => [['order_id' => $orderId, 'kj_order_id' => $orderId, 'awb' => $awb, 'service' => 'JNE', 'service_type' => 'REG23']],
                    'pickup_number' => 'EPR-1',
                ]);
            },
            self::BASE_URL.'/api/mitra/v3/cancel_shipment*' => Http::response(['status' => true, 'method' => 'cancel_shipment', 'text' => 'ok', 'data' => ['success' => 'pending']]),
            self::BASE_URL.'/api/mitra/tracking' => fn (Request $request) => Http::response(
                self::trackingResponse((string) $request->data()['order_id'], ...$this->tracked),
            ),
        ]);
    }
}
