<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\OrderReturnRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Tests\TestCase;

/**
 * The app's return form posts multipart: every field is a string and the photos come as
 * `evidence[]` (mobile/app/order/[number].tsx submitReturnRequest).
 */
final class ReturnEvidenceApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_app_return_request_with_photos_is_stored_with_its_evidence(): void
    {
        Storage::fake('local');

        $owner = User::factory()->create(['email' => 'owner@example.com']);
        $order = Order::factory()->create([
            'customer_id' => $owner->id,
            'status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Delivered,
            'price_amount' => 200000,
            'currency_code' => 'IDR',
        ]);
        $order->forceFill(['updated_at' => now(), 'created_at' => now()])->saveQuietly();
        $item = OrderItem::query()->create([
            'order_id' => $order->id,
            'name' => 'Kabel',
            'sku' => 'KBL-1',
            'quantity' => 2,
            'unit_price_amount' => 100000,
            'product_type' => 'product',
            'product_id' => 1,
        ]);

        Sanctum::actingAs($owner);

        $this->post("/api/v1/orders/{$order->number}/returns", [
            'reason' => 'Barang rusak / cacat',
            'items' => [['order_item_id' => (string) $item->id, 'qty' => '1']],
            'evidence' => [
                UploadedFile::fake()->image('IMG_0001.jpg', 20, 20),
                UploadedFile::fake()->image('retur-2.png', 20, 20),
            ],
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.return_requests.0.reason', 'Barang rusak / cacat');

        $return = OrderReturnRequest::query()->sole();
        $this->assertCount(2, (array) $return->evidence_paths);
        foreach ($return->evidence_paths as $path) {
            Storage::disk('local')->assertExists($path);
        }
    }
}
