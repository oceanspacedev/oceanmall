<?php

declare(strict_types=1);

namespace App\Integrations\Komerce\Actions\Payment;

use App\Actions\Orders\MarkOrderPaid;
use App\Actions\Orders\RecordPaymentDispute;
use App\Integrations\Komerce\Exceptions\KomercePaidAfterCancellation;
use App\Integrations\Komerce\Payment\KomerceDriver;
use App\Integrations\Komerce\Support\KomercePaymentAmount;
use App\Integrations\Komerce\Support\KomercePaymentLookupContext;
use App\Integrations\Komerce\Support\KomercePaymentProvider;
use App\Models\PaymentDispute;
use RuntimeException;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Payment\DataTransferObjects\PaymentResult;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Facades\Payment;
use Shopper\Payment\Models\PaymentTransaction;
use Throwable;

/**
 * Komerce side of a payment confirmation: find the order for a Komerce /
 * QRISLY payment id, verify the status with Komerce, alert on money received
 * for a cancelled order, then hand over to the provider-neutral MarkOrderPaid
 * (which fires Shopper's OrderPaid).
 *
 * Shipping is never called from here: provider shipments react to OrderPaid
 * (FulfillShipmentsOnOrderPaid), and paid shipments still without an AWB
 * (e.g. a dispatch that failed before a webhook retry) are swept by the
 * generic shipping:fulfill-paid schedule.
 */
final class MarkOrderPaidFromKomerce
{
    public function __construct(
        private readonly MarkOrderPaid $markOrderPaid,
        private readonly KomercePaymentLookupContext $lookupContext,
    ) {}

    /**
     * @param  'payment_api'|'qrisly'|null  $provider  Null = auto-detect from transaction/order metadata.
     */
    public function handle(
        string $paymentId,
        ?string $provider = null,
        ?Order $knownOrder = null,
        bool $verifyEvenIfUnentitled = false,
    ): string {
        $transaction = PaymentTransaction::query()
            ->where('driver', 'komerce')
            ->where('reference', $paymentId)
            ->when($knownOrder instanceof Order, fn ($query) => $query->where('order_id', $knownOrder->id))
            ->first();

        $order = $transaction
            ? Order::query()->find($transaction->order_id)
            : ($knownOrder ?? $this->findOrderByPaymentReference($paymentId));

        if (! $transaction && ! $order) {
            return 'no_transaction';
        }

        if (! $order) {
            return 'no_order';
        }

        $provider ??= $this->resolveProvider($transaction, $order);

        if ($this->isTerminallyCancelled($order)) {
            return $this->handleCancelledOrder($order, $paymentId, $provider, $transaction, $verifyEvenIfUnentitled);
        }

        if (MarkOrderPaid::holdsCapture($order)) {
            return $this->recordDoublePayment($order, $paymentId, $provider, $transaction, $verifyEvenIfUnentitled)
                ?? 'already_processed';
        }

        $retrieved = $this->retrieve($paymentId, $provider, $verifyEvenIfUnentitled);

        if (! $retrieved instanceof PaymentResult) {
            return 'lookup_failed';
        }

        if ($retrieved->status !== 'captured') {
            return 'not_paid';
        }

        $remotePayment = is_array($retrieved->data['raw_response'] ?? null)
            ? $retrieved->data['raw_response']
            : [];

        $paid = $retrieved->amount;
        if ($paid === null) {
            return 'lookup_failed';
        }

        $total = (int) $order->price_amount;
        $expected = $total;
        $matches = $paid === $total;
        if ($provider === 'qrisly') {
            // A retry can leave several QRs payable. Only this transaction
            // records the QR's final amount. Older rows may lack it.
            $metadata = KomercePaymentProvider::decodeMetadata($transaction?->metadata);
            $response = KomercePaymentProvider::decodeMetadata($metadata['komerce_response'] ?? null);
            $generated = KomercePaymentAmount::fromGeneratedQr($response);
            $expected = $generated ?? $total;
            $matches = $paid >= $total && $paid - $total <= KomerceDriver::QRISLY_UNIQUE_CODE_MAX
                && ($generated === null || $paid === $generated);
        }

        $status = MarkOrderPaid::AMOUNT_MISMATCH;
        if ($matches) {
            $status = $this->markOrderPaid->handle(
                order: $order,
                driver: KomerceDriver::CODE,
                reference: $transaction instanceof PaymentTransaction ? (string) $transaction->reference : $paymentId,
                confirmedAmount: $paid,
                amountTolerance: $paid - $total,
                transactionMetadata: [
                    'komerce_payment_ref' => $paymentId,
                    'komerce_provider' => $provider,
                    'komerce_status' => 'PAID',
                ],
            );
        }

        if ($status === MarkOrderPaid::AMOUNT_MISMATCH) {
            report(new RuntimeException(sprintf(
                'Komerce payment amount mismatch for order %s (payment %s).',
                $order->number,
                $paymentId,
            )));

            $dispute = resolve(RecordPaymentDispute::class)->handle(
                order: $order,
                driver: KomerceDriver::CODE,
                type: PaymentDispute::TYPE_AMOUNT_MISMATCH,
                reference: $paymentId,
                amount: $paid,
                expectedAmount: $expected,
                currencyCode: (string) $order->currency_code,
                reason: 'Nominal pembayaran Komerce tidak cocok dengan total tagihan.',
                payload: $remotePayment,
            );

            throw_if($dispute === null, RuntimeException::class, 'Could not record payment amount mismatch.');

            return 'amount_mismatch';
        }

        if ($status === MarkOrderPaid::CANCELLED_ORDER) {
            // Closure includes a full refund. Classify the verified charge
            // against the current capture, just as on a later redelivery.
            return $this->handleCancelledOrder($order->refresh(), $paymentId, $provider, $transaction, $verifyEvenIfUnentitled, $remotePayment);
        }

        if ($status === MarkOrderPaid::ALREADY_PROCESSED) {
            // Paid meanwhile: a repeat of this payment's callback, or another
            // payment of the order (both QRs of a "pay again") that won the lock.
            $this->recordDoublePayment($order->refresh(), $paymentId, $provider, $transaction, $verifyEvenIfUnentitled, $remotePayment);
        }

        return $status;
    }

