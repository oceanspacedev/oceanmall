<?php

declare(strict_types=1);

namespace App\Actions\Orders;

use App\Actions\Notify\NotifyOrderCustomer;
use App\Enums\OrderNotificationType;
use App\Models\OrderNote;
use App\Models\PaymentDispute;
use App\Models\User;
use App\Payment\Drivers\ConfirmFirstStripeDriver;
use App\Payment\PaymentActions;
use App\Support\CustomerMoney;
use App\Support\OrderRefunds;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Shopper\Core\Enum\OrderRefundStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderRefund;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Facades\Payment;
use Shopper\Payment\Models\PaymentTransaction;

final class RecordOrderRefund
{
    /** order_refunds.amount is a 32-bit integer column. */
    public const MAX_AMOUNT = 2_147_483_647;

    /** How each refund method reads to the buyer. */
    private const METHOD_LABELS = [
        'manual_bank_transfer' => 'transfer bank',
        'gateway' => 'metode pembayaran semula',
    ];

    public function __construct(
        private readonly NotifyOrderCustomer $notifyOrderCustomer,
        private readonly PaymentActions $payments,
    ) {}

    public function handle(
        Order $order,
        int $amount,
        string $reason,
        User $actor,
        string $method = 'manual_bank_transfer',
        ?string $reference = null,
        ?int $returnRequestId = null,
        ?PaymentDispute $dispute = null,
        ?array $bankDetails = null,
    ): OrderRefund {
        if ($amount <= 0) {
            throw new RuntimeException('Nominal refund harus lebih besar dari 0.');
        }

        $cleanReason = trim($reason) !== '' ? trim($reason) : 'Refund pesanan';
        // The driver the order paid through, not its method's current one.
        $driverCode = $this->payments->driverCode($order);

        return DB::transaction(function () use (
            $order,
            $amount,
            $cleanReason,
            $actor,
            $method,
            $reference,
            $returnRequestId,
            $dispute,
            $bankDetails,
            $driverCode,
        ): OrderRefund {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);

            // A dispute refunds money the order never captured (paid after cancel, a second payment).
            if ($dispute === null && ! in_array($lockedOrder->payment_status, [
                PaymentStatus::Paid,
                PaymentStatus::PartiallyRefunded,
                PaymentStatus::Refunded,
            ], true)) {
                throw new RuntimeException('Pesanan belum dibayar sehingga tidak ada dana yang bisa direfund.');
            }

            $alreadyRefunded = OrderRefunds::of($lockedOrder);

            if ($dispute === null && ($alreadyRefunded + $amount) > (int) $lockedOrder->price_amount) {
                throw new RuntimeException(sprintf(
                    'Total akumulasi refund (%s) melebihi nilai pesanan (%s).',
                    shopper_money_format($alreadyRefunded + $amount, (string) $lockedOrder->currency_code),
                    shopper_money_format((int) $lockedOrder->price_amount, (string) $lockedOrder->currency_code),
                ));
            }

            self::refuseRepeated($lockedOrder, $reference, $returnRequestId, $dispute);

            $txReference = $reference ? trim($reference) : ('refund-'.$lockedOrder->number.'-'.now()->timestamp);
            $gatewayTx = null;

            if ($method === 'gateway') {
                $driver = Payment::driver($driverCode);

                if (! $driver->supportsRefunds()) {
                    throw new RuntimeException("Gateway {$driverCode} tidak mendukung API refund otomatis; gunakan refund transfer bank manual.");
                }

                $capture = PaymentTransaction::query()
                    ->where('order_id', $lockedOrder->id)
                    ->where('driver', $driverCode)
                    ->where('type', TransactionType::Capture)
                    ->where('status', TransactionStatus::Success)
                    ->latest('id')
                    ->first();

                if (! $capture instanceof PaymentTransaction || blank($capture->reference)) {
                    throw new RuntimeException('Referensi capture pembayaran tidak ditemukan untuk refund gateway.');
                }

                $gatewayAmount = $driver instanceof ConfirmFirstStripeDriver
                    ? ConfirmFirstStripeDriver::toStripeAmount($amount, (string) $lockedOrder->currency_code)
                    : $amount;

                $result = $driver->refundPayment((string) $capture->reference, $gatewayAmount, $cleanReason);

                if (! $result->success) {
                    throw new RuntimeException($result->message ?? 'Gateway menolak permintaan refund.');
                }

                $txReference = $result->reference ?: $txReference;
                $gatewayTx = $result->data;
            }

            $tx = PaymentTransaction::query()->create([
                'order_id' => $lockedOrder->id,
                'payment_method_id' => $lockedOrder->payment_method_id,
                'driver' => $driverCode,
                'type' => TransactionType::Refund,
                'status' => TransactionStatus::Success,
                'amount' => $amount,
                'currency_code' => $lockedOrder->currency_code,
                'reference' => $txReference,
                'notes' => $cleanReason,
                'metadata' => array_filter([
                    'refunded_by' => $actor->id,
                    'method' => $method,
                    'return_request_id' => $returnRequestId,
                    'dispute_id' => $dispute?->id,
                    'gateway_data' => $gatewayTx,
                ], static fn (mixed $v): bool => $v !== null),
            ]);

            // Cancelling a paid order in cpanel opens an awaiting refund ticket:
            // the money recorded here is that refund, not a second one.
            $ticket = $returnRequestId === null && $dispute === null
                ? OrderRefund::query()
                    ->where('order_id', $lockedOrder->id)
                    ->where('status', OrderRefundStatus::Awaiting->value)
                    ->whereNull('return_request_id')
                    ->whereNull('payment_dispute_id')
                    ->oldest('id')
                    ->first()
                : null;

            $refund = ($ticket ?? new OrderRefund)->fill([
                'order_id' => $lockedOrder->id,
                'user_id' => $lockedOrder->customer_id,
                'reason' => $cleanReason,
                'amount' => $amount,
                'currency' => $lockedOrder->currency_code,
                'status' => OrderRefundStatus::Refunded,
                'notes' => $cleanReason,
                'payment_transaction_id' => $tx->id,
                'return_request_id' => $returnRequestId,
                'payment_dispute_id' => $dispute?->id,
                'driver' => $driverCode,
                'method' => $method,
                'reference' => $txReference,
                'bank_details' => $bankDetails,
                'refunded_by' => $actor->id,
                'processed_at' => now(),
                'metadata' => json_encode(['refunded_by' => $actor->id], JSON_THROW_ON_ERROR),
            ]);
            $refund->save();

            // The order keeps the payment it holds when only the extra money goes back.
            if ($dispute === null) {
                $newTotal = $alreadyRefunded + $amount;
                $newPaymentStatus = $newTotal >= (int) $lockedOrder->price_amount
                    ? PaymentStatus::Refunded
                    : PaymentStatus::PartiallyRefunded;

                $lockedOrder->forceFill(['payment_status' => $newPaymentStatus])->save();
            }

            OrderNote::query()->create([
                'order_id' => $lockedOrder->id,
                'user_id' => $actor->id,
                'type' => OrderNote::TYPE_AUDIT,
                'body' => sprintf(
                    'Refund %s dicatat via %s (Ref: %s): %s',
                    shopper_money_format($amount, (string) $lockedOrder->currency_code),
                    $method,
                    $txReference,
                    $cleanReason,
                ),
                'metadata' => [
                    'refund_id' => $refund->id,
                    'transaction_id' => $tx->id,
                    'amount' => $amount,
                ],
            ]);

            $this->notifyOrderCustomer->handle(
                $lockedOrder,
                OrderNotificationType::Refunded,
                'refund:'.$refund->id,
                array_filter([
                    'amount' => CustomerMoney::format($amount, (string) $lockedOrder->currency_code),
                    'method' => self::METHOD_LABELS[$method] ?? null,
                ]),
            );

            return $refund;
        });
    }

    /**
     * One transfer is one refund: its reference entered again is a form sent
     * twice, or the same payout in other parts, never more money. Only two
     * different returns, or the order and an extra payment it is disputed
     * for, may share a transfer: staff pay them out in one go and record
     * each part.
     *
     * @throws RuntimeException
     */
    private static function refuseRepeated(Order $order, ?string $reference, ?int $returnRequestId, ?PaymentDispute $dispute): void
    {
        $key = ClaimBankTransfer::key((string) $reference);

        if ($key === '') {
            return;
        }

        $repeated = OrderRefund::query()
            ->where('order_id', $order->id)
            ->where('status', OrderRefundStatus::Refunded->value)
            ->when($returnRequestId !== null, static fn (Builder $query): Builder => $query
                ->where(static fn (Builder $query): Builder => $query->whereNull('return_request_id')->orWhere('return_request_id', $returnRequestId)))
            ->where('payment_dispute_id', $dispute?->id)
            ->pluck('reference')
            ->contains(static fn (?string $recorded): bool => ClaimBankTransfer::key((string) $recorded) === $key);

        if ($repeated) {
            throw new RuntimeException(sprintf('Transfer dengan referensi %s sudah dicatat sebagai refund pesanan ini. Satu transfer dicatat satu kali.', trim((string) $reference)));
        }
    }
}
