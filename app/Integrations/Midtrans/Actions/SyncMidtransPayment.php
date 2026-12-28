<?php

declare(strict_types=1);

namespace App\Integrations\Midtrans\Actions;

use App\Actions\Orders\MarkOrderPaid;
use App\Actions\Orders\RecordPaymentDispute;
use App\Integrations\Midtrans\Exceptions\MidtransPaymentNeedsReview;
use App\Integrations\Midtrans\Midtrans;
use App\Integrations\Midtrans\Services\MidtransClient;
use App\Integrations\Midtrans\Support\MidtransOrderState;
use App\Integrations\Midtrans\Support\MidtransTransactionStatus;
use App\Models\PaymentDispute;
use App\Payment\PaymentActions;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;
use Throwable;

/**
 * The one place a Midtrans payment changes an order. Used by the
 * notification webhook (one attempt), "check status" / expiry
 * (reconcile(): every attempt of the order) and retry.
 *
 * The status always comes from the Core API (GET /v2/{order_id}/status),
 * never from the notification body, and is applied idempotently:
 *
 * - paid (settlement / capture + fraud accept): amount and currency must
 *   match the order, then the provider-neutral MarkOrderPaid captures the
 *   attempt's transaction and fires Shopper's OrderPaid once;
 * - failed / cancelled: the attempt's transaction is marked failed; the
 *   order stays pending (the customer may pay again; orders:expire-unpaid
 *   cancels it after its expiry), as for Komerce's expired payments;
 * - pending / no transaction yet: nothing changes;
 * - money for a cancelled order, or a second attempt paid after the order
 *   was already paid: nothing is revived or double-applied; a critical
 *   MidtransPaymentNeedsReview is reported so a human refunds it.
 */
