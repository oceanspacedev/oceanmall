<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Livewire\Shopper\Pages\Settings\General;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use RuntimeException;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Setting;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class GeneralSettingsPrefixTest extends TestCase
{
    use RefreshDatabase;

    private function settingsWithPrefix(string $prefix): Testable
    {
        $this->configureShopperCpanel();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin = User::factory()->create(['email' => 'prefix-admin@example.com']);
        $admin->assignRole(config('shopper.admin.roles.admin'));
        $currency = Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah']);
        $country = Country::factory()->create(['name' => 'Indonesia', 'cca2' => 'ID']);

        return Livewire::actingAs($admin)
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
            ->set('data.invoice_prefix', $prefix);
    }

    public function test_store_keeps_the_cleaned_invoice_prefix_after_shopper_saves_the_form(): void
    {
        $this->settingsWithPrefix('qa*L3')
            ->call('store')
            ->assertHasNoErrors();

        $this->assertSame('QAL3', Setting::query()->where('key', 'invoice_prefix')->value('value'));
    }

    public function test_a_save_that_fails_part_way_leaves_the_previous_prefix(): void
    {
        Setting::query()->create(['key' => 'invoice_prefix', 'value' => 'OLD', 'locked' => true]);
        $form = $this->settingsWithPrefix('qa*L3');

        Setting::saving(static function (Setting $setting): void {
            if ($setting->key === 'invoice_prefix' && $setting->value === 'QAL3') {
                throw new RuntimeException('database went away');
            }
        });

        try {
            $form->call('store');
            $this->fail('The cleaned prefix write was expected to fail.');
        } catch (RuntimeException $e) {
            $this->assertSame('database went away', $e->getMessage());
        }

        $this->assertSame('OLD', Setting::query()->where('key', 'invoice_prefix')->value('value'));
    }
}
