<?php

declare(strict_types=1);

namespace App\Integrations\Komerce\Actions\Payment;

use App\Integrations\Komerce\Support\KomercePaymentProvider;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;

final class SyncKomercePaymentStatus
{
    public function __construct(
        private readonly MarkOrderPaidFromKomerce $markOrderPaid,
    ) {}

    /**
     * Ask Komerce for the latest status and mark the order paid when confirmed.
     *
     * @return 'already_paid'|'handled'|'not_paid'|'no_payment'
     */
    public function handle(Order $order): string
    {
        $order->refresh();

        if ($order->payment_status === PaymentStatus::Paid) {
            return 'already_paid';
        }

        return match ($this->reconcile($order)) {
            'handled' => 'handled',
            'already_processed' => 'already_paid',
            'no_payment' => 'no_payment',
            default => 'not_paid',
        };
    }

    /**
     * Same lookup as handle(), but returns MarkOrderPaidFromKomerce's raw verdict
     * so callers can tell "not paid" apart from "Komerce unreachable"
     * ('lookup_failed') or 'amount_mismatch'.
     *
     * Every charge of the order is read back at the sub-provider that issued
     * it, newest first: a "pay again" or a switch between QRISLY and the
     * Payment API leaves the earlier charges payable. A charge whose
     * sub-provider has no key cannot be read and is not counted; an order
     * with charges none of which could be read is 'lookup_failed'. A charge
     * whose amount mismatch staff already closed is not read; an order with
     * only such charges is 'not_paid'.
     * $verifyEvenIfUnentitled reads a charge also while the plan probe
     * reports its sub-provider revoked: a cancel must know, a status check
     * respects the probe.
     */
    public function reconcile(Order $order, bool $verifyEvenIfUnentitled = false): string
    {
        if (KomercePaymentProvider::attempts($order) === []) {
            return 'no_payment';
        }

        $attempts = KomercePaymentProvider::attemptsToVerify($order);

        if ($attempts === []) {
            return 'not_paid';
        }

        $checked = false;
        $lookupFailed = false;

        foreach ($attempts as ['reference' => $reference, 'provider' => $provider]) {
            $canCheck = $verifyEvenIfUnentitled
                ? KomercePaymentProvider::statusConfigured($provider)
                : KomercePaymentProvider::statusReady($provider);

            if (! $canCheck) {
                continue;
            }

            $checked = true;
            $verdict = $this->markOrderPaid->handle($reference, $provider, $order, $verifyEvenIfUnentitled);

            if (in_array($verdict, ['handled', 'already_processed', 'amount_mismatch'], true)) {
                return $verdict;
            }

            $lookupFailed = $lookupFailed || $verdict === 'lookup_failed';
        }

        return $lookupFailed || ! $checked ? 'lookup_failed' : 'not_paid';
    }
}
