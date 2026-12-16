<?php

declare(strict_types=1);

namespace Tests\Unit\Komerce\Shipping;

use App\Integrations\Komerce\Shipping\RajaOngkirDriver;
use App\Integrations\Komerce\Support\KomerceCapabilities;
use App\Integrations\Komerce\Support\KomerceTrackingContext;
use App\Shipping\ShippingQuoteContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Shopper\Core\Models\Inventory;
use Shopper\Shipping\DataTransferObjects\Address;
use Shopper\Shipping\DataTransferObjects\Package;
use Shopper\Shipping\DataTransferObjects\ShippingRate;
use Shopper\Shipping\Exceptions\ShippingException;
use Shopper\Shipping\Facades\Shipping;
use Tests\TestCase;

final class RajaOngkirDriverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('komerce.shipping_cost_api_key', 'test-cost-key');
        config()->set('komerce.rajaongkir.cost_base_url', 'https://shipping.example.invalid');
        config()->set('komerce.couriers', ['jne', 'jnt']);
    }

    public function test_shopper_registers_configured_rajaongkir_driver(): void
    {
        $this->assertContains('rajaongkir', Shipping::availableDrivers());
        $this->assertTrue(Shipping::isConfigured('rajaongkir'));

        $driver = Shipping::driver('rajaongkir');

        $this->assertInstanceOf(RajaOngkirDriver::class, $driver);
        $this->assertTrue($driver->supportsRealTimeRates());
        $this->assertFalse($driver->supportsLabels());
        $this->assertTrue($driver->supportsTracking());
    }

    public function test_calculate_rates_posts_official_cost_payload_and_maps_flat_v2_rows(): void
    {
        Http::fake([
            'https://shipping.example.invalid/api/v1/calculate/domestic-cost' => Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [
                    [
                        'name' => 'Jalur Nugraha Ekakurir (JNE)',
                        'code' => 'jne',
                        'service' => 'REG',
                        'description' => 'Layanan Reguler',
                        'cost' => 18000,
                        'etd' => '2-3',
                    ],
                    [
                        'name' => 'J&T Express',
                        'code' => 'jnt',
                        'service' => 'EZ',
                        'cost' => 16000,
                        'etd' => '3',
                    ],
                ],
            ]),
        ]);

        $context = resolve(ShippingQuoteContext::class);
        $context->begin(
            ['destination_id' => '114', 'destination_driver' => 'rajaongkir'],
            Inventory::factory()->create(['rajaongkir_origin_id' => '501']),
        );
        $context->forCouriers(['jne', 'jnt']);

        $rates = Shipping::driver('rajaongkir')->calculateRates(
            $this->address(),
            $this->address(),
            [new Package(length: 10, width: 10, height: 10, weight: 0.15)],
        );

        $this->assertCount(2, $rates);
        $this->assertInstanceOf(ShippingRate::class, $rates->first());
        $this->assertSame('jne:REG', $rates[0]->serviceCode);
        $this->assertSame('REG', $rates[0]->serviceName);
        $this->assertSame(18000, $rates[0]->amount);
        $this->assertSame('IDR', $rates[0]->currency);
        $this->assertSame('jne', $rates[0]->carrierCode);
        $this->assertSame('2-3', $rates[0]->estimatedDays);
        $this->assertSame('jnt:EZ', $rates[1]->serviceCode);

        Http::assertSent(function (ClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://shipping.example.invalid/api/v1/calculate/domestic-cost'
                && $request->hasHeader('key', 'test-cost-key')
                && (string) $request['origin'] === '501'
                && (string) $request['destination'] === '114'
                && (int) $request['weight'] === 150
                && $request['courier'] === 'jne:jnt';
        });
    }

    public function test_calculate_rates_without_quote_context_returns_empty_collection(): void
    {
        // Called directly with no warehouse origin: the derived context
        // (ShippingQuoteContext::beginFromAddress) does not even search the
        // destination. With an origin it quotes, see DirectRateCallTest.
        Http::fake();

        $rates = Shipping::driver('rajaongkir')->calculateRates(
            $this->address(),
            $this->address(),
            [new Package(length: 10, width: 10, height: 10, weight: 1)],
        );

        $this->assertTrue($rates->isEmpty());
        Http::assertNothingSent();
    }

    public function test_track_posts_official_cost_waybill_query(): void
    {
        Http::fake([
            'https://shipping.example.invalid/api/v1/track/waybill*' => Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [
                    'delivered' => true,
                    'summary' => ['waybill_number' => 'JNE123', 'courier_code' => 'jne'],
                    'delivery_status' => ['status' => 'DELIVERED'],
                    'manifest' => [
                        [
                            'manifest_code' => '200',
                            'manifest_description' => 'Package delivered to recipient',
                            'manifest_date' => '2026-08-03',
                            'manifest_time' => '14:30',
                            'city_name' => 'Jakarta',
                        ],
                    ],
                ],
            ]),
        ]);

        resolve(KomerceTrackingContext::class)->setCourier('jne');

        $info = Shipping::driver('rajaongkir')->track('JNE123');

        $this->assertSame('JNE123', $info->trackingNumber);
        $this->assertSame('delivered', $info->status);
        $this->assertNotEmpty($info->events);

        Http::assertSent(function (ClientRequest $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $request->method() === 'POST'
                && str_starts_with($request->url(), 'https://shipping.example.invalid/api/v1/track/waybill')
                && $request->hasHeader('key', 'test-cost-key')
                && ($query['awb'] ?? null) === 'JNE123'
                && ($query['courier'] ?? null) === 'jne';
        });
    }

    private function address(): Address
    {
        return new Address(
            firstName: 'Budi',
            lastName: 'Santoso',
            street: 'Jl. Merdeka 1',
            city: 'Jakarta',
            postalCode: '10110',
            state: 'DKI Jakarta',
            country: 'ID',
        );
    }

    public function test_search_destinations_serves_warm_cache_and_throws_on_cold_miss_when_quota_exhausted(): void
    {
        Http::fake([
            'https://shipping.example.invalid/api/v1/destination/domestic-destination*' => Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [['id' => 17547, 'label' => 'MELAWAI, KEBAYORAN BARU', 'zip_code' => '12160']],
            ]),
        ]);

        $driver = Shipping::driver('rajaongkir');
        $warm = $driver->searchDestinations('Melawai', 10);
        $this->assertSame('17547', $warm[0]['id']);
        Http::assertSentCount(1);

        resolve(KomerceCapabilities::class)->observe('shipping_cost', 429, json_encode(['meta' => ['message' => 'Daily limit']]));

        // Warm cache still works without sending HTTP.
        $cached = $driver->searchDestinations('Melawai', 10);
        $this->assertSame($warm, $cached);
        Http::assertSentCount(1);

        // Cold cache miss throws ShippingException without sending HTTP.
        try {
            $driver->searchDestinations('Kemang', 10);
            $this->fail('Expected ShippingException when Cost quota exhausted on cache miss.');
        } catch (ShippingException $e) {
            $this->assertStringContainsString('quota', strtolower($e->getMessage()));
        }

        Http::assertSentCount(1);
    }

    public function test_track_skips_http_when_shipping_cost_quota_is_exhausted(): void
    {
        resolve(KomerceCapabilities::class)->observe('shipping_cost', 429, json_encode(['meta' => ['message' => 'Daily limit']]));
        resolve(KomerceTrackingContext::class)->setCourier('jne');
        Http::fake();

        try {
            Shipping::driver('rajaongkir')->track('JNE123');
            $this->fail('Expected ShippingException when Cost quota exhausted on track.');
        } catch (ShippingException $e) {
            $this->assertStringContainsString('quota', strtolower($e->getMessage()));
        }

        Http::assertNothingSent();
    }

    public function test_http_200_error_envelope_is_not_cached_in_12h_rate_cache(): void
    {
        Http::fake([
            'https://shipping.example.invalid/api/v1/calculate/domestic-cost' => Http::sequence()
                ->push(['meta' => ['code' => 500, 'status' => 'error', 'message' => 'Upstream hiccup'], 'data' => []], 200)
                ->push([
                    'meta' => ['code' => 200, 'status' => 'success'],
                    'data' => [['name' => 'JNE', 'code' => 'jne', 'service' => 'REG', 'cost' => 18000, 'etd' => '2-3']],
                ], 200),
        ]);

        $context = resolve(ShippingQuoteContext::class);
        $context->begin(
            ['destination_id' => '114', 'destination_driver' => 'rajaongkir'],
            Inventory::factory()->create(['rajaongkir_origin_id' => '501']),
        );
        $context->forCouriers(['jne']);

        try {
            Shipping::driver('rajaongkir')->calculateRates(
                $this->address(),
                $this->address(),
                [new Package(length: 10, width: 10, height: 10, weight: 1)],
            );
            $this->fail('Expected ShippingException on HTTP 200 error envelope.');
        } catch (ShippingException) {
        }

        // Follow-up request must not hit a poisoned cache; it retries and succeeds.
        $rates = Shipping::driver('rajaongkir')->calculateRates(
            $this->address(),
            $this->address(),
            [new Package(length: 10, width: 10, height: 10, weight: 1)],
        );

        $this->assertCount(1, $rates);
        $this->assertSame(18000, $rates[0]->amount);
        Http::assertSentCount(2);
    }

    public function test_search_destinations_does_not_cache_http_200_quota_or_error_envelope(): void
    {
        Http::fake([
            'https://shipping.example.invalid/api/v1/destination/domestic-destination*' => Http::sequence()
                ->push(['meta' => ['code' => 429, 'status' => 'error', 'message' => 'Daily limit exceeded'], 'data' => []], 200)
                ->push([
                    'meta' => ['code' => 200, 'status' => 'success'],
                    'data' => [['id' => 17601, 'label' => 'GAMBIR, JAKARTA PUSAT', 'zip_code' => '10110']],
                ], 200),
        ]);

        $driver = Shipping::driver('rajaongkir');

        try {
            $driver->searchDestinations('Gambir', 10);
            $this->fail('Expected ShippingException on HTTP 200 quota envelope.');
        } catch (ShippingException $e) {
            $this->assertStringContainsString('quota', strtolower($e->getMessage()));
        }

        $this->assertTrue(resolve(KomerceCapabilities::class)->quotaExhausted('shipping_cost'));
        $this->assertNull(Cache::get('rajaongkir:destinations:v1:'.sha1('gambir|10')));

        // Once quota resets, searchDestinations does not hit a poisoned empty cache.
        resolve(KomerceCapabilities::class)->forget();
        $rows = $driver->searchDestinations('Gambir', 10);
        $this->assertCount(1, $rows);
        $this->assertSame('17601', $rows[0]['id']);
        Http::assertSentCount(2);
    }

    public function test_track_throws_and_records_quota_on_http_200_error_envelope(): void
    {
        Http::fake([
            'https://shipping.example.invalid/api/v1/track/waybill*' => Http::response([
                'meta' => ['code' => 429, 'status' => 'error', 'message' => 'Daily limit exceeded'],
                'data' => null,
            ], 200),
        ]);

        resolve(KomerceTrackingContext::class)->setCourier('jne');

        try {
            Shipping::driver('rajaongkir')->track('JNE123');
            $this->fail('Expected ShippingException on HTTP 200 quota envelope.');
        } catch (ShippingException $e) {
            $this->assertStringContainsString('quota', strtolower($e->getMessage()));
        }

        $this->assertTrue(resolve(KomerceCapabilities::class)->quotaExhausted('shipping_cost'));
    }
}
