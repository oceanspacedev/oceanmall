<?php

declare(strict_types=1);

namespace App\Integrations\Xendit\Actions;

use App\Actions\Orders\MarkOrderPaid;
use App\Integrations\Xendit\Exceptions\XenditApiException;
use App\Integrations\Xendit\Payment\XenditDriver;
use App\Integrations\Xendit\Services\XenditClient;
use App\Integrations\Xendit\Support\XenditOrderPayment;
use App\Integrations\Xendit\Xendit;
use App\Payment\Exceptions\PaymentRetryRefused;
use App\Payment\PaymentActions;
use App\Payment\PaymentReturnUrl;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Facades\Payment;
use Shopper\Payment\Models\PaymentTransaction;
use Throwable;

/**
 * Replace an unpaid order's Xendit invoice (expired, or never created because
 * initiation failed) with a new one, from the account order page / mobile
 * "pay again".
 *
 * The previous invoice is read back first: a paid one settles the order and
 * the retry is refused (already paid); a still pending one is expired at
 * Xendit before the next is created, so the customer can never pay twice.
 * The new invoice gets external_id "{number}-{attempt}" and its own Initiate
 * PaymentTransaction, written under the order row lock: settlement and
 * refunds take that lock, not this one, so an invoice created for an order
 * paid, refunded or closed meanwhile is expired again and never shown.
 */
final readonly class RetryXenditPayment
{
    public function __construct(
        private ConfirmXenditInvoice $confirm,
        private XenditClient $client,
        private PaymentActions $payments,
    ) {}

    public function handle(Order $order): void
    {
        $lock = Cache::lock('xendit:retry:'.$order->id, 15);

        if (! $lock->get()) {
            throw PaymentRetryRefused::notEligible('Permintaan pembayaran lain sedang diproses. Tunggu sebentar.');
        }

        try {
            $order->refresh();

            if ($order->payment_status === PaymentStatus::Paid) {
                throw PaymentRetryRefused::alreadyPaid();
            }

            $order->loadMissing('paymentMethod');

            if (! $order->paymentMethod instanceof PaymentMethod || $this->payments->driverCode($order) !== XenditDriver::CODE) {
                throw PaymentRetryRefused::notEligible('Order has no Xendit payment method.');
            }

            $this->closePrevious($order);
            self::refuseSettled($order->refresh());

            $attempt = XenditOrderPayment::currentInvoiceId($order) === null ? 1 : XenditOrderPayment::attempt($order) + 1;
            $metadata = $order->paymentMethod->metadata;
            $metadata = is_string($metadata) ? json_decode($metadata, true) : $metadata;
            $driver = Payment::driver(XenditDriver::CODE);

            $result = $driver->initiatePayment((int) $order->price_amount, (string) $order->currency_code, array_filter([
                'order' => $order,
                'order_id' => $order->id,
                'order_number' => $order->number,
                'channel_code' => data_get(is_array($metadata) ? $metadata : [], 'channel_code'),
                'attempt' => $attempt,
                'return_url' => PaymentReturnUrl::get($order),
            ], static fn (mixed $value): bool => $value !== null && $value !== ''));

            if (! $result->success || ! is_string($result->reference) || $result->reference === '') {
                throw new RuntimeException($result->message ?? 'Unable to create a new Xendit invoice.');
            }

            try {
                DB::transaction(static function () use ($order, $result, $driver): void {
                    $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
                    self::refuseSettled($locked);

                    PaymentTransaction::query()->create([
                        'order_id' => $locked->id,
                        'payment_method_id' => $locked->payment_method_id,
                        'driver' => XenditDriver::CODE,
                        'type' => TransactionType::Initiate,
                        'status' => TransactionStatus::Success,
                        'amount' => (int) $locked->price_amount,
                        'currency_code' => $locked->currency_code,
                        'reference' => $result->reference,
                        'data' => $result->data ?: null,
                        'notes' => $result->message,
                    ]);

                    $driver->afterPaymentInitiated($locked, $result);
                });
            } catch (PaymentRetryRefused $e) {
                $this->expireUnused($order, $result->reference);

                throw $e;
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Paid, refunded or closed: no new invoice for it.
     */
    private static function refuseSettled(Order $order): void
    {
        if (MarkOrderPaid::holdsCapture($order)) {
            throw PaymentRetryRefused::alreadyPaid();
        }

        if (MarkOrderPaid::isClosed($order)) {
            throw PaymentRetryRefused::notEligible('The order was closed while its payment was being replaced.');
        }
    }

    /**
     * Best effort: the invoice was never recorded or shown, so nobody holds
     * its link; it lapses at its own expiry if Xendit cannot be reached.
     */
    private function expireUnused(Order $order, string $invoiceId): void
    {
        try {
            $this->client->expireInvoice($invoiceId);
        } catch (Throwable $e) {
            report(new RuntimeException("Could not expire unused Xendit invoice {$invoiceId} for order {$order->number}: {$e->getMessage()}", 0, $e));
        }
    }

    private function closePrevious(Order $order): void
    {
        $invoiceId = XenditOrderPayment::currentInvoiceId($order);

        if ($invoiceId === null) {
            return;
        }

        if (! XenditOrderPayment::modeMatches($order)) {
            // A live invoice can hold real money and this (test) key cannot
            // check or expire it: never issue a second payable invoice.
            if (XenditOrderPayment::mode($order) === Xendit::MODE_LIVE) {
                throw PaymentRetryRefused::notEligible('The previous Xendit invoice was created in live mode and cannot be checked with the configured key.');
            }

            // A test-mode invoice never carries real money: just replace it.
            $verdict = null;
        } else {
            ['verdict' => $verdict] = $this->confirm->handle($invoiceId);
        }

        match ($verdict) {
            ConfirmXenditInvoice::HANDLED,
            ConfirmXenditInvoice::ALREADY_PROCESSED => throw PaymentRetryRefused::alreadyPaid('The previous Xendit invoice is already paid.'),
            ConfirmXenditInvoice::AMOUNT_MISMATCH,
            ConfirmXenditInvoice::FOREIGN_INVOICE,
            ConfirmXenditInvoice::CANCELLED_ORDER,
            ConfirmXenditInvoice::PAID_AFTER_CANCEL => throw PaymentRetryRefused::notEligible('The previous Xendit invoice needs a manual review.'),
            ConfirmXenditInvoice::LOOKUP_FAILED => throw new RuntimeException("Could not read Xendit invoice {$invoiceId}; try again later."),
            ConfirmXenditInvoice::NOT_PAID => $this->expire($order, $invoiceId),
            default => null, // EXPIRED, SUPERSEDED, NO_TRANSACTION
        };

        PaymentTransaction::query()
            ->where('order_id', $order->id)
            ->where('driver', XenditDriver::CODE)
            ->where('reference', $invoiceId)
            ->where('status', '!=', TransactionStatus::Failed)
            ->get()
            ->each(static fn (PaymentTransaction $transaction): bool => $transaction->update(['status' => TransactionStatus::Failed]));
    }

    private function expire(Order $order, string $invoiceId): void
    {
        try {
            $this->client->expireInvoice($invoiceId);
        } catch (XenditApiException $e) {
            throw new RuntimeException("Could not expire Xendit invoice {$invoiceId} for order {$order->number}: {$e->getMessage()}", 0, $e);
        }

        XenditOrderPayment::write($order, ['status' => 'EXPIRED']);
    }
}
