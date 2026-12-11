<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Actions\Account\UploadPaymentProof;
use App\Actions\Cpanel\VerifyPaymentProof;
use App\Livewire\Shopper\Pages\ManualPaymentProofs;
use App\Livewire\Shopper\Pages\OrderDetail;
use App\Models\OrderPaymentProof;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A-CP-04: one bank transfer pays one order. A buyer uploaded the same
 * screenshot to two orders and staff approved both with the same mutation
 * reference: the store shipped twice for one transfer.
 */
final class BankMutationReuseTest extends TestCase
{
    use RefreshDatabase;

    private PaymentMethod $transfer;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->transfer = PaymentMethod::factory()->create([
            'driver' => 'manual',
            'slug' => 'transfer-bca',
            'is_enabled' => true,
        ]);
    }

    public function test_a_mutation_reference_that_settled_one_order_cannot_settle_another(): void
    {
        $staff = $this->admin();
        $verify = resolve(VerifyPaymentProof::class);
        $first = $this->proof($this->order(), UploadedFile::fake()->image('bukti-1.jpg'));
        $second = $this->proof($this->order(), UploadedFile::fake()->image('bukti-2.jpg', 20, 20));

        $verify->approve($first, $staff, 150000, 'MUTASI-BCA-777');

        $this->assertRefused(
            static fn () => $verify->approve($second, $staff, 150000, ' mutasi-bca-777 '),
            'Referensi mutasi mutasi-bca-777 sudah melunasi pesanan #'.$first->order->number.'.',
        );
        $this->assertStillUnpaid($second);
        $this->assertSame(1, PaymentTransaction::query()->where('type', TransactionType::Capture)->count());
    }

    public function test_the_same_proof_file_cannot_settle_two_orders(): void
    {
        $staff = $this->admin();
        $verify = resolve(VerifyPaymentProof::class);
        $screenshot = UploadedFile::fake()->image('bukti.jpg');
        $first = $this->proof($this->order(), $screenshot);
        $second = $this->proof($this->order(), $screenshot);

        $verify->approve($first, $staff, 150000, 'MUTASI-1');

        $this->assertRefused(
            static fn () => $verify->approve($second, $staff, 150000, 'MUTASI-2'),
            'File bukti transfer yang sama sudah melunasi pesanan #'.$first->order->number.'.',
        );
        $this->assertStillUnpaid($second);
    }

    public function test_proof_queue_shows_the_refusal(): void
    {
        $staff = $this->admin();
        $first = $this->proof($this->order(), UploadedFile::fake()->image('bukti-1.jpg'));
        $second = $this->proof($this->order(), UploadedFile::fake()->image('bukti-2.jpg', 20, 20));
        resolve(VerifyPaymentProof::class)->approve($first, $staff, 150000, 'MUTASI-BCA-777');

        Livewire::actingAs($staff)->test(ManualPaymentProofs::class)
            ->callTableAction('approveProof', $second, data: ['verified_amount' => 150000, 'bank_reference' => 'MUTASI-BCA-777'])
            ->assertNotified('Gagal menyetujui bukti bayar.');

        $this->assertStillUnpaid($second);
    }

    public function test_order_page_mark_paid_refuses_a_mutation_that_settled_another_order(): void
    {
        $staff = $this->admin();
        $first = $this->proof($this->order(), UploadedFile::fake()->image('bukti-1.jpg'));
        resolve(VerifyPaymentProof::class)->approve($first, $staff, 150000, 'MUTASI-BCA-777');
        $order = $this->order();

        Livewire::actingAs($staff)->test(OrderDetail::class, ['order' => $order])
            ->callAction('markPaid', data: ['verified_amount' => 150000, 'bank_reference' => 'MUTASI-BCA-777'])
            ->assertNotified('Gagal menandai pesanan lunas.');

        $this->assertSame(PaymentStatus::Pending, $order->fresh()->payment_status);
    }

    public function test_a_fresh_mutation_reference_still_settles_the_order(): void
    {
        $staff = $this->admin();
        $verify = resolve(VerifyPaymentProof::class);
        $first = $this->proof($this->order(), UploadedFile::fake()->image('bukti-1.jpg'));
        $second = $this->proof($this->order(), UploadedFile::fake()->image('bukti-2.jpg', 20, 20));

        $verify->approve($first, $staff, 150000, 'MUTASI-1');
        $verify->approve($second, $staff, 150000, 'MUTASI-2');

        $this->assertSame(PaymentStatus::Paid, $second->order->fresh()->payment_status);
    }

    private function assertRefused(callable $approve, string $message): void
    {
        $refusal = null;

        try {
            $approve();
        } catch (RuntimeException $e) {
            $refusal = $e->getMessage();
        }

        $this->assertNotNull($refusal, 'The approval was not refused.');
        $this->assertStringStartsWith($message, $refusal);
    }

    private function assertStillUnpaid(OrderPaymentProof $proof): void
    {
        $this->assertSame(OrderPaymentProof::STATUS_PENDING, $proof->fresh()->status);
        $this->assertSame(PaymentStatus::Pending, $proof->order->fresh()->payment_status);
    }

    private function proof(Order $order, UploadedFile $file): OrderPaymentProof
    {
        return resolve(UploadPaymentProof::class)->handle(
            $order,
            $order->customer,
            $file,
            'Budi',
            'BCA',
            150000,
        );
    }

    private function order(): Order
    {
        return Order::factory()->create([
            'number' => 'ORD-MUT-'.uniqid(),
            'customer_id' => User::factory()->create()->id,
            'currency_code' => 'IDR',
            'price_amount' => 150000,
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'payment_method_id' => $this->transfer->id,
        ]);
    }

    private function admin(): User
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }
}
