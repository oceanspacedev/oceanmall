<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Livewire\Shopper\Pages\Settings\General;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Setting;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class GeneralSettingsPrefixTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_keeps_the_cleaned_invoice_prefix_after_shopper_saves_the_form(): void
    {
        $this->configureShopperCpanel();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin = User::factory()->create(['email' => 'prefix-admin@example.com']);
        $admin->assignRole(config('shopper.admin.roles.admin'));
        $currency = Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah']);
        $country = Country::factory()->create(['name' => 'Indonesia', 'cca2' => 'ID']);

        Livewire::actingAs($admin)
            ->test(General::class)
            ->set('data.name', 'L3 Store')
            ->set('data.email', 'store@example.com')
            ->set('data.legal_name', 'L3 Legal')
            ->set('data.street_address', 'Jl. 1')
            ->set('data.city', 'Cirebon')
            ->set('data.postal_code', '45153')
            ->set('data.country_id', $country->id)
            ->set('data.currencies', [$currency->id])
            ->set('data.default_currency_id', $currency->id)
            ->set('data.is_pkp', true)
            ->set('data.invoice_prefix', 'qa*L3')
            ->call('store')
            ->assertHasNoErrors();

        $this->assertSame('QAL3', Setting::query()->where('key', 'invoice_prefix')->value('value'));
    }
}
