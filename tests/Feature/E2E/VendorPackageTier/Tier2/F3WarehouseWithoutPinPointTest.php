<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier2;

use App\Livewire\Shopper\InventoryForm;
use App\Shipping\ShippingQuoteFailure;
use App\Shipping\WarehousePinPoints;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;

/**
 * A warehouse without a pin point while the selling provider quotes by
 * coordinates (Komerce Delivery): checkout offers no courier. The shopper is
 * told it is the store's setup, not a connection problem to retry, and staff
 * are told where they look: the dashboard, `providers:status`, the location form.
 */
final class F3WarehouseWithoutPinPointTest extends VendorPackageTierTestCase
{
    private const string SETUP_HINT = 'pengaturan pengiriman toko belum lengkap';

    public function test_the_shopper_is_told_it_is_the_stores_setup_and_not_to_try_again(): void
    {
        $this->applyTier('komship');
        $this->fixtures->inventory->update(['latitude' => null, 'longitude' => null]);
        $product = $this->fixtures->createStockedProduct();

        $apiUser = $this->apiCustomerWithCart($product);
        $this->apiSaveShippingAddress($apiUser)->assertOk();

        $api = $this->apiLoadCheckout($apiUser)
            ->assertOk()
            ->assertJsonPath('data.shipping_rates', [])
            ->assertJsonPath('data.shipping_rates_failure.reason', ShippingQuoteFailure::SETUP)
            ->assertJsonPath('data.shipping_rates_failure.retry_at_wib', null);

        $this->assertStringContainsString(self::SETUP_HINT, (string) $api->json('data.shipping_rates_hint'));
        $this->assertStringNotContainsString('gangguan koneksi', (string) $api->json('data.shipping_rates_hint'));

        ['user' => $webUser] = $this->webCustomerWithCart($product);
        $this->webSaveShippingAddress($webUser)->assertRedirect(route('shop.checkout.index'));

        $this->webLoadCheckout($webUser, 2)
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $props = $page->toArray()['props'];
                $this->assertSame([], $props['deliveryOptions']);
                $this->assertStringContainsString(self::SETUP_HINT, (string) $props['shippingRatesHint']);
                $this->assertStringNotContainsString('gangguan koneksi', (string) $props['shippingRatesHint']);
            });

        // Nothing was asked of the provider for a warehouse it cannot collect from.
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/calculate'));
    }

    public function test_staff_see_the_warehouse_on_the_dashboard_in_providers_status_and_on_its_form(): void
    {
        $this->applyTier('komship');
        $admin = $this->fixtures->createAdmin();
        $warehouse = $this->fixtures->inventory;
        $warehouse->update(['latitude' => null, 'longitude' => null]);

        $this->assertSame([$warehouse->id], resolve(WarehousePinPoints::class)->missing()->pluck('id')->all());

        $this->cpanelOperationalAlerts($admin)
            ->assertSee('gudang belum punya titik koordinat')
            ->assertSee($warehouse->name)
            ->assertSee(route('shopper.settings.locations.edit', $warehouse));

        $this->artisan('providers:status')
            ->assertSuccessful()
            ->expectsOutputToContain('Warehouse #'.$warehouse->id.' "'.$warehouse->name.'" has no pin point');

        Livewire::actingAs($admin)
            ->test(InventoryForm::class, ['inventory' => $warehouse])
            ->assertSee(__('shopper::pages/settings/global.location.latitude_required_helper'));

        // Once the pin point is saved the warnings are gone.
        $warehouse->update(['latitude' => -6.71141, 'longitude' => 108.54461]);

        $this->assertTrue(resolve(WarehousePinPoints::class)->missing()->isEmpty());
        $this->cpanelOperationalAlerts($admin)->assertDontSee('gudang belum punya titik koordinat');
        $this->artisan('providers:status')
            ->assertSuccessful()
            ->doesntExpectOutputToContain('has no pin point');
    }

    public function test_nothing_is_flagged_while_the_selling_provider_needs_no_pin_point(): void
    {
        // Starter: RajaOngkir Cost quotes by district id alone.
        $this->applyTier('starter');
        $admin = $this->fixtures->createAdmin();
        $warehouse = $this->fixtures->inventory;
        $warehouse->update(['latitude' => null, 'longitude' => null]);
        $product = $this->fixtures->createStockedProduct();

        $this->assertFalse(resolve(WarehousePinPoints::class)->required());
        $this->cpanelOperationalAlerts($admin)->assertDontSee('gudang belum punya titik koordinat');
        $this->artisan('providers:status')
            ->assertSuccessful()
            ->doesntExpectOutputToContain('has no pin point');

        Livewire::actingAs($admin)
            ->test(InventoryForm::class, ['inventory' => $warehouse])
            ->assertSee(__('shopper::pages/settings/global.location.latitude_helper'))
            ->assertDontSee(__('shopper::pages/settings/global.location.latitude_required_helper'));

        $apiUser = $this->apiCustomerWithCart($product);
        $this->apiSaveShippingAddress($apiUser)->assertOk();

        $this->apiLoadCheckout($apiUser)
            ->assertOk()
            ->assertJsonPath('data.shipping_rates_failure', null);
    }
}