final readonly class SyncMidtransPayment
{
    public const HANDLED = 'handled';

    public const ALREADY_PROCESSED = 'already_processed';

    public const NOT_PAID = 'not_paid';

    public const FAILED = 'failed';

    public const AMOUNT_MISMATCH = 'amount_mismatch';

    public const LOOKUP_FAILED = 'lookup_failed';

    public const NO_ORDER = 'no_order';

    public const NO_ATTEMPT = 'no_attempt';

    public const CANCELLED_ORDER = 'cancelled_order';

    public const NEEDS_REVIEW = 'needs_review';

    public function __construct(
        private MidtransClient $client,
        private MarkOrderPaid $markOrderPaid,
    ) {}

    /**
     * Apply the current status of one attempt (a notification's order_id).
     */
    public function handle(string $midtransOrderId): string
    {
        $midtransOrderId = trim($midtransOrderId);
        $transaction = $this->transaction($midtransOrderId);
        $order = $transaction instanceof PaymentTransaction
            ? Order::query()->find($transaction->order_id)
            : $this->orderByNumber($midtransOrderId);

        if (! $order instanceof Order) {
            return self::NO_ORDER;
        }

        // An attempt of the other Midtrans environment: the same order_id
        // there is another payment, never this one's (no status call).
        if (! MidtransOrderState::attemptEnvironmentMatches($order, $transaction)) {
            return self::LOOKUP_FAILED;
        }

        return $this->settle($order, $midtransOrderId, $transaction);
    }

    /**
     * Pull every attempt of the order, newest first, and settle it when one
     * is paid.
     */
    public function reconcile(Order $order): string
    {
        $order->refresh();

        // The attempts live in the other Midtrans environment: this key
        // cannot read them, so nothing is known about their money.
        if (! MidtransOrderState::environmentMatches($order)) {
            return self::LOOKUP_FAILED;
        }
        $references = MidtransOrderState::transactions($order)
            ->pluck('reference')
            ->map(static fn (mixed $reference): string => (string) $reference)
            ->push((string) MidtransOrderState::currentOrderId($order))
            ->filter(static fn (string $reference): bool => $reference !== '')
            ->unique()
            ->values();

        if ($references->isEmpty()) {
            return $order->payment_status === PaymentStatus::Paid ? self::ALREADY_PROCESSED : self::NO_ATTEMPT;
        }

        $lookupFailed = false;
        $verdicts = [];

        foreach ($references as $reference) {
            $transaction = $this->transaction($reference);

            if (! MidtransOrderState::attemptEnvironmentMatches($order, $transaction)) {
                // A sandbox attempt holds no real money: once replaced in
                // production, ignore it so live attempts still reconcile,
                // retry, cancel and expire normally.
                if (Midtrans::environment() === 'production'
                    && MidtransOrderState::attemptEnvironment($order, $transaction) === 'sandbox') {
                    continue;
                }

                $lookupFailed = true;

                continue;
            }

            $verdict = $this->settle($order->refresh(), $reference, $transaction);

            if (in_array($verdict, [self::HANDLED, self::ALREADY_PROCESSED, self::AMOUNT_MISMATCH, self::NEEDS_REVIEW], true)) {
                return $verdict;
            }

            $lookupFailed = $lookupFailed || $verdict === self::LOOKUP_FAILED;
            $verdicts[] = $verdict;
        }

        if ($lookupFailed) {
            return self::LOOKUP_FAILED;
        }

        return in_array(self::NOT_PAID, $verdicts, true) ? self::NOT_PAID : ($verdicts[0] ?? self::NOT_PAID);
    }

    private function settle(Order $order, string $midtransOrderId, ?PaymentTransaction $transaction): string
    {
        // Duplicate notification for an attempt already captured: no API call.
        if ($order->payment_status === PaymentStatus::Paid
            && $transaction instanceof PaymentTransaction
            && $transaction->type === TransactionType::Capture
            && $transaction->status === TransactionStatus::Success) {
            return self::ALREADY_PROCESSED;
        }

        $status = $this->fetch($midtransOrderId);

        if ($status === null) {
            return self::LOOKUP_FAILED;
        }

        if (MarkOrderPaid::isClosed($order) || MarkOrderPaid::holdsCapture($order)) {
            // A concurrent duplicate of the notification that just paid the
            // order (its transaction row was read before that commit): this
            // very attempt is the captured one, nothing is extra.
            if ($status->isPaid()) {
                return $this->classifyVerifiedPayment($order, $midtransOrderId, $status);
            }

            return MarkOrderPaid::isClosed($order) ? self::CANCELLED_ORDER : self::ALREADY_PROCESSED;
        }

        if ($status->isClosedUnpaid()) {
            $this->recordClosedAttempt($order, $midtransOrderId, $status);

            return self::FAILED;
        }

        if (! $status->isPaid()) {
            return self::NOT_PAID;
        }

        if ($status->currency !== null && $status->currency !== strtoupper((string) $order->currency_code)) {
            report(new RuntimeException("Midtrans payment {$midtransOrderId} for order {$order->number} is in {$status->currency}, not {$order->currency_code}."));

            resolve(RecordPaymentDispute::class)->handle(
                order: $order,
                driver: Midtrans::CODE,
                type: PaymentDispute::TYPE_AMOUNT_MISMATCH,
                reference: $midtransOrderId,
                amount: $status->amount,
                expectedAmount: (int) $order->price_amount,
                currencyCode: $status->currency,
                reason: "Mata uang Midtrans {$status->currency} tidak sesuai dengan {$order->currency_code}.",
                payload: $status->raw,
            );

            return self::AMOUNT_MISMATCH;
        }

        $verdict = $this->markOrderPaid->handle(
            order: $order,
            driver: Midtrans::CODE,
            reference: $midtransOrderId,
            confirmedAmount: $status->amount ?? -1,
            transactionMetadata: $this->transactionMetadata($midtransOrderId, $status),
        );

        return match ($verdict) {
            MarkOrderPaid::HANDLED => $this->afterPaid($order, $midtransOrderId, $status),
            MarkOrderPaid::ALREADY_PROCESSED, MarkOrderPaid::CANCELLED_ORDER => $this->classifyVerifiedPayment($order->refresh(), $midtransOrderId, $status),
            MarkOrderPaid::AMOUNT_MISMATCH => $this->amountMismatch($order, $midtransOrderId, $status),
            default => self::NO_ORDER,
        };
    }

    private function afterPaid(Order $order, string $midtransOrderId, MidtransTransactionStatus $status): string
    {
        $transaction = $this->transaction($midtransOrderId);

        if ($transaction instanceof PaymentTransaction) {
            $metadata = is_array($transaction->metadata) ? $transaction->metadata : [];
            $transaction->forceFill(['metadata' => [...$metadata, ...$this->transactionMetadata($midtransOrderId, $status)]])->save();
        }

        MidtransOrderState::write($order, ['paid_order_id' => $midtransOrderId, 'payment_type' => $status->raw['payment_type'] ?? null]);

        return self::HANDLED;
    }

    private function amountMismatch(Order $order, string $midtransOrderId, MidtransTransactionStatus $status): string
    {
        report(new RuntimeException(sprintf(
            'Midtrans payment amount mismatch for order %s (attempt %s, paid %s, expected %d).',
            $order->number,
            $midtransOrderId,
            $status->amount === null ? 'unknown' : (string) $status->amount,
            (int) $order->price_amount,
        )));

        resolve(RecordPaymentDispute::class)->handle(
            order: $order,
            driver: Midtrans::CODE,
            type: PaymentDispute::TYPE_AMOUNT_MISMATCH,
            reference: $midtransOrderId,
            amount: $status->amount,
            expectedAmount: (int) $order->price_amount,
            currencyCode: (string) $order->currency_code,
            reason: 'Nominal pembayaran Midtrans tidak cocok dengan total tagihan.',
            payload: $status->raw,
        );

        return self::AMOUNT_MISMATCH;
    }

    /**
     * The dispute holds what Midtrans verified the customer paid (amount
     * null when gross_amount is missing), never the order total.
     */
    private function classifyVerifiedPayment(Order $order, string $midtransOrderId, MidtransTransactionStatus $status): string
    {
        if (MarkOrderPaid::capturedReference($order, Midtrans::CODE, $midtransOrderId)) {
            return MarkOrderPaid::isClosed($order) ? self::CANCELLED_ORDER : self::ALREADY_PROCESSED;
        }

        $double = MarkOrderPaid::holdsCapture($order) || $order->payment_status === PaymentStatus::Refunded;
        $reason = $double ? 'a second attempt was paid after the order was already paid' : 'paid after the order was cancelled';
        report(new MidtransPaymentNeedsReview((string) $order->number, $midtransOrderId, $reason));

        $dispute = resolve(RecordPaymentDispute::class)->handle(
            order: $order,
            driver: Midtrans::CODE,
            type: $double ? PaymentDispute::TYPE_DOUBLE_PAYMENT : PaymentDispute::TYPE_PAID_AFTER_CANCELLATION,
            reference: $midtransOrderId,
            amount: $status->amount,
            expectedAmount: (int) $order->price_amount,
            currencyCode: $status->currency ?? (string) $order->currency_code,
            reason: $reason,
            payload: $status->raw,
        );
        throw_if($dispute === null, RuntimeException::class, 'Could not record verified Midtrans payment dispute.');

        return self::NEEDS_REVIEW;
    }

    private function recordClosedAttempt(Order $order, string $midtransOrderId, MidtransTransactionStatus $status): void
    {
        $transaction = $this->transaction($midtransOrderId);

        if (! $transaction instanceof PaymentTransaction || $transaction->type === TransactionType::Capture) {
            return;
        }

        $metadata = is_array($transaction->metadata) ? $transaction->metadata : [];

        $transaction->forceFill([
            'status' => TransactionStatus::Failed,
            'metadata' => [...$metadata, 'transaction_status' => $status->transactionStatus, 'fraud_status' => $status->fraudStatus],
        ])->save();
    }

    private function fetch(string $midtransOrderId): ?MidtransTransactionStatus
    {
        try {
            return MidtransTransactionStatus::fromResponse($this->client->status($midtransOrderId));
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private function transaction(string $midtransOrderId): ?PaymentTransaction
    {
        if ($midtransOrderId === '') {
            return null;
        }

        // MySQL's default collation compares reference case-insensitively:
        // verify an exact match in PHP so "Ord-Case~2" never selects a
        // transaction stored for "ORD-CASE~2" and bypasses wasShared().
        return PaymentTransaction::query()
            ->where('driver', Midtrans::CODE)
            ->where('reference', $midtransOrderId)
            ->latest('id')
            ->get()
            ->first(static fn (PaymentTransaction $transaction): bool => (string) $transaction->reference === $midtransOrderId);
    }

    /**
     * Fallback for an attempt whose transaction row is missing: the order
     * number the id was derived from, and only for a Midtrans order.
     *
     * Not for a number two orders shared until the 2026_12_17_000100
     * migration renumbered the later one: both orders' attempts were derived
     * from it, so it names neither for sure.
     */
    private function orderByNumber(string $midtransOrderId): ?Order
    {
        $number = MidtransOrderState::orderNumberOf($midtransOrderId);

        if ($number === '') {
            return null;
        }

        $order = Order::query()->where('number', $number)->first();

        if (! $order instanceof Order || (string) $order->number !== $number) {
            if (self::wasShared($number)) {
                report(new RuntimeException("Midtrans attempt {$midtransOrderId} has no transaction row and its order number {$number} was shared by two orders: match it to its order by hand."));
            }

            return null;
        }

        // Check competing current numbers BEFORE historical renumbered_from:
        // migration updates `number` and `renumbered_from` in one atomic UPDATE,
        // so checking current numbers first and renumbered_from second can never
        // miss a duplicate being renumbered concurrently under READ COMMITTED.
        if (self::otherOrderNormalizesTo($order, $number)) {
            report(new RuntimeException("Midtrans attempt {$midtransOrderId} has no transaction row and its normalized order number {$number} matches another order: match it to its order by hand."));

            return null;
        }

        if (self::wasShared($number)) {
            report(new RuntimeException("Midtrans attempt {$midtransOrderId} has no transaction row and its order number {$number} was shared by two orders: match it to its order by hand."));

            return null;
        }

        return resolve(PaymentActions::class)->driverCode($order) === Midtrans::CODE || MidtransOrderState::read($order) !== []
            ? $order
            : null;
    }

    /**
     * Whether another order (including a soft-deleted one) has a current
     * number that Midtrans normalizes to $number (e.g. "ORD/123/2" ->
     * "ORD-123-2"), making a missing-transaction fallback ambiguous even when
     * that other order was never renumbered.
     */
    private static function otherOrderNormalizesTo(Order $matched, string $number): bool
    {
        $caseInsensitive = Order::query()->getConnection()->getDriverName() === 'mysql';
        $normalizedTarget = MidtransOrderState::normalizeBase($number);
        // Only [A-Za-z0-9.] are preserved verbatim by normalizeBase() and are
        // not SQL LIKE wildcards on any driver; everything else becomes %.
        $pattern = preg_replace('/[^A-Za-z0-9.]+/', '%', $normalizedTarget);
        $pattern = is_string($pattern) && $pattern !== '' ? $pattern : '%';

        return Order::withTrashed()
            ->where('id', '!=', $matched->id)
            ->where('number', 'like', $pattern)
            ->pluck('number')
            ->contains(static function (mixed $otherNumber) use ($normalizedTarget, $caseInsensitive): bool {
                $normalizedOther = MidtransOrderState::normalizeBase((string) $otherNumber);

                return $caseInsensitive
                    ? mb_strtolower($normalizedOther) === mb_strtolower($normalizedTarget)
                    : $normalizedOther === $normalizedTarget;
            });
    }

    /**
     * Whether any order (including a soft-deleted one) was renumbered away
     * from $number or from an older number that Midtrans normalizes to $number
     * (e.g. "ORD/123/2" -> "ORD-123-2"), read from the dedicated
     * sh_orders.renumbered_from column.
     */
    private static function wasShared(string $number): bool
    {
        if (! Schema::hasColumn(shopper_table('orders'), 'renumbered_from')) {
            return false;
        }

        $caseInsensitive = Order::query()->getConnection()->getDriverName() === 'mysql';
        $normalizedTarget = MidtransOrderState::normalizeBase($number);

        return Order::withTrashed()
            ->whereNotNull('renumbered_from')
            ->pluck('renumbered_from')
            ->contains(static function (mixed $previous) use ($number, $normalizedTarget, $caseInsensitive): bool {
                if (! is_string($previous) || $previous === '') {
                    return false;
                }

                $normalizedPrevious = MidtransOrderState::normalizeBase($previous);

                if ($caseInsensitive) {
                    return mb_strtolower($previous) === mb_strtolower($number)
                        || mb_strtolower($normalizedPrevious) === mb_strtolower($normalizedTarget);
                }

                return $previous === $number || $normalizedPrevious === $normalizedTarget;
            });
    }

    /**
     * @return array<string, mixed>
     */
    private function transactionMetadata(string $midtransOrderId, MidtransTransactionStatus $status): array
    {
        return array_filter([
            'midtrans_order_id' => $midtransOrderId,
            'transaction_id' => $status->raw['transaction_id'] ?? null,
            'transaction_status' => $status->transactionStatus,
            'fraud_status' => $status->fraudStatus,
            'payment_type' => $status->raw['payment_type'] ?? null,
            'settlement_time' => $status->raw['settlement_time'] ?? null,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }
}
