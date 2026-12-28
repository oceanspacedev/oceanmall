<?php

declare(strict_types=1);

namespace Tests\Feature\Komerce\Cpanel;

use App\Livewire\Shopper\InventoryForm;
use App\Models\User;
use App\Shipping\InventoryOrigins;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Inventory;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class InventoryRajaOngkirOriginTest extends TestCase
{
    use RefreshDatabase;

    public function test_shopper_location_form_exposes_and_saves_rajaongkir_origin_id(): void
    {
        $admin = $this->admin();
        $inventory = $this->inventory();

        Livewire::actingAs($admin)
            ->test(InventoryForm::class, ['inventory' => $inventory])
            ->set('data.priority', 0)
            ->set('data.shipping_origins.rajaongkir', '17248')
            ->call('store')
            ->assertHasNoErrors();

        $this->assertSame('17248', resolve(InventoryOrigins::class)->get($inventory, 'rajaongkir'));
        $this->assertDatabaseHas('inventory_shipping_origins', [
            'inventory_id' => $inventory->id,
            'driver' => 'rajaongkir',
            'external_id' => '17248',
        ]);
    }

    public function test_location_form_loads_and_clears_the_stored_origin(): void
    {
        $admin = $this->admin();
        $inventory = $this->inventory();
        resolve(InventoryOrigins::class)->put($inventory, 'rajaongkir', '501');

        Livewire::actingAs($admin)
            ->test(InventoryForm::class, ['inventory' => $inventory])
            ->assertSet('data.shipping_origins.rajaongkir', '501')
            ->set('data.priority', 0)
            ->set('data.shipping_origins.rajaongkir', null)
            ->call('store')
            ->assertHasNoErrors();

        $this->assertNull(resolve(InventoryOrigins::class)->get($inventory, 'rajaongkir'));
    }

    /**
     * Komerce Delivery quotes nothing for a warehouse without a pin point, and
     * this form is the only place staff can set one.
     */
    public function test_location_form_saves_and_reloads_the_warehouse_pin_point(): void
    {
        $admin = $this->admin();
        $inventory = $this->inventory();

        Livewire::actingAs($admin)
            ->test(InventoryForm::class, ['inventory' => $inventory])
            ->set('data.priority', 0)
            ->set('data.latitude', '-6.737246')
            ->set('data.longitude', '108.550659')
            ->call('store')
            ->assertHasNoErrors();

        // The columns keep five decimals (about a metre): MySQL and PostgreSQL round to them,
        // SQLite stores what it was given.
        $stored = $inventory->fresh();
        $this->assertEqualsWithDelta(-6.737246, (float) $stored->latitude, 0.00001);
        $this->assertEqualsWithDelta(108.550659, (float) $stored->longitude, 0.00001);

        Livewire::actingAs($admin)
            ->test(InventoryForm::class, ['inventory' => $stored])
            ->assertSet('data.latitude', static fn (mixed $value): bool => abs((float) $value + 6.737246) < 0.00001)
            ->assertSet('data.longitude', static fn (mixed $value): bool => abs((float) $value - 108.550659) < 0.00001);
    }

    /**
     * Google Maps copies a point as "latitude, longitude". Pasted into one
     * field it fills both, as soon as the field is left.
     */
    public function test_a_point_pasted_from_a_map_fills_both_fields_and_is_saved(): void
    {
        $admin = $this->admin();
        $inventory = $this->inventory();

        Livewire::actingAs($admin)
            ->test(InventoryForm::class, ['inventory' => $inventory])
            ->set('data.priority', 0)
            ->set('data.latitude', '-6.711405223025708, 108.544611732397')
            ->assertSet('data.latitude', '-6.711405223025708')
            ->assertSet('data.longitude', '108.544611732397')
            ->call('store')
            ->assertHasNoErrors();

        $stored = $inventory->fresh();
        $this->assertEqualsWithDelta(-6.71141, (float) $stored->latitude, 0.00001);
        $this->assertEqualsWithDelta(108.54461, (float) $stored->longitude, 0.00001);
    }

    public function test_decimal_commas_are_saved_as_the_numbers_they_mean(): void
    {
        $admin = $this->admin();
        $inventory = $this->inventory();

        Livewire::actingAs($admin)
            ->test(InventoryForm::class, ['inventory' => $inventory])
            ->set('data.priority', 0)
            ->set('data.latitude', '-6,7114')
            ->set('data.longitude', ' 108,5446 ')
            ->call('store')
            ->assertHasNoErrors();

        $stored = $inventory->fresh();
        $this->assertEqualsWithDelta(-6.7114, (float) $stored->latitude, 0.00001);
        $this->assertEqualsWithDelta(108.5446, (float) $stored->longitude, 0.00001);
    }

    /**
     * A number field gave the server an empty value for such text, and the
     * form saved an empty pin point and said "saved". The text now arrives as
     * typed and is refused where it was typed.
     *
     * @param  array{string, string}  $typed
     */
    #[DataProvider('unreadablePinPoints')]
    public function test_text_that_is_no_pin_point_is_refused_and_the_stored_one_stays(array $typed, string $field, string $message): void
    {
        $admin = $this->admin();
        $inventory = $this->inventory();
        $inventory->update(['latitude' => -6.71141, 'longitude' => 108.54461]);

        Livewire::actingAs($admin)
            ->test(InventoryForm::class, ['inventory' => $inventory])
            ->set('data.priority', 0)
            ->set('data.latitude', $typed[0])
            ->set('data.longitude', $typed[1])
            ->call('store')
            ->assertHasErrors('data.'.$field)
            ->assertSee(__('shopper::pages/settings/global.location.'.$message))
            ->assertNoRedirect();

        $stored = $inventory->fresh();
        $this->assertEqualsWithDelta(-6.71141, (float) $stored->latitude, 0.00001);
        $this->assertEqualsWithDelta(108.54461, (float) $stored->longitude, 0.00001);
    }

    /**
     * @return array<string, array{array{string, string}, string, string}>
     */
    public static function unreadablePinPoints(): array
    {
        return [
            'degrees, minutes and seconds' => [['6°42\'41.1"S', '108.54461'], 'latitude', 'latitude_invalid'],
            'an address' => [['-6.71141', 'Jl. Tuparev No. 109F'], 'longitude', 'longitude_invalid'],
            'the two swapped' => [['108.54461', '-6.71141'], 'latitude', 'latitude_invalid'],
            'a longitude off the map' => [['-6.71141', '1085.4461'], 'longitude', 'longitude_invalid'],
            'the latitude alone' => [['-6.71141', ''], 'longitude', 'pin_point_incomplete'],
            'the longitude alone' => [['', '108.54461'], 'latitude', 'pin_point_incomplete'],
        ];
    }

    public function test_both_fields_left_empty_clear_the_pin_point(): void
    {
        $admin = $this->admin();
        $inventory = $this->inventory();
        $inventory->update(['latitude' => -6.71141, 'longitude' => 108.54461]);

        Livewire::actingAs($admin)
            ->test(InventoryForm::class, ['inventory' => $inventory])
            ->set('data.priority', 0)
            ->set('data.latitude', '')
            ->set('data.longitude', '')
            ->call('store')
            ->assertHasNoErrors();

        $stored = $inventory->fresh();
        $this->assertNull($stored->latitude);
        $this->assertNull($stored->longitude);
    }

    /**
     * Shopper's button carried wire:click="store" next to the form's
     * wire:submit: every save ran twice, and a form the browser refused to
     * submit was saved all the same.
     */
    public function test_the_form_saves_through_its_submit_only_and_takes_the_pin_point_as_text(): void
    {
        $html = Livewire::actingAs($this->admin())
            ->test(InventoryForm::class, ['inventory' => $this->inventory()])
            ->assertSeeHtml('wire:submit="store"')
            ->assertDontSeeHtml('wire:click="store"')
            ->html();

        foreach (['latitude', 'longitude'] as $field) {
            $this->assertSame(1, preg_match('/<input\b[^>]*\bid="form\.'.$field.'"[^>]*>/', $html, $input), $field);
            $this->assertStringContainsString('type="text"', $input[0]);
            $this->assertStringContainsString('inputmode="decimal"', $input[0]);
        }
    }

    public function test_location_form_exposes_and_saves_komerce_origin_id_in_delivery_only_mode(): void
    {
        config()->set('komerce.shipping_cost_api_key', '');
        config()->set('komerce.shipping_delivery_api_key', 'test-delivery-key');
        config()->set('komerce.rajaongkir.delivery_base_url', 'https://delivery.example.invalid');
        Http::fake(['*' => Http::response(['data' => []])]);

        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        Role::query()->firstOrCreate([
            'name' => config('shopper.admin.roles.admin'),
            'guard_name' => 'web',
        ]);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        $inventory = $this->inventory();

        Livewire::actingAs($admin)
            ->test(InventoryForm::class, ['inventory' => $inventory])
            ->set('data.priority', 0)
            ->set('data.shipping_origins.komerce', '18456')
            ->call('store')
            ->assertHasNoErrors();

        $this->assertSame('18456', resolve(InventoryOrigins::class)->get($inventory, 'komerce'));
        $this->assertDatabaseHas('inventory_shipping_origins', [
            'inventory_id' => $inventory->id,
            'driver' => 'komerce',
            'external_id' => '18456',
        ]);
    }

    private function admin(): User
    {
        // Origin IDs are offered for configured drivers that quote from provider areas.
        config()->set('komerce.shipping_cost_api_key', 'test-cost-key');
        // Address auto-resolution must not reach the real API (a 401 there
        // would mark the product as not on the plan).
        Http::fake(['*' => Http::response(['data' => []])]);

        $this->configureShopperCpanel();

        $admin = User::factory()->create();
        Role::query()->firstOrCreate([
            'name' => config('shopper.admin.roles.admin'),
            'guard_name' => 'web',
        ]);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }

    private function inventory(): Inventory
    {
        $country = Country::factory()->create(['cca2' => 'ID']);

        return Inventory::factory()->create([
            'country_id' => $country->id,
            'name' => 'Gudang Jakarta',
            // Fixed: Faker's en_US phoneNumber() sometimes yields formats like
            // "+1 (480) 844-2504" that Filament's tel() regex rejects, which made
            // this test fail at random.
            'phone_number' => '081234567890',
        ]);
    }
}
