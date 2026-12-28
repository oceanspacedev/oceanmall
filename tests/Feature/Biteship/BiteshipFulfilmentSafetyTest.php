<?php

declare(strict_types=1);

namespace Tests\Feature\Biteship;

use App\Actions\Orders\CancelOrderWithProviders;
use App\Integrations\Biteship\Actions\ReconcileBiteshipShipment;
use App\Integrations\Biteship\Exceptions\BiteshipApiException;
use App\Jobs\CancelShipmentBooking;
use App\Jobs\FulfillOrderShipment;
use App\Models\OrderNote;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Shipping\InventoryOrigins;
use App\Shipping\ShipmentMetadata;
use App\Shipping\ShipmentNotFulfillable;
use App\Shipping\ShippingCapabilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Shopper\Shipping\Facades\Shipping;
use Tests\Support\FulfilmentSafetyFixtures;
use Tests\TestCase;

/**
 * Go-live QA "fulfilment-safety" (shared fixtures: Tests\Support\FulfilmentSafetyFixtures).
 *
 * A paid Biteship shipment is booked through the neutral job, never for a
 * cancelled order.
 */
final class BiteshipFulfilmentSafetyTest extends TestCase
{
    use FulfilmentSafetyFixtures;
    use RefreshDatabase;

    private const BITESHIP = 'https://api.biteship.com';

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

    public function test_cancelled_paid_order_is_never_booked_with_biteship(): void
    {
        $this->configureBiteship();
        [$order, $shipment] = $this->biteshipShipment();
        Http::fake([self::BITESHIP.'/v1/orders' => Http::response($this->biteshipOrder())]);

        resolve(CancelOrderWithProviders::class)->handle($order);
        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);

        $this->artisan('shipping:fulfill-paid')->assertSuccessful();
        (new FulfillOrderShipment((int) $shipment->id))->handle(resolve(ShippingCapabilities::class));

        try {
            Shipping::driver('biteship')->fulfillShipment($shipment);
            $this->fail('A cancelled order must not be booked from a direct driver call either.');
        } catch (ShipmentNotFulfillable) {
        }