    /**
     * Komerce stops calling back once answered, so money it took for a
     * payment that is not this order's capture (the order was paid through
     * another one) is recorded as a double payment for a human to refund.
     *
     * @param  array<string, mixed>|null  $capturedPayment  the read-back, when it already said captured
     */
    private function recordDoublePayment(
        Order $order,
        string $paymentId,
        string $provider,
        ?PaymentTransaction $transaction,
        bool $verifyEvenIfUnentitled,
        ?array $capturedPayment = null,
    ): ?string {
        $capturedHere = PaymentTransaction::query()
            ->where('order_id', $order->id)
            ->where('driver', KomerceDriver::CODE)
            ->where('type', TransactionType::Capture)
            ->where('status', TransactionStatus::Success)
            ->where(static function ($q) use ($paymentId, $transaction): void {
                $q->where('reference', $paymentId);
                if ($transaction instanceof PaymentTransaction) {
                    $q->orWhere('id', $transaction->id);
                }
            })
            ->exists();

        if ($capturedHere) {
            return null;
        }

        if ($capturedPayment === null) {
            $retrieved = $this->retrieve($paymentId, $provider, $verifyEvenIfUnentitled);

            if (! $retrieved instanceof PaymentResult) {
                return 'lookup_failed';
            }

            if ($retrieved->status !== 'captured') {
                return $verifyEvenIfUnentitled ? 'not_paid' : null;
            }

            $capturedPayment = is_array($retrieved->data['raw_response'] ?? null) ? $retrieved->data['raw_response'] : [];
        }

        $dispute = resolve(RecordPaymentDispute::class)->handle(
            order: $order,
            driver: KomerceDriver::CODE,
            type: PaymentDispute::TYPE_DOUBLE_PAYMENT,
            reference: $paymentId,
            amount: KomercePaymentAmount::fromStatus($capturedPayment, $provider),
            expectedAmount: (int) $order->price_amount,
            currencyCode: (string) $order->currency_code,
            reason: 'Pembayaran Komerce kedua diterima untuk order yang sudah lunas.',
            payload: $capturedPayment,
        );

        throw_if($dispute === null, RuntimeException::class, 'Could not record second payment.');

        return null;
    }

