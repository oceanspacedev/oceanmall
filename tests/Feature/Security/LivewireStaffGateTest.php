<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A Livewire update replays the snapshot a /cpanel page handed out. The staff
 * gate must hold on that update too: a storefront customer, or a staff member
 * whose role was removed while a tab stayed open, gets 403 and no data (D-L5-2).
 */
final class LivewireStaffGateTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $this->configureShopperCpanel();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin = User::factory()->create();
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }

    /** @return array{0: Order, 1: User} */
    private function orderOfCustomer(): array
    {
        $customer = User::factory()->create(['email' => 'private.customer@example.com']);
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
        ]);

        return [$order, $customer];
    }

    private function customerPanelSnapshot(User $staff, Order $order): string
    {
        $html = $this->actingAs($staff)->get(route('shopper.orders.detail', $order))->assertOk()->getContent();

        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $html, $matches);

        foreach ($matches[1] as $encoded) {
            $snapshot = html_entity_decode($encoded, ENT_QUOTES);

            if (str_contains((string) data_get(json_decode($snapshot, true), 'memo.name'), 'order-customer')) {
                return $snapshot;
            }
        }

        $this->fail('The order page carries no customer panel snapshot.');
    }

    private function replay(string $snapshot): TestResponse
    {
        return $this->withHeaders(['X-Livewire' => 'true'])
            ->postJson('/livewire/update', ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => []]]]);
    }

    public function test_the_administrator_can_re_render_the_customer_panel(): void
    {
        [$order] = $this->orderOfCustomer();
        $admin = $this->admin();
        $snapshot = $this->customerPanelSnapshot($admin, $order);

        $this->actingAs($admin);
        $this->replay($snapshot)->assertOk()->assertSee('private.customer@example.com');
    }

    public function test_a_storefront_customer_replaying_a_staff_snapshot_gets_403_and_no_data(): void
    {
        [$order] = $this->orderOfCustomer();
        $snapshot = $this->customerPanelSnapshot($this->admin(), $order);

        app('auth')->forgetGuards();
        $this->actingAs(User::factory()->create());

        $this->replay($snapshot)->assertForbidden()->assertDontSee('private.customer@example.com');
    }

    public function test_a_demoted_staff_member_with_an_open_tab_gets_403_and_no_data(): void
    {
        [$order] = $this->orderOfCustomer();
        $leaver = $this->admin();
        $snapshot = $this->customerPanelSnapshot($leaver, $order);

        $leaver->syncRoles([]);
        app('auth')->forgetGuards();
        $this->actingAs($leaver->fresh());

        $this->replay($snapshot)->assertForbidden()->assertDontSee('private.customer@example.com');
    }
}
