<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Livewire\Shopper\Pages\OrderIndex;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Staff find a customer's orders by the name or e-mail they know, not only the first name. */
final class OrderIndexSearchTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function searches(): array
    {
        return [
            'first name' => ['Adi'],
            'last name' => ['gudang'],
            'full name' => ['Adi Gudang'],
            'e-mail' => ['ADI.GUDANG@example.com'],
        ];
    }

    #[DataProvider('searches')]
    public function test_the_order_list_finds_a_customer_by_name_or_email(string $search): void
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin->assignRole(config('shopper.admin.roles.admin'));
        $wanted = $this->orderOf(User::factory()->create(['first_name' => 'Adi', 'last_name' => 'Gudang', 'email' => 'adi.gudang@example.com']));
        $other = $this->orderOf(User::factory()->create(['first_name' => 'Budi', 'last_name' => 'Santoso', 'email' => 'budi@example.com']));

        Livewire::actingAs($admin)
            ->test(OrderIndex::class)
            ->searchTable($search)
            ->assertCanSeeTableRecords([$wanted])
            ->assertCanNotSeeTableRecords([$other]);
    }

    public function test_an_underscore_in_an_email_is_an_underscore(): void
    {
        $this->configureShopperCpanel();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin = User::factory()->create()->assignRole(config('shopper.admin.roles.admin'));
        $wanted = $this->orderOf(User::factory()->create(['email' => 'adi_gudang@example.com']));
        $other = $this->orderOf(User::factory()->create(['email' => 'adixgudang@example.com']));

        Livewire::actingAs($admin)
            ->test(OrderIndex::class)
            ->searchTable('adi_gudang@example.com')
            ->assertCanSeeTableRecords([$wanted])
            ->assertCanNotSeeTableRecords([$other]);
    }

    private function orderOf(User $customer): Order
    {
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
        ]);
        $product = Product::factory()->standard()->create();
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_type' => $product->getMorphClass(),
            'product_id' => $product->id,
            'name' => $product->name,
        ]);

        return $order;
    }
}
