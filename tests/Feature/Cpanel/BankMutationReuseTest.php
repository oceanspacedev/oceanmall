<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Actions\Account\UploadPaymentProof;
use App\Actions\Cpanel\VerifyPaymentProof;
use App\Actions\Orders\MarkOrderPaid;
use App\Actions\Orders\RemitCodOrder;
use App\Livewire\Shopper\OrderFinanceOpsPanel;
use App\Livewire\Shopper\Pages\ManualPaymentProofs;
use App\Livewire\Shopper\Pages\OrderDetail;
use App\Models\OrderPaymentProof;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Payment\Enum\TransactionStatus;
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

    /** Punctuation is no part of a mutation reference: QA.ADMINA.MUT.0001 is QA-ADMINA-MUT-0001. */
    public function test_a_mutation_reference_written_with_other_punctuation_cannot_settle_another_order(): void
    {
        $staff = $this->admin();
        $verify = resolve(VerifyPaymentProof::class);
        $first = $this->proof($this->order(), UploadedFile::fake()->image('bukti-1.jpg'));
        $verify->approve($first, $staff, 150000, 'QA-ADMINA-MUT-0001');

        foreach (['QA.ADMINA.MUT.0001', 'qa/admina mut_0001', 'QAADMINAMUT0001'] as $i => $reference) {
            $second = $this->proof($this->order(), UploadedFile::fake()->image("bukti-{$i}.jpg", 20 + $i, 20));
            $this->assertRefused(
                static fn () => $verify->approve($second, $staff, 150000, $reference),
                "Referensi mutasi {$reference} sudah melunasi pesanan #{$first->order->number}.",
            );
            $this->assertStillUnpaid($second);
        }
        $order = $this->order();
        Livewire::actingAs($staff)->test(OrderDetail::class, ['order' => $order])
            ->callAction('markPaid', data: ['verified_amount' => 150000, 'bank_reference' => 'QA.ADMINA.MUT.0001'])
            ->assertNotified('Gagal menandai pesanan lunas.');
        $this->assertSame(PaymentStatus::Pending, $order->fresh()->payment_status);
    }

    /**
     * A release before punctuation stopped counting claimed the reference
     * with only its spaces dropped. That claim still refuses the reference
     * for another order while the release runs beside this one, and once the
     * upgrade ran, so does the reference written with other punctuation.
     */
    public function test_a_reference_the_previous_release_claimed_cannot_settle_another_order(): void
    {
        $staff = $this->admin();
        $verify = resolve(VerifyPaymentProof::class);
        $settled = $this->order();
        $this->confirmWithPreviousRelease($settled, 'QA-ADMINA-MUT-0001', $staff);

        $this->assertRefused(
            fn () => $verify->approve($this->proof($this->order(), UploadedFile::fake()->image('a.jpg')), $staff, 150000, ' qa-admina-mut-0001 '),
            'Referensi mutasi qa-admina-mut-0001 sudah melunasi pesanan #'.$settled->number.'.',
        );
        Log::spy();

        $this->upgradePunctuation();
        $this->upgradePunctuation();

        Log::shouldNotHaveReceived('warning');
        $this->assertRefused(
            fn () => $verify->approve($this->proof($this->order(), UploadedFile::fake()->image('b.jpg', 20, 20)), $staff, 150000, 'QA.ADMINA.MUT.0001'),
            'Referensi mutasi QA.ADMINA.MUT.0001 sudah melunasi pesanan #'.$settled->number.'.',
        );
    }

    /** Staging orders 75 and 76: the previous release let one mutation settle both. The upgrade logs it for finance. */
    public function test_the_upgrade_lists_references_that_differ_only_by_punctuation(): void
    {
        $staff = $this->admin();
        $first = $this->order();
        $second = $this->order();
        $this->confirmWithPreviousRelease($first, 'QA-ADMINA-MUT-0001', $staff);
        $this->confirmWithPreviousRelease($second, 'QA.ADMINA.MUT.0001', $staff);
        Log::spy();

        $this->upgradePunctuation();

        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => str_contains($message, 'more than one order')
            && $context['conflicts'] === [$second->id => $first->id]);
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
            ->assertNotified('Bukti transfer belum disetujui.');

        $this->assertStillUnpaid($second);
    }

    /** Approving a proof of an order cancelled or paid meanwhile is refused anyway: the page offers only to close it. */
    public function test_a_pending_proof_of_a_closed_order_can_only_be_closed(): void
    {
        $open = $this->proof($this->order(), UploadedFile::fake()->image('bukti-1.jpg'));
        $closed = $this->proof($this->order(), UploadedFile::fake()->image('bukti-2.jpg', 20, 20));
        $closed->order->forceFill(['status' => OrderStatus::Cancelled, 'payment_status' => PaymentStatus::Voided])->save();

        Livewire::actingAs($this->admin())->test(ManualPaymentProofs::class)
            ->assertTableActionVisible('approveProof', $open)
            ->assertTableActionHidden('approveProof', $closed)
            ->assertTableActionVisible('rejectProof', $closed)
            ->assertSee('Pesanan sudah tidak menunggu pembayaran. Tutup dengan Tolak.');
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

    /** @return array<string, array{string, string, string}> */
    public static function sameTransfer(): array
    {
        return [
            'same mutation reference' => ['MUTASI-BCA-777', 'MUTASI-BCA-777', 'different screenshots'],
            'same screenshot' => ['MUTASI-BCA-777', 'MUTASI-BCA-778', 'same screenshot'],
            'same mutation reference, other punctuation' => ['QA-ADMINA-MUT-0001', 'QA.ADMINA.MUT.0001', 'different screenshots'],
        ];
    }

    /**
     * Two staff approve one transfer on two orders at the same moment: the
     * other approval commits after this one looked for a match and before it
     * captured. Only one order may come out paid.
     */
    #[DataProvider('sameTransfer')]
    public function test_two_concurrent_approvals_of_one_transfer_settle_one_order(string $referenceA, string $referenceB, string $files): void
    {
        $staff = $this->admin();
        $verify = resolve(VerifyPaymentProof::class);
        $screenshot = UploadedFile::fake()->image('bukti.jpg');
        $proofA = $this->proof($this->order(), $screenshot);
        $proofB = $this->proof($this->order(), $files === 'same screenshot' ? $screenshot : UploadedFile::fake()->image('lain.jpg', 20, 20));

        $this->interleave(static fn () => $verify->approve($proofA, $staff, 150000, $referenceA));
        try {
            $verify->approve($proofB, $staff, 150000, $referenceB);
        } catch (RuntimeException) {
        }

        $this->assertOnePaid($proofA->order, $proofB->order);
    }

    public function test_order_page_mark_paid_and_a_concurrent_proof_approval_settle_one_order(): void
    {
        $staff = $this->admin();
        $proofA = $this->proof($this->order(), UploadedFile::fake()->image('bukti.jpg'));
        $orderB = $this->order();

        $this->interleave(static fn () => resolve(VerifyPaymentProof::class)->approve($proofA, $staff, 150000, 'MUTASI-BCA-777'));
        Livewire::actingAs($staff)->test(OrderDetail::class, ['order' => $orderB])
            ->callAction('markPaid', data: ['verified_amount' => 150000, 'bank_reference' => 'MUTASI-BCA-777']);

        $this->assertOnePaid($proofA->order, $orderB);
    }

    /** @return array<string, array{string|null}> */
    public static function notABankReference(): array
    {
        return [
            'left blank' => [null],
            'spaces' => ['   '],
            'order page default' => ['manual-{number}'],
            'proof default' => ['proof-{proof}-{number}'],
            'the order number' => ['{number}'],
            'the order number without punctuation' => ['{bare}'],
            'proof default with dots' => ['proof.{proof}.{number}'],
            'order page default without punctuation' => ['manual{bare}'],
            'a placeholder' => ['ok'],
        ];
    }

    /**
     * A blank or generated reference matches no bank mutation, so two
     * screenshots of one transfer settled two orders under two references.
     */
    #[DataProvider('notABankReference')]
    public function test_approval_needs_the_reference_of_the_bank_mutation(?string $reference): void
    {
        $proof = $this->proof($this->order(), UploadedFile::fake()->image('bukti.jpg'));
        $reference = $reference === null ? null : strtr($reference, ['{number}' => $proof->order->number, '{bare}' => str_replace('-', '', $proof->order->number), '{proof}' => (string) $proof->id]);

        $this->assertRefused(
            fn () => resolve(VerifyPaymentProof::class)->approve($proof, $this->admin(), 150000, $reference),
            'Isi nomor referensi dari mutasi rekening',
        );
        $this->assertStillUnpaid($proof);
    }

    /**
     * An order renumbered by 2026_12_17_000100 keeps its original number in
     * sh_orders.renumbered_from: generated references built from that former
     * number must be rejected just like those built from the current number.
     */
    public function test_renumbered_orders_also_reject_their_former_number_as_a_bank_reference(): void
    {
        $original = 'ORD-20261217-000096';
        $order = $this->order();
        $order->forceFill([
            'number' => $original.'-'.$order->id,
            'renumbered_from' => $original,
        ])->save();
        $proof = $this->proof($order, UploadedFile::fake()->image('bukti-renumbered.jpg'));
        $staff = $this->admin();

        foreach ([
            $original,
            'manual-'.$original,
            'proof-'.$proof->id.'-'.$original,
            'cod-remit-'.$original,
            $order->number,
            'manual-'.$order->number,
        ] as $rejected) {
            $this->assertRefused(
                fn () => resolve(VerifyPaymentProof::class)->approve($proof, $staff, 150000, $rejected),
                'Isi nomor referensi dari mutasi rekening',
            );
            $this->assertStillUnpaid($proof);
        }

        resolve(VerifyPaymentProof::class)->approve($proof, $staff, 150000, 'MUTASI-BCA-RENUM-01');
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
    }

    public function test_every_staff_screen_needs_the_mutation_reference(): void
    {
        $staff = $this->admin();
        $queued = $this->proof($this->order(), UploadedFile::fake()->image('bukti-1.jpg'));
        $onOrderPage = $this->proof($this->order(), UploadedFile::fake()->image('bukti-2.jpg', 20, 20));
        $unpaid = $this->order();

        Livewire::actingAs($staff)->test(ManualPaymentProofs::class)
            ->callTableAction('approveProof', $queued, data: ['verified_amount' => 150000, 'bank_reference' => ''])
            ->assertHasTableActionErrors(['bank_reference' => 'required']);
        Livewire::actingAs($staff)->test(OrderFinanceOpsPanel::class, ['order' => $onOrderPage->order])
            ->call('approveProof', $onOrderPage->id)
            ->assertNotified('Bukti transfer belum disetujui.');
        Livewire::actingAs($staff)->test(OrderDetail::class, ['order' => $unpaid])
            ->callAction('markPaid', data: ['verified_amount' => 150000, 'bank_reference' => ''])
            ->assertHasActionErrors(['bank_reference' => 'required']);
        Livewire::actingAs($staff)->test(OrderDetail::class, ['order' => $unpaid])
            ->callAction('markPaid', data: ['verified_amount' => 150000, 'bank_reference' => 'manual-'.$unpaid->number])
            ->assertNotified('Gagal menandai pesanan lunas.');

        $this->assertStillUnpaid($queued);
        $this->assertStillUnpaid($onOrderPage);
        $this->assertSame(PaymentStatus::Pending, $unpaid->fresh()->payment_status);
        Livewire::actingAs($staff)->test(OrderFinanceOpsPanel::class, ['order' => $onOrderPage->order])
            ->set('proofBankRef', 'MUTASI-BCA-901')
            ->call('approveProof', $onOrderPage->id)
            ->assertNotified('Bukti transfer disetujui & order ditandai lunas.');
    }

    /**
     * Proofs stored before files were hashed: the upgrade hashes the files it
     * finds and records which transfers settled which order. No worker of the
     * previous release runs once it has, so staff confirm transfers right away.
     */
    public function test_a_file_that_settled_an_order_before_the_upgrade_cannot_settle_another(): void
    {
        $settled = $this->legacyProof($this->order(), 'screenshot-bytes', OrderPaymentProof::STATUS_APPROVED, 'MUTASI-LAMA-1');
        $sameFile = $this->legacyProof($this->order(), 'screenshot-bytes', OrderPaymentProof::STATUS_PENDING);
        $sameReference = $this->proof($this->order(), UploadedFile::fake()->image('baru.jpg'));

        $this->upgrade();

        $staff = $this->admin();
        $verify = resolve(VerifyPaymentProof::class);
        $this->assertRefused(
            static fn () => $verify->approve($sameFile, $staff, 150000, 'MUTASI-BARU-1'),
            'File bukti transfer yang sama sudah melunasi pesanan #'.$settled->order->number.'.',
        );
        $this->assertRefused(
            static fn () => $verify->approve($sameReference, $staff, 150000, 'mutasi-lama-1'),
            'Referensi mutasi mutasi-lama-1 sudah melunasi pesanan #'.$settled->order->number.'.',
        );
        $this->assertStillUnpaid($sameFile);
        $this->assertStillUnpaid($sameReference);

        $verify->approve($sameReference, $staff, 150000, 'MUTASI-BARU-2');

        $this->assertSame(PaymentStatus::Paid, $sameReference->order->fresh()->payment_status);
    }

    public function test_two_pending_proofs_stored_before_the_upgrade_settle_one_order(): void
    {
        $first = $this->legacyProof($this->order(), 'screenshot-bytes', OrderPaymentProof::STATUS_PENDING);
        $second = $this->legacyProof($this->order(), 'screenshot-bytes', OrderPaymentProof::STATUS_PENDING);
        $staff = $this->admin();
        $verify = resolve(VerifyPaymentProof::class);

        $verify->approve($first, $staff, 150000, 'MUTASI-1');

        $this->assertRefused(
            static fn () => $verify->approve($second, $staff, 150000, 'MUTASI-2'),
            'File bukti transfer yang sama sudah melunasi pesanan #'.$first->order->number.'.',
        );
        $this->assertStillUnpaid($second);
    }

    public function test_a_proof_whose_file_is_gone_is_not_approved_unchecked(): void
    {
        $proof = $this->legacyProof($this->order(), null, OrderPaymentProof::STATUS_PENDING);

        $this->assertRefused(
            fn () => resolve(VerifyPaymentProof::class)->approve($proof, $this->admin(), 150000, 'MUTASI-1'),
            'File bukti transfer #'.$proof->id.' tidak ditemukan',
        );
        $this->assertStillUnpaid($proof);
    }

    /**
     * A file the disk lists but cannot read has no digest: approval waits
     * until its bytes can be read, then hashes them.
     */
    public function test_a_proof_whose_file_cannot_be_read_is_not_approved_unchecked(): void
    {
        $proof = $this->legacyProof($this->order(), 'screenshot-bytes', OrderPaymentProof::STATUS_PENDING);
        $staff = $this->admin();
        $verify = resolve(VerifyPaymentProof::class);

        $this->whileUnreadable($proof, fn () => $this->assertRefused(
            static fn () => $verify->approve($proof, $staff, 150000, 'MUTASI-1'),
            'File bukti transfer #'.$proof->id.' tidak ditemukan',
        ));

        $this->assertStillUnpaid($proof);
        $this->assertNull($proof->fresh()->sha256);

        $verify->approve($proof, $staff, 150000, 'MUTASI-1');

        $this->assertSame(hash('sha256', 'screenshot-bytes'), $proof->fresh()->sha256);
    }

    /** An uploaded proof already carries its digest; approval still reads the bytes it is about to accept. */
    public function test_an_uploaded_proof_whose_file_cannot_be_read_is_not_approved(): void
    {
        $proof = $this->proof($this->order(), UploadedFile::fake()->image('bukti.jpg'));
        $this->assertNotNull($proof->sha256);
        $staff = $this->admin();
        $verify = resolve(VerifyPaymentProof::class);

        $this->whileUnreadable($proof, fn () => $this->assertRefused(
            static fn () => $verify->approve($proof, $staff, 150000, 'MUTASI-1'),
            'File bukti transfer #'.$proof->id.' tidak ditemukan',
        ));

        $this->assertStillUnpaid($proof);
        $this->assertSame(0, PaymentTransaction::query()->where('type', TransactionType::Capture)->count());

        $verify->approve($proof, $staff, 150000, 'MUTASI-1');

        $this->assertSame(PaymentStatus::Paid, $proof->order->fresh()->payment_status);
    }

    public function test_the_upgrade_hashes_an_unreadable_proof_once_it_can_read_it(): void
    {
        $settled = $this->legacyProof($this->order(), 'screenshot-bytes', OrderPaymentProof::STATUS_APPROVED, 'MUTASI-LAMA-1');
        Log::spy();

        $this->whileUnreadable($settled, fn () => $this->upgrade());

        $this->assertNull($settled->fresh()->sha256);
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => str_contains($message, 'file')
            && $context['proof_ids'] === [$settled->id]);

        $this->upgrade();

        $this->assertRefused(
            fn () => resolve(VerifyPaymentProof::class)->approve($this->legacyProof($this->order(), 'screenshot-bytes', OrderPaymentProof::STATUS_PENDING), $this->admin(), 150000, 'MUTASI-BARU-1'),
            'File bukti transfer yang sama sudah melunasi pesanan #'.$settled->order->number.'.',
        );
    }

    public function test_the_upgrade_lists_what_it_cannot_reconcile(): void
    {
        $gone = $this->legacyProof($this->order(), null, OrderPaymentProof::STATUS_APPROVED, 'MUTASI-LAMA-1');
        $first = $this->legacyProof($this->order(), 'a', OrderPaymentProof::STATUS_APPROVED, 'MUTASI-GANDA');
        $twice = $this->legacyProof($this->order(), 'b', OrderPaymentProof::STATUS_APPROVED, 'mutasi-ganda');
        Log::spy();

        $this->upgrade();

        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => str_contains($message, 'file')
            && $context['proof_ids'] === [$gone->id]);
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => str_contains($message, 'reference')
            && $context['conflicts'] === [$twice->order_id => $first->order_id]);
    }

    /**
     * Shopper keeps a payment transaction when its order is deleted, without
     * the order. The upgrade still claims its reference and logs it for
     * finance, and running it again changes nothing.
     */
    public function test_the_upgrade_claims_a_capture_whose_order_was_deleted(): void
    {
        $staff = $this->admin();
        $orphan = PaymentTransaction::query()->create([
            'order_id' => null,
            'driver' => 'manual',
            'type' => TransactionType::Capture,
            'status' => TransactionStatus::Success,
            'amount' => 150000,
            'currency_code' => 'IDR',
            'reference' => 'MUTASI-YATIM-1',
            'metadata' => ['verified_by' => $staff->id],
        ]);
        $settled = $this->order();
        $this->confirmWithOldCode($settled, 'MUTASI-LAMA-7', ['verified_by' => $staff->id], initiate: false);
        Log::spy();

        $this->upgrade();
        $this->upgrade();

        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => str_contains($message, 'without an order')
            && $context['transaction_ids'] === [$orphan->id]);
        Log::shouldNotHaveReceived('warning', static fn (string $message): bool => str_contains($message, 'more than one order'));
        $this->assertRefused(
            fn () => resolve(VerifyPaymentProof::class)->approve($this->proof($this->order(), UploadedFile::fake()->image('c.jpg')), $staff, 150000, 'MUTASI-LAMA-7'),
            'Referensi mutasi MUTASI-LAMA-7 sudah melunasi pesanan #'.$settled->number.'.',
        );
        $this->assertRefused(
            fn () => resolve(VerifyPaymentProof::class)->approve($this->proof($this->order(), UploadedFile::fake()->image('d.jpg', 20, 20)), $staff, 150000, 'mutasi-yatim-1'),
            'Referensi mutasi mutasi-yatim-1 sudah melunasi pesanan yang sudah dihapus.',
        );
        $this->assertSame(1, PaymentTransaction::query()->where('reference', 'MUTASI-YATIM-1')->count());
    }

    public function test_a_claim_outlives_the_order_that_made_it(): void
    {
        $staff = $this->admin();
        $verify = resolve(VerifyPaymentProof::class);
        $settled = $this->proof($this->order(), UploadedFile::fake()->image('bukti-1.jpg'));
        $verify->approve($settled, $staff, 150000, 'MUTASI-BCA-901');

        $settled->order->forceDelete();

        $this->assertRefused(
            fn () => $verify->approve($this->proof($this->order(), UploadedFile::fake()->image('bukti-2.jpg', 20, 20)), $staff, 150000, 'MUTASI-BCA-901'),
            'Referensi mutasi MUTASI-BCA-901 sudah melunasi pesanan yang sudah dihapus.',
        );
    }

    /**
     * A COD remittance is what its capture recorded, not what the order's
     * payment method says today: staff can edit a method after the money
     * came in.
     */
    public function test_the_upgrade_tells_a_cod_remittance_from_a_transfer_by_its_capture(): void
    {
        $staff = $this->admin();
        $bank = PaymentMethod::factory()->create(['driver' => 'manual', 'slug' => 'transfer-mandiri', 'is_enabled' => true]);
        $transfer = $this->order();
        $transfer->update(['payment_method_id' => $bank->id]);
        $this->confirmWithOldCode($transfer, 'MUTASI-BCA-555', ['verified_by' => $staff->id], initiate: false);
        $bank->update(['metadata' => ['payment_type' => 'cod']]);
        $cod = PaymentMethod::factory()->create(['driver' => 'manual', 'slug' => 'cod', 'is_enabled' => true]);
        foreach ([$this->order(), $this->order()] as $order) {
            $order->update(['payment_method_id' => $cod->id]);
            resolve(RemitCodOrder::class)->handle($order->fresh(), $staff, 'SETORAN-JNE-0112');
        }
        Log::spy();

        $this->upgrade();

        Log::shouldNotHaveReceived('warning');
        $this->assertRefused(
            fn () => resolve(VerifyPaymentProof::class)->approve($this->proof($this->order(), UploadedFile::fake()->image('d.jpg')), $staff, 150000, 'MUTASI-BCA-555'),
            'Referensi mutasi MUTASI-BCA-555 sudah melunasi pesanan #'.$transfer->number.'.',
        );
    }

    /**
     * Checkout can open the transfer under its own reference; staff who
     * confirmed that same reference promoted the opening transaction, which
     * carries no verifier. The upgrade still claims it, through an approved
     * proof or the order page alike.
     */
    public function test_the_upgrade_claims_a_transfer_confirmed_against_the_checkout_reference(): void
    {
        $staff = $this->admin();
        $viaProof = $this->order();
        $proof = $this->legacyProof($viaProof, 'bukti-lama', OrderPaymentProof::STATUS_PENDING);
        $this->confirmWithOldCode($viaProof, 'BCA-INIT-2357', ['verified_by' => $staff->id, 'proof_id' => $proof->id]);
        $proof->update(['status' => OrderPaymentProof::STATUS_APPROVED, 'verified_by' => $staff->id, 'payment_transaction_id' => PaymentTransaction::query()->where('order_id', $viaProof->id)->value('id')]);
        $viaOrderPage = $this->order();
        $this->confirmWithOldCode($viaOrderPage, 'BCA-INIT-4680', ['verified_by' => $staff->id]);

        $this->upgrade();

        $verify = resolve(VerifyPaymentProof::class);
        $this->assertRefused(
            fn () => $verify->approve($this->proof($this->order(), UploadedFile::fake()->image('a.jpg')), $staff, 150000, 'bca-init-2357'),
            'Referensi mutasi bca-init-2357 sudah melunasi pesanan #'.$viaProof->number.'.',
        );
        $this->assertRefused(
            fn () => $verify->approve($this->proof($this->order(), UploadedFile::fake()->image('b.jpg', 20, 20)), $staff, 150000, 'BCA-INIT-4680'),
            'Referensi mutasi BCA-INIT-4680 sudah melunasi pesanan #'.$viaOrderPage->number.'.',
        );
    }

    /**
     * The old order page took references up to the column's 255 characters.
     * Two that share their first 191 are still two transfers.
     */
    public function test_the_upgrade_keeps_long_references_apart(): void
    {
        $prefix = str_repeat('MUTASI-BCA-', 20);
        $staff = $this->admin();
        $this->confirmWithOldCode($this->order(), $prefix.'-A', ['verified_by' => $staff->id], initiate: false);
        $this->confirmWithOldCode($this->order(), $prefix.'-B', ['verified_by' => $staff->id], initiate: false);
        Log::spy();

        $this->upgrade();

        Log::shouldNotHaveReceived('warning');
    }

    public function test_a_reference_longer_than_a_bank_mutation_is_refused_on_every_screen(): void
    {
        $staff = $this->admin();
        $queued = $this->proof($this->order(), UploadedFile::fake()->image('bukti-1.jpg'));
        $onOrderPage = $this->proof($this->order(), UploadedFile::fake()->image('bukti-2.jpg', 20, 20));
        $tooLong = 'MUTASI-'.str_repeat('9', 114);

        $this->assertRefused(
            static fn () => resolve(VerifyPaymentProof::class)->approve($queued, $staff, 150000, $tooLong),
            'Nomor referensi mutasi paling panjang 120 karakter.',
        );
        Livewire::actingAs($staff)->test(OrderFinanceOpsPanel::class, ['order' => $onOrderPage->order])
            ->set('proofBankRef', $tooLong)
            ->call('approveProof', $onOrderPage->id)
            ->assertNotified('Bukti transfer belum disetujui.');

        $this->assertStillUnpaid($queued);
        $this->assertStillUnpaid($onOrderPage);
    }

    public function test_one_cod_remittance_still_settles_many_orders(): void
    {
        $staff = $this->admin();
        $cod = PaymentMethod::factory()->create(['driver' => 'manual', 'slug' => 'cod', 'is_enabled' => true]);
        $orders = [$this->order(), $this->order()];

        foreach ($orders as $order) {
            $order->update(['payment_method_id' => $cod->id]);
            resolve(RemitCodOrder::class)->handle($order->fresh(), $staff, 'SETORAN-JNE-0112');
        }

        $this->assertSame([PaymentStatus::Paid, PaymentStatus::Paid], [$orders[0]->fresh()->payment_status, $orders[1]->fresh()->payment_status]);
    }

    /**
     * Runs $other once inside the approval under test, just before that
     * approval writes its capture: another staff member's approval that
     * commits in that window.
     */
    private function interleave(callable $other): void
    {
        $ran = false;
        PaymentTransaction::creating(static function () use (&$ran, $other): void {
            if ($ran) {
                return;
            }
            $ran = true;

            try {
                $other();
            } catch (RuntimeException) {
            }
        });
    }

    private function assertOnePaid(Order $a, Order $b): void
    {
        $paid = array_filter([$a, $b], static fn (Order $order): bool => $order->fresh()->payment_status === PaymentStatus::Paid);

        $this->assertCount(1, $paid, 'One transfer paid two orders.');
        $this->assertSame(1, PaymentTransaction::query()->where('type', TransactionType::Capture)->count());
    }

    /**
     * A staff confirmation the code before payment claims wrote: through
     * MarkOrderPaid alone, after checkout opened the transfer under the
     * same reference unless $initiate is false.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function confirmWithOldCode(Order $order, string $reference, array $metadata, bool $initiate = true): void
    {
        if ($initiate) {
            PaymentTransaction::query()->create([
                'order_id' => $order->id,
                'payment_method_id' => $order->payment_method_id,
                'driver' => 'manual',
                'type' => TransactionType::Initiate,
                'status' => TransactionStatus::Pending,
                'amount' => 150000,
                'currency_code' => 'IDR',
                'reference' => $reference,
                'metadata' => ['payment_reference' => $reference],
            ]);
        }

        $this->assertSame(MarkOrderPaid::HANDLED, resolve(MarkOrderPaid::class)->handle($order, 'manual', $reference, 150000, transactionMetadata: $metadata));
    }

    /** A transfer the release before punctuation stopped counting confirmed: it claimed the reference with only spaces dropped. */
    private function confirmWithPreviousRelease(Order $order, string $reference, User $staff): void
    {
        $this->confirmWithOldCode($order, $reference, ['verified_by' => $staff->id], initiate: false);
        DB::table('payment_claims')->insert([
            'kind' => 'bank_reference',
            'value' => hash('sha256', mb_strtoupper((string) preg_replace('/\s+/u', '', $reference))),
            'order_id' => $order->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** A proof stored before files were hashed; null bytes = its file is gone. */
    private function legacyProof(Order $order, ?string $bytes, string $status, ?string $reference = null): OrderPaymentProof
    {
        $path = 'payment-proofs/'.$order->id.'/'.uniqid().'.jpg';
        if ($bytes !== null) {
            Storage::disk('local')->put($path, $bytes);
        }

        $proof = OrderPaymentProof::query()->create([
            'order_id' => $order->id,
            'disk' => 'local',
            'path' => $path,
            'original_name' => 'bukti.jpg',
            'mime_type' => 'image/jpeg',
            'size' => strlen((string) $bytes),
            'transfer_amount' => 150000,
            'status' => $status,
        ]);

        if ($status === OrderPaymentProof::STATUS_APPROVED) {
            $capture = PaymentTransaction::query()->create([
                'order_id' => $order->id,
                'driver' => 'manual',
                'type' => TransactionType::Capture,
                'status' => TransactionStatus::Success,
                'amount' => 150000,
                'currency_code' => 'IDR',
                'reference' => $reference,
                'metadata' => ['verified_by' => 1, 'proof_id' => $proof->id],
            ]);
            $proof->update(['payment_transaction_id' => $capture->id]);
            $order->update(['payment_status' => PaymentStatus::Paid, 'status' => OrderStatus::Processing]);
        }

        return $proof;
    }

    /** Runs $while with the proof's file still listed on the disk but unreadable, as after a broken permission. */
    private function whileUnreadable(OrderPaymentProof $proof, callable $while): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root reads a file without read permission.');
        }

        $file = Storage::disk('local')->path($proof->path);
        chmod($file, 0000);

        try {
            $this->assertTrue(Storage::disk('local')->exists($proof->path));
            $this->assertNull(Storage::disk('local')->get($proof->path));
            $while();
        } finally {
            chmod($file, 0644);
        }
    }

    /** The deploy: every web and queue worker stopped, then migrate. */
    private function upgrade(): void
    {
        (require database_path('migrations/2026_12_12_000200_create_payment_claims_table.php'))->up();
    }

    /** Deployed beside the previous release: no worker stopped. */
    private function upgradePunctuation(): void
    {
        (require database_path('migrations/2026_12_25_000100_claim_bank_references_without_punctuation.php'))->up();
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
