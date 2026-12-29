<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Actions\GetCountriesByZone;
use App\Livewire\Shopper\SlideOvers\ZoneForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * Which countries the shop sells to is cached for two hours
 * (GetCountriesByZone). A zone staff create, switch on or off or delete is
 * sold to, or not, at once: checkout said "Wilayah pengiriman belum
 * tersedia" for a zone made a minute before.
 */
final class ZoneCountriesCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_zone_staff_create_in_the_panel_is_sold_to_at_once(): void
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        $admin->assignRole(config('shopper.admin.roles.admin'));
        $rupiah = $this->sellInRupiah();
        Setting::query()->updateOrCreate(['key' => 'currencies'], ['value' => [$rupiah->id]]);
        Cache::flush();
        $indonesia = Country::factory()->create(['cca2' => 'ID']);
        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $payment = PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true]);

        $this->assertSame([], $this->countriesSoldTo(), 'No zone yet.');
        // A shop page reads between the zone's save and the countries Shopper syncs after it.
        Zone::saved(fn () => $this->countriesSoldTo());

        Livewire::actingAs($admin)
            ->test(ZoneForm::class)
            ->set('data.name', 'Indonesia')
            ->set('data.code', 'ID')
            ->set('data.countries', [$indonesia->id])
            ->set('data.currency_id', $rupiah->id)
            ->set('data.is_enabled', true)
            ->set('data.carriers', [$carrier->id])
            ->set('data.payments', [$payment->id])
            ->call('store')
            ->assertHasNoErrors();

        $this->assertSame(['ID'], $this->countriesSoldTo());
    }

    public function test_a_zone_switched_off_or_deleted_from_a_panel_in_english_is_not_sold_to_at_once(): void
    {
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $this->sellInRupiah()->id]);
        $zone->countries()->attach(Country::factory()->create(['cca2' => 'ID'])->id);
        $this->assertSame(['ID'], $this->countriesSoldTo());

        // Shopper's panel runs in the language staff picked; the shop in Indonesian.
        $this->inPanelLanguage(fn () => $zone->update(['is_enabled' => false]));
        $this->assertSame([], $this->countriesSoldTo());

        $this->inPanelLanguage(fn () => $zone->update(['is_enabled' => true]));
        $this->assertSame(['ID'], $this->countriesSoldTo());

        $this->inPanelLanguage(fn () => $zone->delete());
        $this->assertSame([], $this->countriesSoldTo());
    }

    /**
     * @return list<string>
     */
    private function countriesSoldTo(): array
    {
        return resolve(GetCountriesByZone::class)->handle()->pluck('countryCode')->all();
    }

    private function inPanelLanguage(callable $write): void
    {
        $shop = app()->getLocale();
        app()->setLocale('en');
        $write();
        app()->setLocale($shop);
    }
}
