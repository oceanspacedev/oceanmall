<?php

declare(strict_types=1);

namespace App\Integrations\Komerce\Support;

use App\Integrations\Komerce\Komerce;
use App\Integrations\Komerce\Payment\KomerceDriver;
use App\Models\PaymentDispute;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;

final class KomercePaymentProvider
{
    /**
     * Before charges were tagged with their provider, QRISLY took QRIS up to
     * this amount: an untagged charge is classified by that routing.
     */
    private const int LEGACY_QRISLY_MAX_AMOUNT = 100_000_000;

    /**
     * Resolve which Komerce sub-provider ('qrisly' or 'payment_api') owns an order's charge.
     *
     * @param  array<string, mixed>|null  $instructions
     */
    public static function resolve(Order $order, ?array $instructions = null): string
    {
        $fromInstructions = data_get($instructions, 'provider');

        if (is_string($fromInstructions) && trim($fromInstructions) !== '') {
            return strtolower(trim($fromInstructions));
        }

        $metadata = self::decodeMetadata($order->getAttribute('metadata'));

        foreach (['komerce.payment_instructions.provider', 'komerce.provider'] as $path) {
            $value = data_get($metadata, $path);

            if (is_string($value) && trim($value) !== '') {
                return strtolower(trim($value));
            }
        }

        $transaction = PaymentTransaction::query()
            ->where('order_id', $order->id)
            ->where('driver', KomerceDriver::CODE)
            ->latest('id')
            ->first(['metadata']);

        $txMetadata = self::decodeMetadata($transaction?->metadata);
        $fromTx = data_get($txMetadata, 'komerce_provider');

        if (is_string($fromTx) && trim($fromTx) !== '') {
            return strtolower(trim($fromTx));
        }

        if (filled(data_get($metadata, 'komerce.qrisly_history_id'))) {
            return 'qrisly';
        }

        $order->loadMissing('paymentMethod');
        $methodMeta = self::decodeMetadata($order->paymentMethod?->metadata);

        $paymentType = strtolower(trim((string) (
            data_get($txMetadata, 'komerce_payment_type')
            ?? data_get($metadata, 'komerce.payment_type')
            ?? data_get($metadata, 'komerce.payment_instructions.payment_type')
            ?? data_get($methodMeta, 'payment_type')
            ?? (str_contains(strtolower((string) ($order->paymentMethod?->slug ?? '')), 'qris') ? 'qris' : '')
        )));

        if ($paymentType === 'qris') {
            $amount = (int) ($order->price_amount ?? 0);
            $qrislyApplies = Komerce::qrislyEnabled()
                && (! Komerce::paymentEnabled() || ($amount <= self::LEGACY_QRISLY_MAX_AMOUNT && ($amount <= 0 || $amount >= KomerceDriver::QRISLY_MIN_AMOUNT)));

            if ($qrislyApplies) {
                return 'qrisly';
            }
        }

        return 'payment_api';
    }

    /**
     * Every Komerce charge an order was given, newest first, one entry per
     * charge: the one its metadata names now, then its transactions (each
     * with the sub-provider that issued it), then a legacy top-level ref.
     * A retry or a switch between QRISLY and the Payment API leaves earlier
     * charges payable, so each is verified at the provider that issued it.
     *
     * @return list<array{reference: string, provider: 'payment_api'|'qrisly'}>
     */
    public static function attempts(Order $order): array
    {
        $metadata = self::decodeMetadata($order->getAttribute('metadata'));
        $current = data_get($metadata, 'komerce.payment_instructions.provider') ?? data_get($metadata, 'komerce.provider');
        $tagged = [];
        $candidates = [
            [data_get($metadata, 'komerce.payment_instructions.payment_id'), $current],
            [data_get($metadata, 'komerce.payment_ref'), data_get($metadata, 'komerce.provider')],
            [data_get($metadata, 'komerce.qrisly_history_id'), 'qrisly'],
        ];

        // Refund rows (a dispute's "dispute-{id}") record money sent back,
        // never a charge Komerce issued.
        $transactions = PaymentTransaction::query()
            ->where('order_id', $order->id)
            ->where('driver', KomerceDriver::CODE)
            ->whereIn('type', [TransactionType::Initiate, TransactionType::Authorize, TransactionType::Capture])
            ->orderByDesc('id')
            ->get(['reference', 'metadata']);

        foreach ($transactions as $transaction) {
            $reference = trim((string) $transaction->reference);
            $provider = data_get(self::decodeMetadata($transaction->metadata), 'komerce_provider');
            $candidates[] = [$reference, $provider];

            if ($reference !== '' && is_string($provider) && trim($provider) !== '') {
                $tagged[$reference] ??= $provider;
            }
        }

        $candidates[] = [data_get($metadata, 'komerce_payment_ref'), null];

        $attempts = [];
        $fallback = null;

        foreach ($candidates as [$reference, $provider]) {
            $reference = is_string($reference) || is_int($reference) ? trim((string) $reference) : '';

            if ($reference === '') {
                continue;
            }

            // The transaction that issued a charge knows its provider best.
            $provider = $tagged[$reference] ?? $provider;

            if (! is_string($provider) || trim($provider) === '') {
                $provider = $fallback ??= self::resolve($order);
            }

            $provider = strtolower(trim($provider)) === 'qrisly' ? 'qrisly' : 'payment_api';
            $attempts[$provider.'|'.$reference] ??= ['reference' => $reference, 'provider' => $provider];
        }

        return array_values($attempts);
    }

