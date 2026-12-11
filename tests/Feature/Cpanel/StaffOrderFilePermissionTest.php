<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Models\OrderPaymentProof;
use App\Models\OrderReturnRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Payment proofs and return evidence show the customer's bank details and
 * photos: the same rule as the staff invoice (administrator or read_orders),
 * not edit_orders alone (review l5b-w3).
 */
final class StaffOrderFilePermissionTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;

    private OrderPaymentProof $proof;

    private OrderReturnRequest $return;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        Storage::fake('local');
        Storage::disk('local')->put('payment-proofs/proof.jpg', 'proof-bytes');
        Storage::disk('local')->put('return-evidence/photo.jpg', 'evidence-bytes');

        $customer = User::factory()->create();
        $this->order = Order::factory()->create([
            'customer_id' => $customer->id,
            'currency_code' => 'IDR',
            'price_amount' => 150000,
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
        ]);
        $this->proof = OrderPaymentProof::query()->create([
            'order_id' => $this->order->id,
            'user_id' => $customer->id,
            'disk' => 'local',
            'path' => 'payment-proofs/proof.jpg',
            'original_name' => 'proof.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 11,
            'sender_name' => 'Budi Santoso',
            'sender_bank' => 'BCA',
            'transfer_amount' => 150000,
            'status' => OrderPaymentProof::STATUS_PENDING,
        ]);
        $this->return = OrderReturnRequest::query()->create([
            'order_id' => $this->order->id,
            'user_id' => $customer->id,
            'status' => OrderReturnRequest::STATUS_REQUESTED,
            'reason' => 'damaged',
            'items' => [],
            'evidence_paths' => ['return-evidence/photo.jpg'],
        ]);
    }

    private function staff(string $role, array $permissions = []): User
    {
        Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole($role);
        $user->givePermissionTo($permissions);

        return $user;
    }

    /** @return array{string, string} */
    private function fileUrls(): array
    {
        return [
            route('shopper.orders.payment-proofs.show', [$this->order, $this->proof]),
            route('shopper.orders.returns.evidence', [$this->order, $this->return, 0]),
        ];
    }

    public function test_staff_who_may_only_edit_orders_cannot_open_the_files(): void
    {
        $this->actingAs($this->staff(config('shopper.admin.roles.manager'), ['edit_orders']));

        foreach ($this->fileUrls() as $url) {
            $this->get($url)->assertRedirect(route('shopper.forbidden'));
        }
    }

    public function test_staff_who_may_read_orders_and_administrators_open_them(): void
    {
        foreach ([
            $this->staff(config('shopper.admin.roles.manager'), ['read_orders']),
            $this->staff(config('shopper.admin.roles.admin')),
        ] as $user) {
            $this->actingAs($user);
            [$proof, $evidence] = $this->fileUrls();

            $this->assertSame('proof-bytes', $this->get($proof)->assertOk()->streamedContent());
            $this->assertSame('evidence-bytes', $this->get($evidence)->assertOk()->streamedContent());
        }
    }
}
