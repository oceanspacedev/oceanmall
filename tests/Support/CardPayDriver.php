<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Payment\Contracts\ConfirmsBeforeOrder;
use Illuminate\Http\Request;
use RuntimeException;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Payment\DataTransferObjects\PaymentResult;
use Shopper\Payment\DataTransferObjects\WebhookResult;
use Shopper\Payment\Drivers\Driver;
use Shopper\Payment\Models\PaymentTransaction;

/**
 * An embedded card gateway as a third party would add it.
 */
final class CardPayDriver extends Driver implements ConfirmsBeforeOrder
{
    /** @var list<int> */
    public array $preparedAmounts = [];

    /** @var array<int, string> */
    public array $attached = [];

    /** @var list<string> */
    public array $read = [];

    /** @var array<string, int> */
    public array $refunded = [];

    public int $refundCalls = 0;

    public bool $refunds = false;

    /** The refund call gets no answer (timeout): nobody knows whether it went through. */
    public bool $refundFails = false;

    public ?PaymentStatus $status = PaymentStatus::Paid;

    /** Cancels an open payment when asked; off, cancelPayment() is not supported. */
    public bool $cancels = false;

    /** @var list<string> */
    public array $cancelled = [];

    public function code(): string
    {
        return 'cardpay';
    }

    public function name(): string
    {
        return 'CardPay';
    }

    public function logo(): ?string
    {
        return null;
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function supportsWebhooks(): bool
    {
        return false;
    }

    public function supportsRefunds(): bool
    {
        return $this->refunds;
    }

    public function refundPayment(string $reference, int $amount, ?string $reason = null): PaymentResult
    {
        $this->refundCalls++;

        if ($this->refundFails) {
            throw new RuntimeException('cURL error 28: Operation timed out');
        }

        $this->refunded[$reference] = $amount;

        return new PaymentResult(success: true, status: 'refunded', reference: $reference, amount: $amount);
    }

    public function cancelPayment(string $reference): PaymentResult
    {
        if (! $this->cancels) {
            return parent::cancelPayment($reference);
        }

        $this->cancelled[] = $reference;

        return new PaymentResult(success: true, status: 'canceled', reference: $reference);
    }

    public function initiatePayment(int $amount, string $currency, array $context = []): PaymentResult
    {
        return new PaymentResult(success: true, status: 'pending', reference: 'card_1', clientSecret: 'cs_card_1', amount: $amount);
    }

    public function handleWebhook(array $payload, array $headers = []): WebhookResult
    {
        return WebhookResult::ignored();
    }

    public function prepareBeforeOrder(int $amount, string $currency, array $context = []): array
    {
        $this->preparedAmounts[] = $amount;
        $reference = 'card_'.count($this->preparedAmounts);

        return ['reference' => $reference, 'data' => ['client_secret' => 'cs_'.$reference]];
    }

    public function returnReference(Request $request): ?string
    {
        $ref = $request->query('ref');

        return is_string($ref) && $ref !== '' ? $ref : null;
    }

    public function confirmedStatus(
        string $reference,
        ?int $expectedAmount = null,
        ?string $expectedCurrency = null,
    ): ?PaymentStatus {
        $this->read[] = $reference;

        return $this->status;
    }

    public function attachOrder(Order $order, string $reference, PaymentStatus $status): void
    {
        $this->attached[$order->id] = $reference;

        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'payment_method_id' => $order->payment_method_id,
            'driver' => $this->code(),
            'type' => 'capture',
            'status' => 'success',
            'amount' => $order->price_amount,
            'currency_code' => $order->currency_code,
            'reference' => $reference,
        ]);
    }
}
