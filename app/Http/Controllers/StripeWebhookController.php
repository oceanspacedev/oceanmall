<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Orders\CancelOrderWithProviders;
use App\Actions\Orders\MarkOrderPaid;
use App\Actions\Orders\RecordPaymentDispute;
use App\Models\PaymentDispute;
use App\Payment\Drivers\ConfirmFirstStripeDriver;
use App\Payment\PaymentActions;
use App\Support\OperatorSwitch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Exceptions\PaymentException;
use Shopper\Payment\Facades\Payment;
use Shopper\Payment\Models\PaymentTransaction;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use UnexpectedValueException;

/**
 * Stripe payment events. Accepted only while the Stripe driver is switched on
 * (PAYMENT_STRIPE_ENABLED; the switch alone, so payments Stripe already took
 * are still settled after the store moved to another gateway) AND a webhook signing secret is configured: the
 * Stripe-Signature check is an HMAC keyed by that secret, so with an empty
 * secret anyone could sign a forged event. Every event must carry a valid
 * Stripe-Signature, and an event only ever touches Stripe's own transactions.
 */
final class StripeWebhookController extends Controller
{
    private const DRIVER = 'stripe';

    public function __invoke(Request $request): JsonResponse
    {
        if (! self::accepting()) {
            Log::warning('Stripe webhook rejected: Stripe is switched off or has no webhook secret.', [
                'ip' => $request->ip(),
            ]);

            return response()->json(['status' => 'disabled'], 404);
        }

        $signature = self::signature($request);

        if ($signature === null) {
            Log::warning('Stripe webhook rejected: missing Stripe-Signature header.', [
                'ip' => $request->ip(),
            ]);

            return response()->json(['status' => 'invalid_signature'], 400);
        }

        $driver = Payment::driver(self::DRIVER);
        $usesStripeMinorUnits = $driver instanceof ConfirmFirstStripeDriver;

        try {
            $result = $driver->handleWebhook(
                payload: ['_raw_body' => $request->getContent()],
                headers: ['stripe-signature' => $signature],
            );
        } catch (PaymentException $e) {
            Log::warning('Stripe webhook rejected: invalid payload or signature.', [
                'ip' => $request->ip(),
                'error' => $e->getMessage(),
            ]);

            return response()->json(['status' => 'invalid_signature'], 400);
        }

        if ($result->isIgnored()) {
            return response()->json(['status' => 'ignored']);
        }

        // A Stripe event settles Stripe payments only: another gateway's
        // reference (e.g. an order number) never resolves here.
        $transaction = PaymentTransaction::query()
            ->where('driver', self::DRIVER)
            ->where('reference', $result->reference)
            ->first();

        if (! $transaction) {
            return response()->json(['status' => 'no_transaction'], 404);
        }

        $order = Order::query()->find($transaction->order_id);

        if (! $order) {
            return response()->json(['status' => 'no_order'], 404);
        }

        $expectedStripeAmount = $usesStripeMinorUnits
            ? ConfirmFirstStripeDriver::toStripeAmount(
                (int) $order->price_amount,
                (string) $order->currency_code,
            )
            : (int) $order->price_amount;

        // A capture on an order already paid (or refunded) by another payment
        // is a second payment whatever its amount: the captured path below
        // records it as one, with the amount Stripe took.
        $secondPayment = $result->action === 'captured'
            && (MarkOrderPaid::holdsCapture($order) || $order->payment_status === PaymentStatus::Refunded)
            && ! MarkOrderPaid::capturedReference($order, self::DRIVER, (string) $result->reference);

        if (in_array($result->action, ['authorized', 'captured'], strict: true)
            && ! $secondPayment
            && $result->amount !== null
            && $result->amount !== $expectedStripeAmount
        ) {
            report(new RuntimeException(sprintf(
                'Stripe webhook amount mismatch: order #%d expected %d (%s), received %d',
                $order->id,
                $expectedStripeAmount,
                $order->currency_code,
                $result->amount,
            )));

            $storeReceived = $usesStripeMinorUnits
                ? ConfirmFirstStripeDriver::fromStripeAmount($result->amount, (string) $order->currency_code)
                : $result->amount;
            resolve(RecordPaymentDispute::class)->handle(
                order: $order,
                driver: self::DRIVER,
                type: PaymentDispute::TYPE_AMOUNT_MISMATCH,
                reference: (string) $result->reference,
                amount: $storeReceived,
                expectedAmount: (int) $order->price_amount,
                currencyCode: (string) $order->currency_code,
                reason: 'Nominal webhook Stripe tidak sesuai dengan total order.',
            );

            return response()->json(['status' => 'amount_mismatch']);
        }

        // A capture is a payment confirmation like every other gateway's: it
        // goes through MarkOrderPaid, which fires Shopper's OrderPaid once on
        // the unpaid -> paid transition (fulfilment, notification listeners).
        if ($result->action === 'captured') {
            $reference = (string) $result->reference;

            // Out-of-order Stripe delivery: charge.refunded for this exact
            // PaymentIntent already settled before payment_intent.succeeded
            // arrived. Never revive it to Paid or open a false dispute.
            if (self::refundedReference($order, $reference)) {
                return response()->json(['status' => 'already_processed']);
            }

            $storeAmount = $result->amount !== null
                ? ($usesStripeMinorUnits
                    ? ConfirmFirstStripeDriver::fromStripeAmount($result->amount, (string) $order->currency_code)
                    : $result->amount)
                : null;

            $outcome = resolve(MarkOrderPaid::class)->handle(
                $order,
                self::DRIVER,
                $result->reference,
                $storeAmount,
            );

            $order->refresh();

            if ($outcome === MarkOrderPaid::CANCELLED_ORDER) {
                // A redelivery of the capture the order already holds (it was
                // paid, then cancelled or refunded): nothing new.
                if (MarkOrderPaid::capturedReference($order, self::DRIVER, $reference)) {
                    return response()->json(['status' => $outcome]);
                }

                // Paid through another payment (any gateway) before it was
                // closed: this capture is a second payment.
                $doublePayment = MarkOrderPaid::holdsCapture($order) || $order->payment_status === PaymentStatus::Refunded;

                report(new RuntimeException(sprintf(
                    'Stripe payment %s captured after order %s was %s — refund or restore manually.',
                    $reference,
                    $order->number,
                    $doublePayment ? 'already paid' : 'cancelled',
                )));

                resolve(RecordPaymentDispute::class)->handle(
                    order: $order,
                    driver: self::DRIVER,
                    type: $doublePayment ? PaymentDispute::TYPE_DOUBLE_PAYMENT : PaymentDispute::TYPE_PAID_AFTER_CANCELLATION,
                    reference: $reference,
                    amount: $storeAmount,
                    expectedAmount: (int) $order->price_amount,
                    currencyCode: (string) $order->currency_code,
                    reason: $doublePayment
                        ? 'PaymentIntent Stripe tertagih untuk order yang sudah dibayar sebelum ditutup.'
                        : 'Stripe PaymentIntent tertagih setelah pesanan dibatalkan.',
                );
            } elseif ($outcome === MarkOrderPaid::ALREADY_PROCESSED
                && ! MarkOrderPaid::capturedReference($order, self::DRIVER, $reference)) {
                // The order holds another capture, of Stripe or of any other
                // gateway (manual transfer, Komerce, Xendit, Midtrans).
                resolve(RecordPaymentDispute::class)->handle(
                    order: $order,
                    driver: self::DRIVER,
                    type: PaymentDispute::TYPE_DOUBLE_PAYMENT,
                    reference: $reference,
                    amount: $storeAmount,
                    expectedAmount: (int) $order->price_amount,
                    currencyCode: (string) $order->currency_code,
                    reason: 'PaymentIntent Stripe kedua tertagih untuk order yang sudah lunas.',
                );
            }

            return response()->json(['status' => $outcome]);
        }

        if ($result->action === 'authorized') {
            $status = DB::transaction(static function () use ($order): string {
                $locked = Order::query()->lockForUpdate()->find($order->id);

                if (! $locked instanceof Order) {
                    return 'no_order';
                }

                if ($locked->status === OrderStatus::Cancelled
                    || in_array($locked->payment_status, [
                        PaymentStatus::Paid,
                        PaymentStatus::PartiallyRefunded,
                        PaymentStatus::Refunded,
                        PaymentStatus::Voided,
                    ], true)) {
                    return 'already_processed';
                }

                if ($locked->payment_status === PaymentStatus::Authorized) {
                    return 'already_processed';
                }

                $locked->update(['payment_status' => PaymentStatus::Authorized]);

                return 'handled';
            });

            return response()->json(['status' => $status]);
        }

        if (in_array($result->action, ['failed', 'canceled'], strict: true)) {
            $shouldCancel = DB::transaction(static function () use ($order, $result): string {
                $locked = Order::query()->lockForUpdate()->find($order->id);

                if (! $locked instanceof Order) {
                    return 'no_order';
                }

                if (in_array($locked->payment_status, [
                    PaymentStatus::Paid,
                    PaymentStatus::PartiallyRefunded,
                    PaymentStatus::Refunded,
                ], true)) {
                    return 'already_processed';
                }

                PaymentTransaction::query()
                    ->where('order_id', $locked->id)
                    ->where('driver', self::DRIVER)
                    ->where('reference', $result->reference)
                    ->where('status', TransactionStatus::Pending)
                    ->update(['status' => TransactionStatus::Failed]);

                if ($locked->status === OrderStatus::Cancelled) {
                    return 'already_processed';
                }

                return 'cancel';
            });

            if ($shouldCancel !== 'cancel') {
                return response()->json(['status' => $shouldCancel]);
            }

            resolve(CancelOrderWithProviders::class)->handle($order, throughPaymentProvider: false);

            return response()->json(['status' => 'handled']);
        }

        if ($result->action === 'refunded') {
            $reference = (string) $result->reference;
            $refundedStoreAmount = $result->amount !== null
                ? ($usesStripeMinorUnits
                    ? ConfirmFirstStripeDriver::fromStripeAmount($result->amount, (string) $order->currency_code)
                    : $result->amount)
                : null;
            $isPartial = $refundedStoreAmount !== null
                && $refundedStoreAmount > 0
                && $refundedStoreAmount < (int) $order->price_amount;

            $outcome = DB::transaction(static function () use ($order, $reference, $refundedStoreAmount, $isPartial): string {
                $locked = Order::query()->lockForUpdate()->find($order->id);

                if (! $locked instanceof Order) {
                    return 'no_order';
                }

                $capturedHere = MarkOrderPaid::capturedReference($locked, self::DRIVER, $reference);

                if (! $capturedHere) {
                    // A refund of a stray/double-payment Stripe charge on an
                    // order paid through another payment (or owned by another
                    // gateway) must leave the order's own payment untouched.
                    $isStray = MarkOrderPaid::holdsCapture($locked)
                        || $locked->payment_status === PaymentStatus::Refunded
                        || resolve(PaymentActions::class)->driverCode($locked) !== self::DRIVER
                        || PaymentDispute::query()
                            ->where('order_id', $locked->id)
                            ->where('driver', self::DRIVER)
                            ->where('reference', $reference)
                            ->where('type', PaymentDispute::TYPE_DOUBLE_PAYMENT)
                            ->exists();

                    if ($isStray) {
                        return 'already_processed';
                    }

                    // Out-of-order Stripe delivery: charge.refunded arrived
                    // before payment_intent.succeeded for the order's own
                    // PaymentIntent. Record the refund so a late capture
                    // cannot revive the order as Paid.
                    PaymentTransaction::query()->firstOrCreate(
                        [
                            'order_id' => $locked->id,
                            'driver' => self::DRIVER,
                            'reference' => $reference,
                            'type' => TransactionType::Refund,
                        ],
                        [
                            'payment_method_id' => $locked->payment_method_id,
                            'status' => TransactionStatus::Success,
                            'amount' => $refundedStoreAmount ?? (int) $locked->price_amount,
                            'currency_code' => $locked->currency_code,
                        ],
                    );
                }

                if ($isPartial) {
                    if ($locked->payment_status === PaymentStatus::Refunded) {
                        return 'already_processed';
                    }

                    if ($locked->payment_status === PaymentStatus::PartiallyRefunded) {
                        return 'already_processed';
                    }

                    $locked->update(['payment_status' => PaymentStatus::PartiallyRefunded]);

                    return 'handled';
                }

                if ($locked->payment_status === PaymentStatus::Refunded && $locked->status === OrderStatus::Cancelled) {
                    return 'already_processed';
                }

                $locked->update(['payment_status' => PaymentStatus::Refunded]);

                return $locked->status === OrderStatus::Cancelled ? 'handled' : 'cancel';
            });

            if ($outcome === 'cancel') {
                resolve(CancelOrderWithProviders::class)->handle($order->refresh(), throughPaymentProvider: false);

                return response()->json(['status' => 'handled']);
            }

            return response()->json(['status' => $outcome]);
        }

        return response()->json(['status' => 'unhandled_action']);
    }

