<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Checkout\FetchDeliveryRates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Zone;
use Shopper\Shipping\DataTransferObjects\Address;
use Shopper\Shipping\DataTransferObjects\Package;
use Shopper\Shipping\DataTransferObjects\ShippingRate;
use Shopper\Shipping\Drivers\Driver;
use Shopper\Shipping\Facades\Shipping;
use Tests\TestCase;

/**
 * A provider answer the cart cannot use (its rates are in another currency)
 * counts as no answer: the next driver of the chain is asked, and the store's
 * fallback zone options are offered, exactly as when the provider answered
 * nothing.
 *
 * Before, the provider was chosen before its rates were filtered by
 * currency: an answer only in another currency won, was then filtered out,
 * and checkout offered no courier although the fallback had one.
 */
final class RateCurrencyBeforeFallbackTest extends TestCase
{
    use RefreshDatabase;

    private ForeignCurrencyQuoteDriver $driver;

    private Country $country;

    private CarrierOption $option;

    protected function setUp(): void
    {
        parent::setUp();

        $this->driver = new ForeignCurrencyQuoteDriver;
        $driver = $this->driver;
        Shipping::extend('acme', static fn (): ForeignCurrencyQuoteDriver => $driver);
        config()->set('shopper.shipping.drivers.acme.enabled', true);
        config()->set('shopper.shipping.provider', 'acme');

        $currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $this->country = Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($this->country->id);

        $courier = Carrier::query()->create(['slug' => 'acme-reg', 'name' => 'Acme', 'driver' => 'acme', 'is_enabled' => true]);
        $zone->carriers()->attach($courier->id);
        $manual = Carrier::query()->create(['slug' => 'kurir-toko', 'name' => 'Kurir Toko', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($manual->id);
        $this->option = CarrierOption::query()->create(['carrier_id' => $manual->id, 'zone_id' => $zone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);
    }

    public function test_a_provider_answer_only_in_another_currency_leaves_the_fallback_option(): void
    {
        config()->set('shopper.shipping.fallback_to_zone_options', true);

        // The provider answered nothing: the fallback option.
        $this->driver->rates = [];
        $this->assertSame([$this->option->id], array_column($this->rates(), 'service_code'));

        // The provider answered in dollars only: still the fallback option.
        $this->driver->rates = [new ShippingRate(carrierCode: 'acme-reg', serviceName: 'Acme Reg', serviceCode: 'REG', amount: 500, currency: 'USD', estimatedDays: '3')];
        $this->assertSame([$this->option->id], array_column($this->rates(), 'service_code'));
    }

    public function test_a_provider_answer_in_the_cart_currency_wins(): void
    {
        config()->set('shopper.shipping.fallback_to_zone_options', true);
        $this->driver->rates = [
            new ShippingRate(carrierCode: 'acme-reg', serviceName: 'Acme Reg', serviceCode: 'REG', amount: 500, currency: 'USD', estimatedDays: '3'),
            new ShippingRate(carrierCode: 'acme-reg', serviceName: 'Acme Eko', serviceCode: 'EKO', amount: 18000, currency: 'IDR', estimatedDays: '4'),
        ];

        $this->assertSame(['EKO'], array_column($this->rates(), 'service_code'));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function rates(): array
    {
        return resolve(FetchDeliveryRates::class)->handle([
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'country_id' => $this->country->id,
        ], [new Package(10, 10, 10, 0.5)], itemValue: 100000, currency: 'IDR');
    }
}

final class ForeignCurrencyQuoteDriver extends Driver
{
    /** @var list<ShippingRate> */
    public array $rates = [];

    public function code(): string
    {
        return 'acme';
    }

    public function name(): string
    {
        return 'Acme';
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function calculateRates(Address $from, Address $to, array $packages): Collection
    {
        return collect($this->rates);
    }
}
