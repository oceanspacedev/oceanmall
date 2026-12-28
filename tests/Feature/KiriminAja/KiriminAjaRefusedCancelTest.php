<?php

declare(strict_types=1);

namespace Tests\Feature\KiriminAja;

use App\Jobs\CancelShipmentBooking;
use App\Listeners\CancelShipmentsOnOrderCancelled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Shopper\Core\Events\Orders\OrderCancelled;
use Tests\TestCase;

/**
 * An order cancelled while KiriminAja is too slow to be asked still has its
 * pickup withdrawn, by the queue.
 */
final class KiriminAjaRefusedCancelTest extends TestCase
{
    use InteractsWithKiriminAja;
    use RefreshDatabase;

    public function test_the_queue_withdraws_a_booking_the_page_could_not(): void
    {
        $this->configureKiriminAja();
        config()->set('provider-gate.max_waiting', 1);
        Queue::fake();
        $asked = 0;
        Http::fake([self::BASE_URL.'/api/mitra/v3/cancel_shipment*' => static function () use (&$asked) {
            $asked++;

            return Http::response(['status' => true, 'method' => 'cancel_shipment', 'text' => 'ok', 'data' => ['success' => 'pending']]);
        }]);
        [$order, $shipment] = $this->paidShipment(['external_reference' => 'OM1-TEST', 'awb' => 'JNE0001']);
        $othersWait = Cache::lock('provider-gate:kiriminaja:1', 60);
        $othersWait->get();

        Route::get('_cancel', static function () use ($order): string {
            resolve(CancelShipmentsOnOrderCancelled::class)->handle(new OrderCancelled($order));

            return 'cancelled';
        })->name('cancel');
        $this->withoutExceptionHandling()->get('_cancel')->assertOk();

        $this->assertSame(0, $asked);
        $job = Queue::pushed(CancelShipmentBooking::class)->sole();
        $this->assertSame((int) $shipment->id, $job->orderShipmentId);

        // A queue worker serves no route, so the share that is still full does not stop it.
        $this->app->instance('request', Request::create(config()->string('app.url')));
        $this->app->call([$job, 'handle']);

        $this->assertSame(1, $asked);
        $this->assertNotNull(data_get($shipment->refresh()->metadata, 'kiriminaja.cancel_requested_at'));
    }
}
