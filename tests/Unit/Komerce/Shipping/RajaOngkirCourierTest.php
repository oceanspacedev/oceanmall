<?php

declare(strict_types=1);

namespace Tests\Unit\Komerce\Shipping;

use App\Integrations\Komerce\Shipping\RajaOngkirCourier;
use PHPUnit\Framework\TestCase;

final class RajaOngkirCourierTest extends TestCase
{
    public function test_delivery_name_maps_cost_codes_to_delivery_shipping_names(): void
    {
        $this->assertSame('JNE', RajaOngkirCourier::deliveryName('jne', 'Jalur Nugraha Ekakurir (JNE)'));
        $this->assertSame('JNT', RajaOngkirCourier::deliveryName('jnt', 'J&T Express'));
        $this->assertSame('JNT', RajaOngkirCourier::deliveryName('j&t', 'J&T Express'));
        $this->assertSame('SICEPAT', RajaOngkirCourier::deliveryName('sicepat', 'SiCepat Express'));
        $this->assertSame('IDEXPRESS', RajaOngkirCourier::deliveryName('ide', 'ID Express'));
        $this->assertSame('IDEXPRESS', RajaOngkirCourier::deliveryName('idexpress', 'ID Express'));
        $this->assertSame('SAP', RajaOngkirCourier::deliveryName('sap', 'Satria Antaran Prima'));
        $this->assertSame('SPX', RajaOngkirCourier::deliveryName('spx', 'Shopee Express'));
        $this->assertSame('LION', RajaOngkirCourier::deliveryName('lion', 'Lion Parcel'));
        $this->assertSame('NINJA', RajaOngkirCourier::deliveryName('ninja', 'Ninja Xpress'));
        $this->assertSame('GOSEND', RajaOngkirCourier::deliveryName('gosend', 'GoSend'));
    }

    public function test_delivery_service_maps_unambiguous_cost_names_to_delivery_codes(): void
    {
        $this->assertSame('SPXSTD', RajaOngkirCourier::deliveryService('SPX Standard'));
        $this->assertSame('SPXSTD', RajaOngkirCourier::deliveryService('spx:SPX Standard'));
        $this->assertSame('SPXSTD', RajaOngkirCourier::deliveryService('Standard', 'spx'));
        $this->assertSame('EZ', RajaOngkirCourier::deliveryService('jnt:EZ'));
        $this->assertSame('EZ', RajaOngkirCourier::deliveryService('REG', 'jnt'));
        $this->assertSame('UDRREG', RajaOngkirCourier::deliveryService('sap:UDRREG'));
        $this->assertSame('UDRREG', RajaOngkirCourier::deliveryService('REG', 'sap'));
        $this->assertSame('DRGREG', RajaOngkirCourier::deliveryService('Cargo', 'sap'));
        $this->assertSame('REGPACK', RajaOngkirCourier::deliveryService('REG', 'lion'));
        $this->assertSame('BIGPACK', RajaOngkirCourier::deliveryService('Cargo', 'lion'));
        $this->assertSame('STANDARD', RajaOngkirCourier::deliveryService('REG', 'ninja'));
        $this->assertSame('REG', RajaOngkirCourier::deliveryService('jne:REG'));
        $this->assertSame('JNEFLAT', RajaOngkirCourier::deliveryService('jne:JNEFlat'));
    }

    public function test_delivery_service_candidates_cover_real_cost_to_delivery_differences(): void
    {
        $this->assertSame(['SPXSTD'], RajaOngkirCourier::deliveryServiceCandidates('SPX Standard', 'SPX'));
        $this->assertSame(['SPXSTD'], RajaOngkirCourier::deliveryServiceCandidates('spx:SPX Standard'));
        $this->assertSame(['STD', 'IDFLAT', 'REG'], RajaOngkirCourier::deliveryServiceCandidates('STD', 'IDEXPRESS'));
        $this->assertSame(['STD', 'IDFLAT', 'REG'], RajaOngkirCourier::deliveryServiceCandidates('ide:STD'));
        $this->assertSame(['REG', 'REG23', 'REG19', 'JNEFLAT'], RajaOngkirCourier::deliveryServiceCandidates('REG', 'JNE'));
        $this->assertSame(['JTR', 'JTR23', 'JTR18'], RajaOngkirCourier::deliveryServiceCandidates('JTR', 'JNE'));
        $this->assertSame(['UDRREG'], RajaOngkirCourier::deliveryServiceCandidates('UDRREG', 'SAP'));
        $this->assertSame(['EZ'], RajaOngkirCourier::deliveryServiceCandidates('EZ', 'JNT'));
        $this->assertSame(['REGPACK', 'STANDARD'], RajaOngkirCourier::deliveryServiceCandidates('REGPACK', 'LION'));
        $this->assertSame(['GOKIL'], RajaOngkirCourier::deliveryServiceCandidates('GOKIL', 'SICEPAT'));
        $this->assertSame(['STANDARD'], RajaOngkirCourier::deliveryServiceCandidates('Standard', 'NINJA'));
    }

    public function test_delivery_rate_stamps_normalized_carrier_and_service_for_cost_quotes(): void
    {
        $rate = RajaOngkirCourier::deliveryRate([
            'carrier_code' => 'spx',
            'carrier_name' => 'Shopee Express',
            'service_name' => 'SPX Standard',
            'service_code' => 'spx:SPX Standard',
        ], 11000);

        $this->assertSame('SPX', $rate['shipping_name']);
        $this->assertSame('SPXSTD', $rate['service_name']);
        $this->assertSame(11000, $rate['shipping_cost']);

        $ideRate = RajaOngkirCourier::deliveryRate([
            'carrier_code' => 'ide',
            'carrier_name' => 'ID Express',
            'service_name' => 'STD',
        ], 10500);

        $this->assertSame('IDEXPRESS', $ideRate['shipping_name']);
        $this->assertSame('STD', $ideRate['service_name']);
    }

    public function test_delivery_rate_preserves_exact_mixed_case_service_names_for_official_delivery_quotes(): void
    {
        $jneFlat = RajaOngkirCourier::deliveryRate([
            'provider' => 'shipping_delivery',
            'carrier_code' => 'jne',
            'shipping_name' => 'JNE',
            'service_name' => 'JNEFlat',
            'service_code' => 'jne:JNEFlat',
        ], 10900);

        $this->assertSame('JNE', $jneFlat['shipping_name']);
        $this->assertSame('JNEFlat', $jneFlat['service_name']);

        $ninjaStandard = RajaOngkirCourier::deliveryRate([
            'provider' => 'shipping_delivery',
            'carrier_code' => 'ninja',
            'shipping_name' => 'NINJA',
            'service_name' => 'Standard',
        ], 8000);

        $this->assertSame('NINJA', $ninjaStandard['shipping_name']);
        $this->assertSame('Standard', $ninjaStandard['service_name']);

        $idTruck = RajaOngkirCourier::deliveryRate([
            'provider' => 'shipping_delivery',
            'carrier_code' => 'ide',
            'shipping_name' => 'IDEXPRESS',
            'service_name' => 'Idtruck',
        ], 35000);

        $this->assertSame('IDEXPRESS', $idTruck['shipping_name']);
        $this->assertSame('Idtruck', $idTruck['service_name']);
    }
}
