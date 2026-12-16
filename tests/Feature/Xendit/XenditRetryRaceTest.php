<?php

declare(strict_types=1);

namespace Tests\Feature\Xendit;

use App\Actions\Orders\MarkOrderPaid;
use App\Actions\Orders\RetryOrderPayment;
use App\Payment\Exceptions\PaymentRetryRefused;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Payment\Models\PaymentTransaction;
use Tests\Feature\Xendit\Concerns\FakesXendit;
use Tests\TestCase;

/**
 * "Pay again" writes the new invoice under the order row lock: an invoice
 * created while the order was settled is expired again and never recorded
 * or shown.
 */
final class XenditRetryRaceTest extends TestCase
{
    use FakesXendit;
    use RefreshDatabase;

    private ?int $settleDuringCreate = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureXendit();

        // Registered before the stateful fake, so it runs first and lets it answer.
        Http::fake(function (Request $request) {
            if ($this->settleDuringCreate !== null && $request->method() === 'POST' && str_ends_with($request->url(), '/v2/invoices')) {
                resolve(MarkOrderPaid::class)->handle(Order::query()->findOrFail($this->settleDuringCreate), 'xendit', 'inv_1', 150000);
                $this->settleDuringCreate = null;
            }

            return null;
        });
        $this->fakeXenditApi();
    }

    public function test_an_invoice_created_while_the_order_was_settled_is_expired_and_never_recorded(): void
    {
        $order = $this->xenditOrder('inv_1', 150000, ['expiry_date' => now()->subMinute()->toIso8601String()]);
        $this->putXenditInvoice('inv_1', ['status' => 'EXPIRED']);
        $this->settleDuringCreate = $order->id;

        try {
            resolve(RetryOrderPayment::class)->handle($order);
            $this->fail('A new invoice was kept for a paid order.');
        } catch (PaymentRetryRefused $e) {
            $this->assertSame(PaymentRetryRefused::ALREADY_PAID, $e->reason);
        }

        $order->refresh();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame('inv_1', json_decode((string) $order->getAttribute('metadata'), true)['xendit']['invoice_id']);
        $this->assertSame('EXPIRED', $this->xenditInvoices['inv_new_1']['status']);
        $this->assertFalse(PaymentTransaction::query()->where('order_id', $order->id)->where('reference', 'inv_new_1')->exists());
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/invoices/inv_new_1/expire!'));
    }

    public function test_an_invoice_created_for_an_order_still_unpaid_is_recorded_under_the_lock(): void
    {
        $order = $this->xenditOrder('inv_1', 150000, ['expiry_date' => now()->subMinute()->toIso8601String()]);
        $this->putXenditInvoice('inv_1', ['status' => 'EXPIRED']);

        resolve(RetryOrderPayment::class)->handle($order);

        $this->assertSame('PENDING', $this->xenditInvoices['inv_new_1']['status']);
        $this->assertSame('inv_new_1', json_decode((string) $order->refresh()->getAttribute('metadata'), true)['xendit']['invoice_id']);
        $this->assertTrue(PaymentTransaction::query()->where('order_id', $order->id)->where('reference', 'inv_new_1')->exists());
    }
}
