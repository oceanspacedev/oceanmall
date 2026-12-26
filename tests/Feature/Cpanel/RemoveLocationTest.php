<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Livewire\Shopper\Pages\Settings\Locations;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Removing a location an order shipped from answered with a 500; one with stock lost it. */
final class RemoveLocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_an_empty_location_no_order_used_is_removed(): void
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        $main = Inventory::factory()->create(['is_default' => true]);
        $stocked = Inventory::factory()->create(['is_default' => false]);
        Product::factory()->standard()->create()->mutateStock($stocked->id, 3);
        // Sold below zero here, what the other product still has must count.
        $balanced = Inventory::factory()->create(['is_default' => false]);
        Product::factory()->standard()->create()->mutateStock($balanced->id, 3);
        Product::factory()->standard()->create(['allow_backorder' => true])->decreaseStock($balanced->id, 3);
        $shipped = Inventory::factory()->create(['is_default' => false]);
        OrderShipment::query()->create(['order_id' => Order::factory()->create()->id, 'inventory_id' => $shipped->id, 'currency_code' => 'IDR', 'status' => 'delivered']);
        $empty = Inventory::factory()->create(['is_default' => false]);

        $this->actingAs($admin)->get(route('shopper.settings.locations'))->assertOk()->assertSeeLivewire(Locations::class);

        foreach ([$main, $stocked, $balanced, $shipped, $empty] as $location) {
            Livewire::actingAs($admin)->test(Locations::class)
                ->callAction('remove', arguments: ['id' => $location->id])
                ->assertNotified($location->is($empty) ? 'Lokasi dihapus.' : 'Lokasi tidak dihapus.');
        }

        $this->assertEqualsCanonicalizing([$main->id, $stocked->id, $balanced->id, $shipped->id], Inventory::query()->pluck('id')->all());
    }
}