        $this->assertSame(0, $this->sent(self::BITESHIP.'/v1/orders'), 'A cancelled order must never book a Biteship pickup.');
        $this->assertNull($shipment->refresh()->awb);
    }

    public function test_open_paid_biteship_order_is_still_booked(): void
    {
        $this->configureBiteship();
        [, $shipment] = $this->biteshipShipment();
        Http::fake([self::BITESHIP.'/v1/orders' => Http::response($this->biteshipOrder())]);

        $this->artisan('shipping:fulfill-paid')->assertSuccessful();

        $this->assertSame(1, $this->sent(self::BITESHIP.'/v1/orders'));
        $this->assertSame('JNE-WB-001', $shipment->refresh()->awb);
    }

    /** Its stock went back when the cancel found the parcel unbooked; then the courier came for it. */
    #[TestWith([true], 'Biteship withdraws it')]
    #[TestWith([false], 'Biteship refuses')]
    public function test_staff_read_that_a_courier_took_a_parcel_whose_stock_is_back(bool $withdraws): void
    {
        [$order, $shipment, $product] = $this->cancelledWhileBooking('confirmed', $withdraws);
        resolve(ReconcileBiteshipShipment::class)->apply($shipment->fresh(), [...$this->biteshipOrder(), 'status' => 'picked']);

        $this->runQueuedCancel();

        $this->assertSame($withdraws ? 'cancelled' : 'picked_up', $shipment->refresh()->status);
        $this->assertSame(5, $product->stockInventory($shipment->inventory_id));
        $this->assertStringContainsString('Stok paket resi JNE-WB-001 sudah kembali, tetapi kurir sudah membawa paketnya. Kurangi stok di ', $this->notes($order));
    }

    /** Biteship refused the cancel for good; the courier's scan comes when nothing is queued any more. */
    public function test_staff_read_that_a_courier_took_the_parcel_after_the_last_withdrawal(): void
    {
        [$order, $shipment] = $this->cancelledWhileBooking('confirmed', false);
        $this->runQueuedCancel();
        $this->assertStringNotContainsString('Kurangi stok', $this->notes($order));

        resolve(ReconcileBiteshipShipment::class)->apply($shipment->fresh(), [...$this->biteshipOrder(), 'status' => 'picked']);

        $this->assertStringContainsString('Stok paket resi JNE-WB-001 sudah kembali, tetapi kurir sudah membawa paketnya. Kurangi stok di ', $this->notes($order));
    }

    /** The parcel was registered by an earlier attempt; its courier has it by the time it is found. */
    public function test_a_parcel_found_at_biteship_after_the_cancel_stands_where_biteship_says(): void
    {
        $this->configureBiteship();
        Queue::fake([CancelShipmentBooking::class]);
        [$order, $shipment] = $this->biteshipShipment();
        Http::fake(function (Request $request) use ($order) {
            if (str_ends_with($request->url(), '/v1/orders')) {
                return Http::response(['success' => false, 'error' => 'Reference id already used', 'code' => BiteshipApiException::REFERENCE_ID_USED, 'details' => ['order_id' => 'BS-ORDER-1']], 400);
            }

            resolve(CancelOrderWithProviders::class)->handle($order->fresh());

            return Http::response([...$this->biteshipOrder(), 'status' => 'picked']);
        });

        (new FulfillOrderShipment((int) $shipment->id))->handle(resolve(ShippingCapabilities::class));

        $this->assertSame(['picked_up', 'BS-ORDER-1'], [$shipment->refresh()->status, $shipment->external_reference]);
        $this->assertStringContainsString('kurir sudah membawa paketnya. Kurangi stok di ', $this->notes($order));
    }

    /** @param  list<int>  $answers  what Biteship answers to each attempt: 0 for no answer, 409 for a used reference */
    #[TestWith([[0], true], 'no answer')]
    #[TestWith([[502], true], 'a server error')]
    #[TestWith([[400], false], 'a refusal')]
    #[TestWith([[0, 400], true], 'a refusal after no answer')]
    #[TestWith([[409], true], 'a used reference, whose order cannot be read')]
    public function test_a_parcel_biteship_may_hold_is_remembered(array $answers, bool $unanswered): void
    {
        $this->configureBiteship();
        [, $shipment] = $this->biteshipShipment();
        Http::fake([self::BITESHIP.'/v1/orders/BS-ORDER-1' => Http::response(['success' => false], 502)]);
        $sequence = Http::fakeSequence(self::BITESHIP.'/v1/orders');
        foreach ($answers as $status) {
            match ($status) {
                0 => $sequence->pushFailedConnection('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received'),
                409 => $sequence->push(['success' => false, 'code' => BiteshipApiException::REFERENCE_ID_USED, 'details' => ['order_id' => 'BS-ORDER-1']], 400),
                default => $sequence->push(['success' => false, 'error' => 'refused'], $status),
            };
        }

        foreach ($answers as $ignored) {
            $this->runJobExpectingFailure($shipment);
        }

        $this->assertSame($unanswered, ShipmentMetadata::bookingUnanswered($shipment->refresh()));
    }

    public function test_a_booking_biteship_answers_as_cancelled_leaves_the_parcel_closed(): void
    {
        [$order, $shipment, $product] = $this->cancelledWhileBooking('cancelled', false);

        $this->runQueuedCancel();

        $this->assertSame(['cancelled', 'BS-ORDER-1'], [$shipment->refresh()->status, $shipment->external_reference]);
        $this->assertSame(5, $product->stockInventory($shipment->inventory_id));
        $this->assertStringNotContainsString('Stok paket', $this->notes($order));
    }

    /**
     * Staff cancel the paid order while Biteship registers its parcel.
     *
     * @return array{0: Order, 1: OrderShipment, 2: Product}
     */
    private function cancelledWhileBooking(string $answered, bool $withdraws): array
    {
        $this->configureBiteship();
        Queue::fake([CancelShipmentBooking::class]);
        [$order, $shipment] = $this->biteshipShipment();
        $product = Product::query()->findOrFail($shipment->lines->sole()->purchasable_id);
        $product->mutateStock($shipment->inventory_id, 5);
        $product->decreaseStock($shipment->inventory_id, 2, 0, 'order_reserved', null, null, $order);
        Http::fake(function (Request $request) use ($order, $answered, $withdraws) {
            if (str_ends_with($request->url(), '/v1/orders')) {
                resolve(CancelOrderWithProviders::class)->handle($order->fresh());

                return Http::response([...$this->biteshipOrder(), 'status' => $answered]);
            }

            return $withdraws
                ? Http::response(['success' => true, 'status' => 'cancelled'])
                : Http::response(['success' => false, 'error' => 'cannot cancel'], 400);
        });

        (new FulfillOrderShipment((int) $shipment->id))->handle(resolve(ShippingCapabilities::class));

        return [$order, $shipment, $product];
    }

    private function runQueuedCancel(): void
    {
        try {
            $this->app->call([Queue::pushed(CancelShipmentBooking::class)->sole(), 'handle']);
        } catch (BiteshipApiException) {
            // Refused: the queue tries it again.
        }
    }

    private function notes(Order $order): string
    {
        return OrderNote::query()->where('order_id', $order->id)->pluck('body')->join("\n");
    }

    // ---- Fixtures --------------------------------------------------------------

    private function configureBiteship(): void
    {
        config()->set('biteship.api_key', 'biteship_test.eyJhbGciOiJIUzI1NiJ9.test');
        config()->set('biteship.base_url', self::BITESHIP);
        config()->set('biteship.webhook_secret', 'whsec-test-secret');
        config()->set('biteship.allow_test_key_in_production', false);
        config()->set('biteship.allow_live_key_outside_production', false);
        config()->set('biteship.delivery_type', 'now');
        config()->set('shopper.shipping.drivers.biteship.enabled', true);
    }

    /**
     * @return array{0: Order, 1: OrderShipment}
     */
    private function biteshipShipment(): array
    {
        [$order, $shipment] = $this->paidOrderShipment(
            [
                'driver' => 'biteship',
                'service_code' => 'jne:reg',
                'service_name' => 'Reguler',
                'cost' => 18000,
                'metadata' => ['rate' => [
                    'service_code' => 'jne:reg', 'carrier_code' => 'jne', 'courier_company' => 'jne',
                    'courier_type' => 'reg', 'provider' => 'biteship', 'amount' => 18000,
                ]],
            ],
            [
                'shipping_status' => ShippingStatus::Unfulfilled,
                'metadata' => json_encode(['shipping_address' => [
                    'country_id' => 1,
                    'destination_id' => 'IDNP6IDNC147IDND830IDZ10110',
                    'destination_driver' => 'biteship',
                    'destination_label' => 'Gambir, Jakarta Pusat',
                ]], JSON_THROW_ON_ERROR),
            ],
        );

        $order->shippingAddress?->forceFill(['phone' => '081234567890'])->save();
        resolve(InventoryOrigins::class)->put((int) $shipment->inventory_id, 'biteship', 'IDNP9IDNC74IDND6IDZ45111', 'Kejaksan, Cirebon');

        return [$order->refresh(), $shipment->refresh()];
    }

    /**
     * @return array<string, mixed>
     */
    private function biteshipOrder(): array
    {
        return [
            'success' => true,
            'object' => 'order',
            'id' => 'BS-ORDER-1',
            'status' => 'confirmed',
            'price' => 18000,
            'courier' => [
                'tracking_id' => 'BS-TRACK-1',
                'waybill_id' => 'JNE-WB-001',
                'company' => 'jne',
                'type' => 'reg',
                'link' => 'https://track.example.invalid/JNE-WB-001',
            ],
        ];
    }
}
