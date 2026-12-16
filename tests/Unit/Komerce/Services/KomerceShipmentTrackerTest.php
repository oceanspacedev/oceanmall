<?php

declare(strict_types=1);

namespace Tests\Unit\Komerce\Services;

use App\Integrations\Komerce\Services\KomerceShipmentTracker;
use App\Models\OrderShipment;
use PHPUnit\Framework\TestCase;

final class KomerceShipmentTrackerTest extends TestCase
{
    public function test_delivery_courier_prefers_official_delivery_shipping_name_from_metadata(): void
    {
        $shipment = new OrderShipment;
        $shipment->carrier_code = 'jnt';
        $shipment->carrier_name = 'J&T Express';
        $shipment->metadata = [
            'rate' => ['shipping_name' => 'JNT'],
        ];

        $this->assertSame('JNT', KomerceShipmentTracker::deliveryCourier($shipment));
    }

    public function test_delivery_courier_normalizes_display_carrier_names_to_delivery_codes(): void
    {
        $cases = [
            ['jnt', 'J&T Express', 'JNT'],
            ['ide', 'IDExpress', 'IDEXPRESS'],
            ['lion', 'Lion Parcel', 'LION'],
            ['sap', 'SAP Express', 'SAP'],
            ['spx', 'Shopee Express', 'SPX'],
            ['jne', 'Jalur Nugraha Ekakurir (JNE)', 'JNE'],
            ['ninja', 'Ninja Xpress', 'NINJA'],
            ['sicepat', 'SiCepat Express', 'SICEPAT'],
            [null, 'JNE', 'JNE'],
        ];

        foreach ($cases as [$code, $name, $expected]) {
            $shipment = new OrderShipment;
            $shipment->carrier_code = $code;
            $shipment->carrier_name = $name;
            $shipment->metadata = [];

            $this->assertSame($expected, KomerceShipmentTracker::deliveryCourier($shipment));
        }
    }

    public function test_delivery_courier_normalizes_legacy_rate_shipping_name_and_prefers_komerce_detail(): void
    {
        $legacyShipment = new OrderShipment;
        $legacyShipment->carrier_code = 'ide';
        $legacyShipment->carrier_name = 'ID Express';
        $legacyShipment->metadata = [
            'rate' => ['shipping_name' => 'IDE'],
        ];

        $this->assertSame('IDEXPRESS', KomerceShipmentTracker::deliveryCourier($legacyShipment));

        $reconciledShipment = new OrderShipment;
        $reconciledShipment->carrier_code = 'ide';
        $reconciledShipment->metadata = [
            'rate' => ['shipping_name' => 'IDE'],
            'komerce' => ['detail' => ['shipping' => 'IDEXPRESS']],
        ];

        $this->assertSame('IDEXPRESS', KomerceShipmentTracker::deliveryCourier($reconciledShipment));
    }
}