    /**
     * attempts() less the charges whose amount mismatch staff already closed
     * (refunded or dismissed): that money is accounted for, so those charges
     * are neither read back, waited for, nor block a new one.
     *
     * @return list<array{reference: string, provider: 'payment_api'|'qrisly'}>
     */
    public static function attemptsToVerify(Order $order): array
    {
        $resolved = PaymentDispute::query()
            ->where('order_id', $order->id)
            ->where('driver', KomerceDriver::CODE)
            ->where('type', PaymentDispute::TYPE_AMOUNT_MISMATCH)
            ->whereIn('status', [PaymentDispute::STATUS_RESOLVED_REFUNDED, PaymentDispute::STATUS_DISMISSED])
            ->pluck('reference')
            ->map(static fn (mixed $reference): string => trim((string) $reference))
            ->all();

        return array_values(array_filter(
            self::attempts($order),
            static fn (array $attempt): bool => ! in_array($attempt['reference'], $resolved, true),
        ));
    }

    /**
     * Newest Komerce payment attempt id recorded for this order (0 when none).
     */
    public static function latestAttemptId(Order $order): int
    {
        return (int) PaymentTransaction::query()
            ->where('order_id', $order->id)
            ->where('driver', KomerceDriver::CODE)
            ->whereIn('type', [TransactionType::Initiate, TransactionType::Authorize, TransactionType::Capture])
            ->max('id');
    }

    /**
     * Lock duration that outlasts reading every recorded charge (one provider
     * timeout each) plus creating or closing a charge.
     */
    public static function lockSeconds(Order $order): int
    {
        $perCall = max(1, (int) config('komerce.timeout', 30)) + 5;

        return max(180, (count(self::attempts($order)) + 1) * $perCall);
    }

    /**
     * The sub-provider's key is set, so its charges can be read back (even
     * while the plan probe reports it not entitled).
     */
    public static function statusConfigured(string $provider): bool
    {
        return $provider === 'qrisly'
            ? Komerce::qrislyStatusConfigured()
            : Komerce::paymentConfigured();
    }

    /**
     * statusConfigured() and still on the plan: a charge of a revoked
     * sub-provider is not read on a schedule, it waits out the local grace.
     */
    public static function statusReady(string $provider): bool
    {
        return $provider === 'qrisly'
            ? Komerce::serviceEnabled('komerce.qrisly_api_key')
            : Komerce::paymentEnabled();
    }

    public static function resolveForReference(string $reference): string
    {
        $reference = trim($reference);

        if ($reference !== '') {
            $orderId = PaymentTransaction::query()
                ->where('driver', KomerceDriver::CODE)
                ->where('reference', $reference)
                ->latest('id')
                ->value('order_id');

            $order = $orderId !== null
                ? Order::query()->find($orderId)
                : Order::query()
                    ->where(static function ($query) use ($reference): void {
                        $query->where('metadata->komerce_payment_ref', $reference)
                            ->orWhere('metadata->komerce->payment_ref', $reference)
                            ->orWhere('metadata->komerce->qrisly_history_id', $reference);
                    })
                    ->latest('id')
                    ->first();

            if ($order instanceof Order) {
                foreach (self::attempts($order) as $attempt) {
                    if ($attempt['reference'] === $reference) {
                        return $attempt['provider'];
                    }
                }

                return self::resolve($order);
            }
        }

        if (! Komerce::paymentEnabled() && Komerce::qrislyEnabled()) {
            return 'qrisly';
        }

        return 'payment_api';
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodeMetadata(mixed $metadata): array
    {
        if (is_array($metadata)) {
            return $metadata;
        }

        if (! is_string($metadata) || trim($metadata) === '') {
            return [];
        }

        $decoded = json_decode($metadata, true);

        return is_array($decoded) ? $decoded : [];
    }
}
