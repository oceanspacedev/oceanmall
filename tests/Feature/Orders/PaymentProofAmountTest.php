<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Models\OrderPaymentProof;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Tests\TestCase;

/**
 * A buyer typing the amount into a field that already held the total sent
 * 10718001071800: the column holds no such number and PostgreSQL / MySQL
 * answered 500 (Sentry OCEANMALL-WEB-8). The amount is now refused in its
 * field, web and app alike; any overpayment the column holds still goes
 * through, as staff check the mutation anyway.
 */
final class PaymentProofAmountTest extends TestCase
{
    use RefreshDatabase;

    private const string TOO_LARGE = 'Nominal transfer terlalu besar. Periksa lagi jumlah yang kamu transfer.';

    public function test_the_web_form_refuses_an_amount_no_transfer_has_in_its_field(): void
    {
        [$customer, $order] = $this->unpaidTransferOrder();

        $this->actingAs($customer)
            ->post(route('account.orders.payment-proof.store', $order), [
                'proof' => UploadedFile::fake()->image('bukti.jpg', 400, 400),
                'transfer_amount' => '10718001071800',
            ])
            ->assertSessionHasErrors(['transfer_amount' => self::TOO_LARGE]);

        $this->assertSame(0, OrderPaymentProof::query()->count());
    }

    public function test_the_app_gets_the_same_field_error(): void
    {
        [$customer, $order] = $this->unpaidTransferOrder();
        Sanctum::actingAs($customer);

        $this->postJson("/api/v1/orders/{$order->number}/payment-proof", [
            'proof' => UploadedFile::fake()->image('bukti.jpg', 400, 400),
            'transfer_amount' => '10718001071800',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.transfer_amount.0', self::TOO_LARGE);

        $this->assertSame(0, OrderPaymentProof::query()->count());
    }

    public function test_an_overpayment_the_column_holds_is_taken(): void
    {
        [$customer, $order] = $this->unpaidTransferOrder();

        $this->actingAs($customer)
            ->post(route('account.orders.payment-proof.store', $order), [
                'proof' => UploadedFile::fake()->image('bukti.jpg', 400, 400),
                'transfer_amount' => '2147483647',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(2147483647, OrderPaymentProof::query()->sole()->transfer_amount);
    }

    /**
     * @return array{0: User, 1: Order}
     */
    private function unpaidTransferOrder(): array
    {
        Storage::fake('local');
        $customer = User::factory()->create();
        $method = PaymentMethod::factory()->create([
            'title' => 'Transfer Bank BCA',
            'slug' => 'bank-transfer',
            'driver' => 'manual',
            'is_enabled' => true,
            'metadata' => json_encode(['payment_type' => 'bank_transfer']),
        ]);
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $method->id,
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
            'price_amount' => 1071800,
            'currency_code' => 'IDR',
        ]);

        return [$customer, $order];
    }
}
