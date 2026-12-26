<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Actions\Cpanel\ProcessReturnRequest;
use App\Actions\Cpanel\VerifyPaymentProof;
use App\Actions\Orders\RecordOrderRefund;
use App\Actions\Orders\RecordPaymentDispute;
use App\Models\OrderPaymentProof;
use App\Models\OrderReturnRequest;
use App\Models\PaymentDispute;
use App\Models\User;
use App\Notifications\OrderStatusMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Product;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * A-SF-05 / A-mobile-09 / A-CP-12: the buyer hears about every staff
 * decision on their order (a rejected transfer proof, a return approved,
 * rejected or received, a refund) once per decision, after it commits.
 */
final class StaffDecisionNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = User::factory()->create(['first_name' => 'Sari']);
        $this->staff = User::factory()->create();
    }

    public function test_a_rejected_proof_tells_the_buyer_once_with_the_reason_and_what_to_do(): void
    {
        Queue::fake();
        $order = $this->manualTransferOrder();
        $proof = $this->proof($order);
        $verify = resolve(VerifyPaymentProof::class);

        $verify->reject($proof, $this->staff, 'Foto bukti buram');
        $verify->reject($proof, $this->staff, 'Foto bukti buram');

        $notice = $this->onlyNotice('proof_rejected');
        $this->assertSame('Bukti transfer ditolak', $notice['title']);
        $this->assertStringContainsString('Bukti transfer untuk pesanan ORD-NTF-1 ditolak. Alasan: Foto bukti buram.', $notice['body']);
        $this->assertStringContainsString('Unggah ulang bukti transfer yang benar di halaman pesanan.', $notice['body']);
        $this->assertSame('payment_proof:'.$proof->id, $notice['ref']);
        $this->assertSame((int) $order->id, $notice['order_id']);
        $this->assertSame(0, $this->staff->notifications()->count());
        $this->assertMailsQueued(1);

        // A second proof is a second decision.
        $verify->reject($this->proof($order), $this->staff, 'Nominal kurang');
        $this->assertSame(2, $this->customer->notifications()->count());
        $this->assertMailsQueued(2);
    }

    public function test_rejecting_a_stray_proof_of_a_paid_order_tells_nobody(): void
    {
        $order = $this->manualTransferOrder(PaymentStatus::Paid);

        resolve(VerifyPaymentProof::class)->reject($this->proof($order), $this->staff, 'Duplikat');

        $this->assertSame(0, $this->customer->notifications()->count());
    }

    public function test_the_proof_rejected_mail_carries_the_reason_and_how_to_pay(): void
    {
        $order = $this->manualTransferOrder();

        resolve(VerifyPaymentProof::class)->reject($this->proof($order), $this->staff, 'Foto bukti buram');

        $messages = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages->first()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame([$this->customer->email], array_map(static fn ($a): string => $a->getAddress(), $email->getTo()));
        $this->assertSame('Bukti transfer ditolak — ORD-NTF-1', $email->getSubject());
        $html = html_entity_decode((string) $email->getHtmlBody());
        $this->assertStringContainsString('Alasan: Foto bukti buram.', $html);
        $this->assertStringContainsString('Cara bayar', $html);
    }

    public function test_return_decisions_tell_the_buyer_once_each(): void
    {
        Queue::fake();
        [$return, $inventory] = $this->returnRequest();
        $ops = resolve(ProcessReturnRequest::class);

        $ops->approve($return, $this->staff, 'Kirim ke gudang Cirebon');
        $this->assertRefused(fn () => $ops->approve($return, $this->staff));
        $approved = $this->onlyNotice('return_approved');
        $this->assertSame('Retur disetujui', $approved['title']);
        $this->assertSame(
            "Permintaan retur #{$return->id} untuk pesanan ORD-NTF-1 disetujui. Catatan dari kami: Kirim ke gudang Cirebon. Lihat detailnya di halaman pesanan.",
            $approved['body'],
        );
        $this->assertSame('return_request:'.$return->id, $approved['ref']);

        $ops->restock($return, $this->staff, $inventory->id);
        $ops->restock($return, $this->staff, $inventory->id);
        $received = $this->onlyNotice('return_received');
        $this->assertStringContainsString("Barang retur #{$return->id} untuk pesanan ORD-NTF-1 sudah kami terima.", $received['body']);

        [$second] = $this->returnRequest($return->order);
        $ops->reject($second, $this->staff, 'Melewati batas waktu retur');
        $this->assertRefused(fn () => $ops->reject($second, $this->staff, 'Melewati batas waktu retur'));
        $rejected = $this->onlyNotice('return_rejected');
        $this->assertSame(
            "Permintaan retur #{$second->id} untuk pesanan ORD-NTF-1 ditolak. Alasan: Melewati batas waktu retur. Hubungi kami jika ada pertanyaan.",
            $rejected['body'],
        );

        $this->assertSame(3, $this->customer->notifications()->count());
        $this->assertMailsQueued(3);
    }

    public function test_a_refund_tells_the_buyer_the_amount_and_method_once_per_refund(): void
    {
        Queue::fake();
        $order = $this->paidOrder();
        $refunds = resolve(RecordOrderRefund::class);

        $first = $refunds->handle($order, 50_000, 'Barang kosong', $this->staff);
        $second = $refunds->handle($order, 30_000, 'Ongkir lebih', $this->staff);
        $this->assertRefused(fn () => $refunds->handle($order, 500_000, 'Melebihi', $this->staff));

        // By the refund each one names, not by position: both are written in
        // the same second, and what orders rows of one created_at is the
        // database's own business (MySQL returns them either way round).
        $notices = collect($this->notices('refunded'))->keyBy('ref');
        $this->assertCount(2, $notices);
        $this->assertEqualsCanonicalizing(['refund:'.$first->id, 'refund:'.$second->id], $notices->keys()->all());
        $this->assertSame('Pengembalian dana dicatat', $notices['refund:'.$first->id]['title']);
        $this->assertMatchesRegularExpression(
            '/^Pengembalian dana Rp50\.000 untuk pesanan ORD-NTF-1 sudah kami catat via transfer bank\. Hubungi kami jika dananya belum kamu terima\.$/u',
            $notices['refund:'.$first->id]['body'],
        );
        $this->assertMatchesRegularExpression('/Rp\s?30\.000/u', $notices['refund:'.$second->id]['body']);
        $this->assertMailsQueued(2);
    }

    public function test_an_rma_refund_tells_the_buyer_once(): void
    {
        [$return] = $this->returnRequest(status: OrderReturnRequest::STATUS_APPROVED);

        resolve(ProcessReturnRequest::class)->refund($return, $this->staff, 100_000);

        $this->assertCount(1, $this->notices('refunded'));
        $this->assertSame(1, $this->customer->notifications()->count());
    }

    public function test_the_notice_waits_for_the_commit_and_is_dropped_on_rollback(): void
    {
        $order = $this->manualTransferOrder();
        $verify = resolve(VerifyPaymentProof::class);

        try {
            DB::transaction(function () use ($verify, $order): void {
                $verify->reject($this->proof($order), $this->staff, 'Foto bukti buram');
                $this->assertSame(0, $this->customer->notifications()->count(), 'Nothing before the commit.');

                throw new RuntimeException('staff page failed after the reject');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, $this->customer->notifications()->count());

        DB::transaction(function () use ($verify, $order): void {
            $verify->reject($this->proof($order), $this->staff, 'Foto bukti buram');
            $this->assertSame(0, $this->customer->notifications()->count());
        });

        $this->assertCount(1, $this->notices('proof_rejected'));
    }

    public function test_a_notice_that_cannot_be_stored_never_breaks_the_staff_action(): void
    {
        $order = $this->manualTransferOrder();
        $proof = $this->proof($order);
        Schema::drop('notifications');

        $rejected = resolve(VerifyPaymentProof::class)->reject($proof, $this->staff, 'Foto bukti buram');

        $this->assertSame(OrderPaymentProof::STATUS_REJECTED, $rejected->status);
    }

    public function test_money_for_an_order_that_cannot_take_it_is_acknowledged_once(): void
    {
        Queue::fake();
        $order = $this->manualTransferOrder(PaymentStatus::Voided);
        $order->forceFill(['status' => OrderStatus::Cancelled])->save();
        $record = static fn (string $type, string $reference): ?PaymentDispute => resolve(RecordPaymentDispute::class)->handle(
            order: $order,
            driver: 'manual',
            type: $type,
            reference: $reference,
            amount: 150_000,
            currencyCode: 'IDR',
        );

        $record(PaymentDispute::TYPE_PAID_AFTER_CANCELLATION, 'LATE-1');
        $record(PaymentDispute::TYPE_PAID_AFTER_CANCELLATION, 'LATE-1');

        $notice = $this->onlyNotice('payment_under_review');
        $this->assertSame('Pembayaran sedang ditinjau', $notice['title']);
        $this->assertStringContainsString('150.000 untuk pesanan ORD-NTF-1 yang sudah dibatalkan.', $notice['body']);
        $this->assertStringContainsString('akan menghubungimu soal pengembalian dananya', $notice['body']);
        $this->assertMailsQueued(1);

        $record(PaymentDispute::TYPE_DOUBLE_PAYMENT, 'TWICE-1');
        $this->assertStringContainsString('yang sudah dibayar sebelumnya.', $this->notices('payment_under_review')[1]['body']
            .$this->notices('payment_under_review')[0]['body']);

        // A wrong amount is staff's to settle on the order, also when it is
        // reported again after the order was cancelled.
        $short = $record(PaymentDispute::TYPE_AMOUNT_MISMATCH, 'SHORT-1');
        $this->assertTrue($short->is($record(PaymentDispute::TYPE_PAID_AFTER_CANCELLATION, 'SHORT-1')));
        $this->assertCount(2, $this->notices('payment_under_review'));

        // Both order pages name the money until staff settle it.
        $this->actingAs($this->customer)->get(route('account.orders.show', $order))
            ->assertInertia(static fn ($page) => $page->where('unusablePayments', [['amount' => 300_000, 'currency' => 'IDR']]));
        PaymentDispute::query()->where('reference', 'TWICE-1')->update(['status' => PaymentDispute::STATUS_RESOLVED_REFUNDED]);
        Sanctum::actingAs($this->customer);
        $this->getJson('/api/v1/orders/ORD-NTF-1')->assertOk()->assertJsonPath('data.unusable_payment', 150_000);
    }

    private function manualTransferOrder(PaymentStatus $paymentStatus = PaymentStatus::Pending): Order
    {
        return Order::factory()->create([
            'number' => 'ORD-NTF-1',
            'customer_id' => $this->customer->id,
            'payment_method_id' => PaymentMethod::factory()->create([
                'title' => 'Transfer Bank BCA',
                'driver' => 'manual',
                'is_enabled' => true,
                'metadata' => json_encode(['payment_type' => 'bank_transfer']),
            ])->id,
            'status' => OrderStatus::New,
            'payment_status' => $paymentStatus,
            'price_amount' => 250_000,
            'currency_code' => 'IDR',
        ]);
    }

    private function paidOrder(): Order
    {
        return Order::factory()->create([
            'number' => 'ORD-NTF-1',
            'customer_id' => $this->customer->id,
            'status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Delivered,
            'price_amount' => 200_000,
            'currency_code' => 'IDR',
        ]);
    }

    private function proof(Order $order): OrderPaymentProof
    {
        return OrderPaymentProof::query()->create([
            'order_id' => $order->id,
            'user_id' => $this->customer->id,
            'disk' => 'local',
            'path' => 'payment-proofs/'.$order->id.'/bukti.jpg',
            'original_name' => 'bukti.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 1024,
            'transfer_amount' => 250_000,
            'status' => OrderPaymentProof::STATUS_PENDING,
        ]);
    }

    /** @return array{OrderReturnRequest, Inventory} */
    private function returnRequest(?Order $order = null, string $status = OrderReturnRequest::STATUS_REQUESTED): array
    {
        $inventory = Inventory::factory()->create(['is_default' => true]);
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $order ??= $this->paidOrder();
        $item = OrderItem::query()->create([
            'order_id' => $order->id,
            'product_type' => $product->getMorphClass(),
            'product_id' => $product->id,
            'name' => $product->name,
            'sku' => 'NTF-'.uniqid(),
            'quantity' => 1,
            'unit_price_amount' => 100_000,
        ]);

        $return = OrderReturnRequest::query()->create([
            'order_id' => $order->id,
            'user_id' => $this->customer->id,
            'status' => $status,
            'reason' => 'damaged',
            'items' => [['order_item_id' => $item->id, 'qty' => 1]],
        ]);

        return [$return, $inventory];
    }

    /** @return list<array<string, mixed>> */
    private function notices(string $type): array
    {
        return $this->customer->notifications()->oldest()->get()
            ->map(static fn ($n): array => $n->data)
            ->filter(static fn (array $data): bool => ($data['type'] ?? null) === $type)
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function onlyNotice(string $type): array
    {
        $notices = $this->notices($type);
        $this->assertCount(1, $notices, "Expected exactly one {$type} notice.");

        return $notices[0];
    }

    private function assertMailsQueued(int $count): void
    {
        Queue::assertPushed(
            SendQueuedNotifications::class,
            fn (SendQueuedNotifications $job): bool => $job->notification instanceof OrderStatusMail
                && $job->notifiables->contains(fn ($n): bool => $n->is($this->customer)),
        );
        Queue::assertPushed(SendQueuedNotifications::class, $count);
    }

    private function assertRefused(callable $action): void
    {
        try {
            $action();
        } catch (RuntimeException) {
            return;
        }

        $this->fail('The repeated staff action was not refused.');
    }
}
