<?php

declare(strict_types=1);

namespace App\Actions\Orders;

use App\Actions\Notify\NotifyOrderCustomer;
use App\Enums\OrderNotificationType;
use App\Models\OrderNote;
use App\Models\PaymentDispute;
use App\Support\CustomerMoney;
use Illuminate\Support\Facades\DB;
use Shopper\Core\Models\Order;
use Throwable;

/**
 * Idempotently logs a payment dispute (paid-after-cancel, double-payment,
 * amount mismatch) so /cpanel Finance & CS teams have an actionable queue.
 */
final readonly class RecordPaymentDispute
{
    public function __construct(private NotifyOrderCustomer $notifyCustomer) {}

    /**
     * @param  array<string, mixed>|null  $payload
     */
    public function handle(
        ?Order $order,
        string $driver,
        string $type,
        string $reference,
        ?int $amount = null,
        ?int $expectedAmount = null,
        ?string $currencyCode = null,
        ?string $reason = null,
        ?array $payload = null,
    ): ?PaymentDispute {
        $normalizedReference = trim($reference) !== ''
            ? trim($reference)
            : 'order-'.($order?->id ?? 'unknown').'-'.substr(sha1((string) json_encode($payload)), 0, 12);

        try {
            $dispute = DB::transaction(static function () use ($order, $driver, $type, $normalizedReference, $amount, $expectedAmount, $currencyCode, $reason, $payload): PaymentDispute {
                // Two callbacks of one payment may name it differently (a wrong
                // amount, then paid after the cancel): the order row makes the
                // second one wait and find the first.
                if ($order instanceof Order) {
                    Order::query()->whereKey($order->id)->lockForUpdate()->first();
                }

                // One payment, one dispute: a wrong amount reported again after the
                // order was cancelled is the same money, perhaps already paid back.
                $known = PaymentDispute::query()
                    ->where('driver', $driver)
                    ->where('reference', $normalizedReference)
                    ->oldest('id')
                    ->first();

                if ($known instanceof PaymentDispute) {
                    return $known;
                }

                $dispute = PaymentDispute::query()->firstOrCreate(
                    [
                        'driver' => $driver,
                        'reference' => $normalizedReference,
                        'type' => $type,
                    ],
                    [
                        'order_id' => $order?->id,
                        'status' => PaymentDispute::STATUS_OPEN,
                        'amount' => $amount,
                        'expected_amount' => $expectedAmount ?? ($order !== null ? (int) $order->price_amount : null),
                        'currency_code' => $currencyCode ?? ($order?->currency_code ?: 'IDR'),
                        'reason' => $reason,
                        'provider_payload' => $payload,
                    ],
                );

                if ($dispute->wasRecentlyCreated && $order instanceof Order) {
                    OrderNote::query()->create([
                        'order_id' => $order->id,
                        'type' => OrderNote::TYPE_AUDIT,
                        'body' => sprintf(
                            'Sengketa pembayaran terdeteksi [%s] (%s): ref %s.',
                            $type,
                            $driver,
                            $normalizedReference,
                        ),
                        'metadata' => [
                            'dispute_id' => $dispute->id,
                            'type' => $type,
                            'amount' => $amount,
                        ],
                    ]);
                }

                return $dispute;
            });

            if ($dispute->wasRecentlyCreated && $order instanceof Order) {
                $this->tellCustomer($order, $dispute);
            }

            return $dispute;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * The buyer's money arrived for an order it cannot pay: without a word
     * from the store they see a cancelled (or once paid) order and nothing
     * about the money. A wrong amount is settled by staff on the order itself.
     */
    private function tellCustomer(Order $order, PaymentDispute $dispute): void
    {
        $why = match ($dispute->type) {
            PaymentDispute::TYPE_PAID_AFTER_CANCELLATION => 'sudah dibatalkan',
            PaymentDispute::TYPE_DOUBLE_PAYMENT => 'sudah dibayar sebelumnya',
            default => null,
        };

        if ($why === null) {
            return;
        }

        $context = ['notes' => $why];

        if ((int) $dispute->amount > 0) {
            $context['amount'] = CustomerMoney::format((int) $dispute->amount, (string) $dispute->currency_code);
        }

        $this->notifyCustomer->handle($order, OrderNotificationType::PaymentUnderReview, 'dispute:'.$dispute->id, $context);
    }
}