    /**
     * A call this endpoint passes to the driver, signed as the driver checks
     * it: read by the webhook's limiter.
     */
    public static function authentic(Request $request): bool
    {
        $signature = self::signature($request);

        if (! self::accepting() || $signature === null) {
            return false;
        }

        try {
            Webhook::constructEvent($request->getContent(), $signature, self::webhookSecret());
        } catch (SignatureVerificationException|UnexpectedValueException) {
            return false;
        }

        return true;
    }

    private static function accepting(): bool
    {
        return OperatorSwitch::switchedOn(OperatorSwitch::PAYMENT, self::DRIVER) && self::webhookSecret() !== '';
    }

    private static function signature(Request $request): ?string
    {
        $signature = $request->header('Stripe-Signature');

        return is_string($signature) && trim($signature) !== '' ? $signature : null;
    }

    private static function refundedReference(Order $order, string $reference): bool
    {
        return PaymentTransaction::query()
            ->where('order_id', $order->id)
            ->where('driver', self::DRIVER)
            ->where('reference', $reference)
            ->where('type', TransactionType::Refund)
            ->where('status', TransactionStatus::Success)
            ->exists();
    }

    /**
     * Same lookup as the Stripe driver binding in AppServiceProvider.
     */
    private static function webhookSecret(): string
    {
        $secret = config('shopper.stripe.webhook_secret') ?: config('shopper.payment.drivers.stripe.credentials.webhook_secret');

        return is_string($secret) ? trim($secret) : '';
    }
}
