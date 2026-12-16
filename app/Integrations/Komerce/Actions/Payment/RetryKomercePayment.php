<?php

declare(strict_types=1);

namespace App\Integrations\Komerce\Actions\Payment;

use App\Actions\Orders\MarkOrderPaid;
use App\Integrations\Komerce\Payment\KomerceDriver;
use App\Integrations\Komerce\Support\KomercePaymentLookupContext;
use App\Integrations\Komerce\Support\KomercePaymentProvider;
use App\Models\PaymentDispute;
use App\Payment\Exceptions\PaymentRetryRefused;
use App\Payment\PaymentActions;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Payment\DataTransferObjects\PaymentResult;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Facades\Payment;
use Shopper\Payment\Models\PaymentTransaction;
use Throwable;

final class RetryKomercePayment
{
    public function __construct(
        private readonly CreateKomercePayment $createPayment,
        private readonly ResolveKomercePaymentInstructions $resolveInstructions,
        private readonly MarkOrderPaidFromKomerce $markOrderPaid,
        private readonly KomercePaymentLookupContext $lookupContext,
        private readonly PaymentActions $payments,
    ) {}

    /**
     * Recreate a Komerce VA/QRIS charge for an unpaid order.
     *
     * @return array<string, mixed>
     */
    public function handle(Order $order): array
    {
        $lock = Cache::lock('komerce:retry:'.$order->id, self::lockSeconds($order));

        if (! $lock->get()) {
            throw PaymentRetryRefused::notEligible('Permintaan pembayaran lain sedang diproses. Tunggu sebentar.');
        }

        try {
            $order->refresh();

            if ($order->payment_status === PaymentStatus::Paid) {
                throw PaymentRetryRefused::alreadyPaid();
            }

            if (! $this->resolveInstructions->canRetry($order)) {
                throw PaymentRetryRefused::notEligible('Order is not eligible for Komerce payment retry.');
            }

            $order->loadMissing('paymentMethod');
            $method = $order->paymentMethod;

            // The order's own driver, not the method's current one: staff may
            // have moved the method to another gateway since it was placed.
            if (! $method instanceof PaymentMethod || $this->payments->driverCode($order) !== KomerceDriver::CODE) {
                throw PaymentRetryRefused::notEligible('Order has no Komerce payment method.');
            }

            $selected = $this->selectedMethodPayload($order, $method);
            $latestCharge = $this->latestChargeId($order);

            try {
                $this->closePreviousCharges($order, $latestCharge);

                // A QRISLY QR stays payable while it is replaced: the order may
                // have been paid, and even refunded, during the calls above.
                $order->refresh();

                if (MarkOrderPaid::holdsCapture($order)) {
                    throw PaymentRetryRefused::alreadyPaid();
                }

                if (MarkOrderPaid::isClosed($order)) {
                    throw PaymentRetryRefused::notEligible('The order was closed while its payment was being replaced.');
                }

                // Another "pay again" opened a charge while the reads above
                // ran (they can outlast the locks): one payable charge only.
                if ($this->latestChargeId($order) > $latestCharge) {
                    throw PaymentRetryRefused::notEligible('Permintaan pembayaran lain sedang diproses. Tunggu sebentar.');
                }

                return $this->createPayment->handle($order, $selected, $latestCharge);
            } catch (PaymentRetryRefused $e) {
                throw $e;
            } catch (Throwable $e) {
                report($e);

                throw new RuntimeException('Unable to recreate Komerce payment: '.$e->getMessage(), 0, $e);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * A new charge is opened only once every earlier charge of the order is
     * verified closed at the sub-provider that issued it (QRISLY or the
     * Payment API, whichever sells now). Neither publishes a cancel endpoint,
     * so a charge still payable, already paid, or whose status cannot be read
     * (key removed, 401/403/5xx) refuses the retry: a second charge next to it
     * could be paid twice. Only charges up to $latestCharge are closed: one
     * another "pay again" opened meanwhile is the payable one.
     */
    private function closePreviousCharges(Order $order, int $latestCharge): void
    {
        $hasBlockingMismatchDispute = PaymentDispute::query()
            ->where('order_id', $order->id)
            ->where('type', PaymentDispute::TYPE_AMOUNT_MISMATCH)
            ->whereIn('status', [
                PaymentDispute::STATUS_OPEN,
                PaymentDispute::STATUS_INVESTIGATING,
                PaymentDispute::STATUS_RESOLVED_APPLIED,
            ])
            ->exists();

        if ($hasBlockingMismatchDispute) {
            throw PaymentRetryRefused::notEligible('Pembayaran sebelumnya memiliki selisih nominal dan sedang ditinjau.');
        }

        foreach (KomercePaymentProvider::attemptsToVerify($order) as ['reference' => $reference, 'provider' => $provider]) {
            if (! KomercePaymentProvider::statusConfigured($provider)) {
                throw PaymentRetryRefused::notEligible('Pembayaran sebelumnya tidak dapat diverifikasi karena penyedia lamanya tidak aktif.');
            }

            $remote = $this->retrieve($reference, $provider);

            if ($remote->status === 'captured') {
                // Settle the order (or open the amount dispute) from that charge.
                $verdict = $this->markOrderPaid->handle($reference, $provider, $order, verifyEvenIfUnentitled: true);

                if (in_array($verdict, ['handled', 'already_processed'], true)) {
                    throw PaymentRetryRefused::alreadyPaid('The previous Komerce payment is already paid; synchronize the order instead of creating another charge.');
                }

                if ($verdict === 'amount_mismatch') {
                    throw PaymentRetryRefused::notEligible('Pembayaran sebelumnya memiliki selisih nominal dan sedang ditinjau.');
                }

                // Paid, but the amount could not be read: the order is not
                // settled, so it is neither "already paid" nor payable again.
                throw new RuntimeException('Could not verify paid amount of previous Komerce payment; try again later.');
            }

            // QRISLY "unpaid" and Payment API "PENDING" alike.
            if ($remote->status === 'pending') {
                throw PaymentRetryRefused::notEligible('Pembayaran sebelumnya masih aktif. Gunakan instruksi yang ada atau tunggu sampai tagihan kedaluwarsa.');
            }

            if (! in_array($remote->status, ['failed', 'canceled'], true)) {
                throw new RuntimeException('The previous Komerce payment has an unknown status and cannot be replaced safely.');
            }
        }

        $this->markPendingTransactionsFailed($order, $latestCharge);
    }

    /**
     * The charge's status at the sub-provider that issued it; any failure to
     * read it (missing key, 401/403, 5xx, timeout) is thrown.
     */
    private function retrieve(string $reference, string $provider): PaymentResult
    {
        $this->lookupContext->setProvider($provider);
        $this->lookupContext->setAllowUnentitled(true);

        try {
            return Payment::driver(KomerceDriver::CODE)->retrievePayment($reference);
        } finally {
            $this->lookupContext->clear();
        }
    }

    /**
     * Longer than reading every earlier charge (one provider timeout each)
     * plus opening the new one: the retry must not lapse mid-way.
     */
    private static function lockSeconds(Order $order): int
    {
        return KomercePaymentProvider::lockSeconds($order);
    }

    private function latestChargeId(Order $order): int
    {
        return KomercePaymentProvider::latestAttemptId($order);
    }

    private function markPendingTransactionsFailed(Order $order, int $latestCharge): void
    {
        PaymentTransaction::query()
            ->where('order_id', $order->id)
            ->where('driver', 'komerce')
            ->where('id', '<=', $latestCharge)
            ->where('status', TransactionStatus::Pending)
            ->update(['status' => TransactionStatus::Failed]);
    }

    /**
     * @return array<string, mixed>
     */
    private function selectedMethodPayload(Order $order, PaymentMethod $method): array
    {
        $orderMeta = $this->decodeMetadata($order->getAttribute('metadata'));
        $orderKomerce = is_array($orderMeta['komerce'] ?? null) ? $orderMeta['komerce'] : [];
        $orderPayment = is_array($orderMeta['payment'] ?? null) ? $orderMeta['payment'] : [];

        $meta = $method->metadata;
        if (is_string($meta)) {
            $decoded = json_decode($meta, true);
            $meta = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($meta)) {
            $meta = [];
        }

        $paymentType = $orderKomerce['payment_type']
            ?? $orderPayment['payment_type']
            ?? $meta['payment_type']
            ?? (str_contains(mb_strtolower((string) ($method->slug ?? '')), 'qris') ? 'qris' : 'bank_transfer');

        $channelCode = $orderKomerce['channel_code']
            ?? $orderPayment['channel_code']
            ?? $meta['channel_code']
            ?? null;

        if ($paymentType === 'bank_transfer' && ($channelCode === null || $channelCode === '')) {
            $slug = mb_strtolower((string) ($method->slug ?? ''));
            $title = mb_strtolower((string) ($method->title ?? ''));

            if (str_contains($slug, 'bri') || str_contains($title, 'bri')) {
                $channelCode = 'BRI';
            } elseif (str_contains($slug, 'bni') || str_contains($title, 'bni')) {
                $channelCode = 'BNI';
            } elseif (str_contains($slug, 'mandiri') || str_contains($title, 'mandiri')) {
                $channelCode = 'MANDIRI';
            } elseif (str_contains($slug, 'permata') || str_contains($title, 'permata')) {
                $channelCode = 'PERMATA';
            } else {
                $channelCode = 'BCA';
            }
        }

        return [
            'id' => $method->id,
            'driver' => 'komerce',
            'title' => $method->title,
            'channel_code' => $channelCode,
            'payment_type' => $paymentType,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeMetadata(mixed $metadata): array
    {
        if (is_array($metadata)) {
            return $metadata;
        }

        if (is_string($metadata) && $metadata !== '') {
            $decoded = json_decode($metadata, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }
}