    /**
     * A cancelled order is never revived, but money that still reaches Komerce
     * afterwards (late VA transfer, QRIS without a remote cancel) has to be
     * refunded by a human — so verify it and raise a critical alert. An order
     * that was paid before it was cancelled keeps its capture; any other
     * payment of it is a double payment.
     */
    private function handleCancelledOrder(
        Order $order,
        string $paymentId,
        string $provider,
        ?PaymentTransaction $transaction,
        bool $verifyEvenIfUnentitled = false,
        ?array $capturedPayment = null,
    ): string {
        if (in_array($order->payment_status, [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded, PaymentStatus::Refunded], true)) {
            return $this->recordDoublePayment($order, $paymentId, $provider, $transaction, $verifyEvenIfUnentitled, $capturedPayment)
                ?? 'cancelled_order';
        }

        if ($capturedPayment === null) {
            $retrieved = $this->retrieve($paymentId, $provider, $verifyEvenIfUnentitled);
            if (! $retrieved instanceof PaymentResult) {
                return 'lookup_failed';
            }
            if ($retrieved->status !== 'captured') {
                return $verifyEvenIfUnentitled ? 'not_paid' : 'cancelled_order';
            }
            $capturedPayment = (array) ($retrieved->data['raw_response'] ?? []);
        }

        $this->alertPaidAfterCancellation($order, $paymentId, $provider, $capturedPayment);

        return 'paid_after_cancel';
    }

    /**
     * @param  array<string, mixed>  $capturedPayment  the verified read-back: its amount, or null, is recorded, never the order total
     */
    private function alertPaidAfterCancellation(Order $order, string $paymentId, string $provider, array $capturedPayment): void
    {
        report(new KomercePaidAfterCancellation($order->number, $paymentId, $provider));

        $dispute = resolve(RecordPaymentDispute::class)->handle(
            order: $order,
            driver: KomerceDriver::CODE,
            type: PaymentDispute::TYPE_PAID_AFTER_CANCELLATION,
            reference: $paymentId,
            amount: KomercePaymentAmount::fromStatus($capturedPayment, $provider),
            expectedAmount: (int) $order->price_amount,
            currencyCode: (string) $order->currency_code,
            reason: "Dana Komerce ({$provider}) masuk setelah pesanan dibatalkan.",
            payload: $capturedPayment,
        );
        throw_if($dispute === null, RuntimeException::class, 'Could not record late payment.');
    }

    private function retrieve(string $paymentId, string $provider, bool $verifyEvenIfUnentitled = false): ?PaymentResult
    {
        $this->lookupContext->setProvider($provider);
        $this->lookupContext->setAllowUnentitled($verifyEvenIfUnentitled);

        try {
            return Payment::driver('komerce')->retrievePayment($paymentId);
        } catch (Throwable) {
            return null;
        } finally {
            $this->lookupContext->clear();
        }
    }

    private function isTerminallyCancelled(Order $order): bool
    {
        return MarkOrderPaid::isClosed($order);
    }

    private function findOrderByPaymentReference(string $paymentId): ?Order
    {
        return Order::query()
            ->where(function ($query) use ($paymentId): void {
                $query->where('metadata->komerce_payment_ref', $paymentId)
                    ->orWhere('metadata->komerce->payment_ref', $paymentId)
                    ->orWhere('metadata->komerce->qrisly_history_id', $paymentId);
            })
            ->first();
    }

    private function resolveProvider(?PaymentTransaction $transaction, Order $order): string
    {
        $fromTx = data_get(
            KomercePaymentProvider::decodeMetadata($transaction?->metadata),
            'komerce_provider',
        );

        if (is_string($fromTx) && trim($fromTx) !== '') {
            return strtolower(trim($fromTx));
        }

        return KomercePaymentProvider::resolve($order);
    }
}
