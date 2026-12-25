<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_visit_the_dashboard(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->get(route('dashboard'));
        $response->assertOk();
    }

    /** The order lists call an unpaid order "Belum bayar", which cash on delivery never is. */
    public function test_recent_orders_say_what_the_order_lists_say(): void
    {
        $user = User::factory()->create();
        $order = fn (string $slug): Order => Order::factory()->create([
            'customer_id' => $user->id,
            'currency_code' => 'IDR',
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'payment_method_id' => PaymentMethod::query()->create(['title' => $slug, 'slug' => $slug, 'driver' => 'manual', 'is_enabled' => true])->id,
        ]);
        $cod = $order('cod');
        $transfer = $order('bank-transfer');

        $this->actingAs($user);
        $recent = collect($this->get(route('dashboard'))->assertOk()->inertiaProps('recentOrders'))->keyBy('id');

        $this->assertTrue($recent[$cod->id]['is_cod']);
        $this->assertFalse($recent[$transfer->id]['is_cod']);
        $this->assertSame('unfulfilled', $recent[$cod->id]['shipping_status']);
        $this->assertFalse($recent[$cod->id]['awaiting_pickup']);

        Sanctum::actingAs($user);
        $listed = collect($this->getJson('/api/v1/orders')->assertOk()->json('data'))->keyBy('id');

        $this->assertTrue($listed[$cod->id]['is_cod']);
        $this->assertFalse($listed[$transfer->id]['is_cod']);
    }

    /** A gateway order still waits for its payment after its method's metadata was edited to COD. */
    public function test_a_gateway_order_never_reads_as_cash_on_delivery(): void
    {
        $user = User::factory()->create();
        $order = Order::factory()->create([
            'customer_id' => $user->id,
            'currency_code' => 'IDR',
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'payment_method_id' => PaymentMethod::query()->create(['title' => 'Kartu', 'slug' => 'kartu', 'driver' => 'stripe', 'is_enabled' => true, 'metadata' => json_encode(['payment_type' => 'cod'])])->id,
            'metadata' => json_encode(['payment' => ['driver' => 'stripe']]),
        ]);

        $this->actingAs($user);
        $recent = collect($this->get(route('dashboard'))->assertOk()->inertiaProps('recentOrders'))->keyBy('id');
        $this->assertFalse($recent[$order->id]['is_cod']);

        Sanctum::actingAs($user);
        $listed = collect($this->getJson('/api/v1/orders')->assertOk()->json('data'))->keyBy('id');
        $this->assertFalse($listed[$order->id]['is_cod']);
    }

    /** Staff can archive a cancelled order: its status then no longer says it was cancelled. */
    public function test_an_archived_order_still_says_it_was_cancelled(): void
    {
        $user = User::factory()->create();
        $archived = fn (bool $cancelled): Order => Order::factory()->create([
            'customer_id' => $user->id,
            'currency_code' => 'IDR',
            'status' => OrderStatus::Archived,
            'payment_status' => PaymentStatus::PartiallyRefunded,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'cancelled_at' => $cancelled ? now() : null,
        ]);
        $cancelled = $archived(true);
        $kept = $archived(false);

        $this->actingAs($user);
        $recent = collect($this->get(route('dashboard'))->assertOk()->inertiaProps('recentOrders'))->keyBy('id');
        $web = collect($this->get(route('account.orders'))->assertOk()->inertiaProps('orders')['data'])->keyBy('id');
        Sanctum::actingAs($user);
        $app = collect($this->getJson('/api/v1/orders')->assertOk()->json('data'))->keyBy('id');

        foreach ([$recent, $web, $app] as $list) {
            $this->assertNotNull($list[$cancelled->id]['cancelled_at']);
            $this->assertNull($list[$kept->id]['cancelled_at']);
        }
    }
}
