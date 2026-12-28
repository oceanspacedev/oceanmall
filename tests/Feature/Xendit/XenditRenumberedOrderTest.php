<?php

declare(strict_types=1);

namespace Tests\Feature\Xendit;

use App\Integrations\Xendit\Support\XenditOrderPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;
use Tests\Feature\Xendit\Concerns\FakesXendit;
use Tests\TestCase;

/**
 * Two checkouts once shared ORD-20261217-000096. The 2026_12_17_000100
 * migration left it to the first order and renumbered the second one
 * "{number}-{id}", keeping the old number in metadata.renumbered_from. The
 * invoices both orders took before were issued under the shared number, so
 * their external_ids are alike: an invoice pays the order it was created for
 * (its metadata.order_id), and never the other one.
 */
final class XenditRenumberedOrderTest extends TestCase
{
    use FakesXendit;
    use RefreshDatabase;

    private const string SHARED = 'ORD-20261217-000096';

    private Order $kept;

    private Order $renumbered;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureXendit();
        $this->fakeXenditApi();

        $this->kept = $this->xenditOrder('inv_kept', number: self::SHARED);
        $this->renumbered = $this->xenditOrder('inv_renumbered', number: 'ORD-BEFORE-UPGRADE');
        $metadata = json_decode((string) $this->renumbered->metadata, true);
        $metadata['xendit']['external_id'] = self::SHARED;
        $this->renumbered->forceFill([
            'number' => self::SHARED.'-'.$this->renumbered->id,
            'renumbered_from' => self::SHARED,
            'metadata' => json_encode($metadata),
        ])->save();
    }

    public function test_an_invoice_issued_before_the_order_was_renumbered_still_pays_it(): void
    {
        $this->paidInvoice('inv_renumbered', self::SHARED, $this->renumbered);

        $this->postXenditCallback(['id' => 'inv_renumbered', 'status' => 'PAID'])->assertOk()->assertJsonPath('status', 'handled');

        $this->assertSame(PaymentStatus::Paid, $this->renumbered->refresh()->payment_status);
        $this->assertSame(PaymentStatus::Pending, $this->kept->refresh()->payment_status);
    }

    public function test_an_unrecorded_retry_invoice_of_the_old_number_is_adopted_by_its_own_order(): void
    {
        // An attempt other than the id: "{number}-{id}" is the order's new number.
        $this->paidInvoice('inv_lost', self::SHARED.'-'.($this->renumbered->id + 1), $this->renumbered);

        $this->postXenditCallback(['id' => 'inv_lost', 'status' => 'PAID'])->assertOk()->assertJsonPath('status', 'handled');

        $this->assertSame(PaymentStatus::Paid, $this->renumbered->refresh()->payment_status);
        $this->assertSame(PaymentStatus::Pending, $this->kept->refresh()->payment_status);
    }

    /**
     * A transaction that names the wrong order (never written by the store;
     * the check that it cannot happen unseen) is refused both ways: the order
     * that kept the number has the external_id of the other order's invoice.
     */
    public function test_neither_order_takes_the_other_orders_invoice(): void
    {
        Exceptions::fake();
        $this->paidInvoice('inv_kept', self::SHARED, $this->kept);
        $this->paidInvoice('inv_renumbered', self::SHARED, $this->renumbered);
        $this->recordInvoice($this->renumbered, 'inv_kept');
        $this->recordInvoice($this->kept, 'inv_renumbered');

        $this->postXenditCallback(['id' => 'inv_kept', 'status' => 'PAID'])->assertOk()->assertJsonPath('status', 'foreign_invoice');
        $this->postXenditCallback(['id' => 'inv_renumbered', 'status' => 'PAID'])->assertOk()->assertJsonPath('status', 'foreign_invoice');

        $this->assertSame(PaymentStatus::Pending, $this->kept->refresh()->payment_status);
        $this->assertSame(PaymentStatus::Pending, $this->renumbered->refresh()->payment_status);
    }

    /**
     * Without metadata.order_id the old number names either order: such an
     * invoice is not this store's (every invoice it creates carries the id).
     */
    public function test_an_invoice_of_the_old_number_that_names_no_order_is_refused(): void
    {
        Exceptions::fake();
        $this->putXenditInvoice('inv_renumbered', ['external_id' => self::SHARED, 'status' => 'PAID', 'paid_amount' => 150000]);

        $this->postXenditCallback(['id' => 'inv_renumbered', 'status' => 'PAID'])->assertOk()->assertJsonPath('status', 'foreign_invoice');

        $this->assertSame(PaymentStatus::Pending, $this->renumbered->refresh()->payment_status);
    }

    /**
     * The renumbered order's new number ("{SHARED}-{id}") also matches the
     * retry external_id format of the original number ("{SHARED}-{attempt}").
     * Without metadata.order_id it must be refused; with metadata.order_id
     * naming this order it is accepted.
     */
    public function test_an_invoice_overlapping_the_old_numbers_retry_format_requires_order_id_metadata(): void
    {
        Exceptions::fake();
        $overlappingExternalId = self::SHARED.'-'.$this->renumbered->id;
        $this->putXenditInvoice('inv_renumbered', ['external_id' => $overlappingExternalId, 'status' => 'PAID', 'paid_amount' => 150000]);

        $this->postXenditCallback(['id' => 'inv_renumbered', 'status' => 'PAID'])->assertOk()->assertJsonPath('status', 'foreign_invoice');
        $this->assertSame(PaymentStatus::Pending, $this->renumbered->refresh()->payment_status);

        $this->paidInvoice('inv_renumbered', $overlappingExternalId, $this->renumbered);

        $this->postXenditCallback(['id' => 'inv_renumbered', 'status' => 'PAID'])->assertOk()->assertJsonPath('status', 'handled');
        $this->assertSame(PaymentStatus::Paid, $this->renumbered->refresh()->payment_status);
    }

    /**
     * Concurrent payment metadata writes (e.g. XenditOrderPayment::write()
     * saving a stale JSON snapshot) must never erase renumbered_from, because
     * renumbered_from lives in its own sh_orders column.
     */
    public function test_concurrent_payment_metadata_write_never_erases_renumbered_from(): void
    {
        $staleSnapshot = Order::query()->findOrFail($this->renumbered->id);
        XenditOrderPayment::write($staleSnapshot, ['status' => 'PENDING']);

        $fresh = $this->renumbered->fresh();
        $this->assertSame(self::SHARED, $fresh->renumbered_from);
        $this->assertTrue(XenditOrderPayment::belongsTo($fresh, [
            'external_id' => self::SHARED,
            'metadata' => ['order_id' => (string) $fresh->id],
        ]));
    }

    private function paidInvoice(string $id, string $externalId, Order $createdFor): void
    {
        $this->putXenditInvoice($id, [
            'external_id' => $externalId,
            'status' => 'PAID',
            'paid_amount' => 150000,
            'metadata' => ['order_id' => (string) $createdFor->id, 'order_number' => self::SHARED],
        ]);
    }

    private function recordInvoice(Order $order, string $invoiceId): void
    {
        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'payment_method_id' => $order->payment_method_id,
            'driver' => 'xendit',
            'type' => TransactionType::Initiate,
            'status' => TransactionStatus::Success,
            'amount' => 150000,
            'currency_code' => 'IDR',
            'reference' => $invoiceId,
        ]);
    }
}
