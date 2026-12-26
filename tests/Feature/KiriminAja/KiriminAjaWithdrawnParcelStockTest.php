<?php

declare(strict_types=1);

namespace Tests\Feature\KiriminAja;

use App\Actions\Orders\CancelOrderWithProviders;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * KiriminAja answers a cancellation with "pending" and confirms it by callback:
 * the units go back to the warehouse at the confirmation, never at the request.
 */
final class KiriminAjaWithdrawnParcelStockTest extends TestCase
{
    use InteractsWithKiriminAja;
    use RefreshDatabase;

    public function test_a_cancellation_confirmed_by_its_callback_puts_the_units_back(): void
    {
        $this->configureKiriminAja();
        $asked = 0;
        Http::fake([
            self::BASE_URL.'/api/mitra/v3/cancel_shipment*' => static function () use (&$asked) {
                $asked++;

                return Http::response(['status' => true, 'method' => 'cancel_shipment', 'text' => 'ok', 'data' => ['success' => 'pending']]);
            },
            self::BASE_URL.'/api/mitra/tracking' => Http::response(self::trackingResponse('OM1-TEST', 'JNE0001', 300)),
        ]);
        [$order, $shipment] = $this->paidShipment(['external_reference' => 'OM1-TEST', 'awb' => 'JNE0001', 'status' => 'labeled']);
        $product = Product::query()->findOrFail($shipment->lines->sole()->purchasable_id);
        $product->mutateStock($shipment->inventory_id, 5);
        $product->decreaseStock($shipment->inventory_id, 2, 0, 'order_reserved', null, null, $order);

        resolve(CancelOrderWithProviders::class)->handle($order);
        $this->assertSame(1, $asked);
        $this->assertSame(3, $product->stockInventory($shipment->inventory_id), 'KiriminAja has only been asked.');

        $this->withToken(self::API_KEY)->postJson('/webhooks/kiriminaja', [
            'method' => 'canceled_packages',
            'data' => [['order_id' => 'OM1-TEST', 'awb' => 'JNE0001', 'date' => '2026-12-26T06:02:03.000000Z']],
        ])->assertOk();

        $this->assertSame('cancelled', $shipment->refresh()->status);
        $this->assertSame(5, $product->stockInventory($shipment->inventory_id));
    }
}
