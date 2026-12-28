<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Actions\Cpanel\ResolveDisputeWithRefund;
use App\Actions\Orders\RecordOrderRefund;
use App\Actions\Orders\RecordPaymentDispute;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Tests\TestCase;

/**
 * "Net Dibayar" on the invoice is what the buyer paid for the order once money
 * went back. An order that never took its payment (voided, then paid late) has
 * none: the money sent back came out of the late payment. The order page and
 * the app follow the same rule (paidAfterRefunds() on web and in the app).
 */
final class InvoiceNetPaidTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return iterable<string, array{0: string, 1: int, 2: PaymentStatus, 3: int|null}>
     */
    public static function refunds(): iterable
    {
        // what happened, money sent back, payment status after it, net paid (null: none)
        yield 'a late payment refunded in full' => ['late-full', 150000, PaymentStatus::Voided, null];
        yield 'a late payment refunded in part' => ['late-part', 100000, PaymentStatus::Voided, null];
        yield 'a late payment not refunded' => ['late-open', 0, PaymentStatus::Voided, null];
        yield 'a paid order refunded in part' => ['paid-part', 50000, PaymentStatus::PartiallyRefunded, 161000];
        yield 'a paid order refunded in full' => ['paid-full', 211000, PaymentStatus::Refunded, 0];
    }

    #[DataProvider('refunds')]
    public function test_the_invoice_states_a_net_payment_only_for_an_order_that_was_paid(string $case, int $refunded, PaymentStatus $status, ?int $netPaid): void
    {
        Queue::fake();
        $customer = User::factory()->create(['email_verified_at' => now()]);
        $staff = User::factory()->create();
        $late = str_starts_with($case, 'late-');
        $order = Order::factory()->create([
            'number' => 'ORD-NET-1',
            'customer_id' => $customer->id,
            'shipping_option_id' => null,
            'status' => $late ? OrderStatus::Cancelled : OrderStatus::Completed,
            'payment_status' => $late ? PaymentStatus::Voided : PaymentStatus::Paid,
            'paid_at' => $late ? null : now(),
            'price_amount' => 211000,
            'tax_amount' => 0,
            'currency_code' => 'IDR',
        ]);
        $product = Product::factory()->standard()->create();
        $order->items()->create([
            'name' => 'Jam Tangan', 'sku' => 'JAM-1', 'quantity' => 2, 'unit_price_amount' => 100000,
            'product_type' => $product->getMorphClass(), 'product_id' => $product->id,
        ]);

        if ($late) {
            $dispute = resolve(RecordPaymentDispute::class)->handle(
                order: $order,
                driver: 'manual',
                type: 'paid_after_cancellation',
                reference: 'LATE-1',
                amount: $case === 'late-part' ? null : 150000,
                currencyCode: 'IDR',
            );
            if ($case !== 'late-open') {
                resolve(ResolveDisputeWithRefund::class)->handle($dispute, $staff, $case === 'late-part' ? $refunded : null, 'TRF-LATE-1', 'Dikembalikan');
            }
        } else {
            resolve(RecordOrderRefund::class)->handle($order, $refunded, 'Retur', $staff, reference: 'TRF-1');
        }

        $this->assertSame($status, $order->refresh()->payment_status);
        $money = static fn (int $amount): string => 'Rp'.number_format($amount, 0, ',', '.');

        $invoice = $this->actingAs($customer)->get(route('account.orders.invoice', $order))->assertOk();
        $pdf = (string) $this->actingAs($customer)->get(route('account.orders.invoice', ['order' => $order, 'download' => 1]))
            ->assertOk()
            ->getContent();

        if ($refunded > 0) {
            $invoice->assertSeeInOrder(['Total Tagihan', 'Rp211.000', 'Total Refund Disetujui', '-'.$money($refunded)]);
            $this->assertMatchesRegularExpression('/\(Total Refund Disetujui\).*?\(-'.preg_quote($money($refunded), '/').'\)/s', $pdf);
        }

        if ($netPaid === null) {
            $invoice->assertDontSee('Net Dibayar');
            $this->assertStringNotContainsString('Net Dibayar', $pdf);
        } else {
            $invoice->assertSeeInOrder(['Net Dibayar', $money($netPaid)]);
            $this->assertMatchesRegularExpression('/\(Net Dibayar\).*?\('.preg_quote($money($netPaid), '/').'\)/s', $pdf);
        }

        // The order page and the app get what paidAfterRefunds() reads: the
        // status and the money sent back.
        $this->actingAs($customer)->get(route('account.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.payment_status', $status->value)
                ->where('refundedTotal', $refunded));
        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/orders/ORD-NET-1')
            ->assertOk()
            ->assertJsonPath('data.payment_status', $status->value)
            ->assertJsonPath('data.breakdown.refunded', $refunded);
    }
}
