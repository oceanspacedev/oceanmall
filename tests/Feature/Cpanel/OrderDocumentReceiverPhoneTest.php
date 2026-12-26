<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderAddress;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The packing slip printed "(-)" for every receiver: it read phone_number
 * while an order's address keeps the phone in `phone`. The invoice left the
 * phone out the same way, and both the floor or room the courier needs.
 */
final class OrderDocumentReceiverPhoneTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, bool}> */
    public static function documents(): array
    {
        return [
            'packing slip' => ['shopper.orders.warehouse.packing-slip', false],
            'packing slip PDF' => ['shopper.orders.warehouse.packing-slip', true],
            'invoice' => ['cpanel.orders.invoice', false],
            'invoice PDF' => ['cpanel.orders.invoice', true],
        ];
    }

    #[DataProvider('documents')]
    public function test_the_document_shows_the_receiver_phone(string $route, bool $download): void
    {
        $this->configureShopperCpanel();
        $address = OrderAddress::query()->create([
            'customer_id' => null,
            'first_name' => 'Adi',
            'last_name' => 'Gudang',
            'street_address' => 'Jl. Sudirman 10',
            'street_address_plus' => 'Lantai 3',
            'city' => 'Jakarta',
            'postal_code' => '10110',
            'phone' => '081234567890',
            'country_name' => 'Indonesia',
        ]);
        $order = Order::factory()->create([
            'number' => 'ORD-TEL-1',
            'customer_id' => User::factory()->create()->id,
            'shipping_address_id' => $address->id,
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
        ]);

        $document = $this->actingAs($this->admin())
            ->get(route($route, array_filter(['order' => $order, 'download' => $download ? 1 : null])))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('081234567890', $document);
        $this->assertStringContainsString('Jl. Sudirman 10, Lantai 3', $document);
        $this->assertStringNotContainsString('10110 (-)', $document);
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }
}
