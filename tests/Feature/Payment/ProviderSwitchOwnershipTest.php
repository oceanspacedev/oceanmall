<?php

declare(strict_types=1);

namespace Tests\Feature\Payment;

use App\Actions\Account\UploadPaymentProof;
use App\Actions\Orders\RecordOrderRefund;
use App\Actions\Orders\RemitCodOrder;
use App\Actions\Orders\RetryOrderPayment;
use App\Livewire\Shopper\Pages\OrderDetail;
use App\Livewire\Shopper\Pages\Settings\PaymentMethods;
use App\Models\User;
use App\Payment\Contracts\RetriesPayments;
use App\Payment\Contracts\ServicesIssuedPayments;
use App\Payment\Exceptions\PaymentRetryRefused;
use App\Payment\PaymentActions;
use App\Support\OrderPaymentType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Payment\DataTransferObjects\PaymentResult;
use Shopper\Payment\DataTransferObjects\WebhookResult;
use Shopper\Payment\Drivers\Driver;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Facades\Payment;
use Shopper\Payment\Models\PaymentTransaction;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * An order belongs to the gateway that issued its payment, whatever its
 * payment method row says now: retry, proof upload, staff mark-paid and the
 * expiry run all follow that gateway, and staff cannot move a method (and
 * with it every order placed through it) to another gateway.
 */
final class ProviderSwitchOwnershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_gateway_that_issued_the_payment_owns_the_order_over_its_method_row(): void
    {
        $payments = resolve(PaymentActions::class);
        $komerceMethod = $this->method('komerce');

        $issued = $this->order($komerceMethod);
        $this->transaction($issued, 'xendit', 'inv-owned-1');
        $this->assertSame('xendit', $payments->driverCode($issued));

        $placed = $this->order($komerceMethod, ['payment' => ['driver' => 'midtrans']]);
        $this->assertSame('midtrans', $payments->driverCode($placed));

        $this->assertSame('komerce', $payments->driverCode($this->order($komerceMethod)));
        $this->assertSame('manual', $payments->driverCode($this->order(null)));
    }

    public function test_a_proof_upload_follows_the_gateway_the_order_was_placed_with(): void
    {
        $upload = resolve(UploadPaymentProof::class);

        // Placed by Xendit; its method row was later turned into a manual transfer.
        $gatewayOrder = $this->order($this->method('manual'));
        $this->transaction($gatewayOrder, 'xendit', 'inv-proof-1');
        $this->assertFalse($upload->canUpload($gatewayOrder));

        // Placed as a manual transfer; its method row now names a gateway.
        $manualOrder = $this->order($this->method('xendit'), ['payment' => ['driver' => 'manual']]);
        $this->assertTrue($upload->canUpload($manualOrder));
    }

    public function test_pay_again_is_offered_neither_for_an_authorized_order_nor_through_a_switched_off_gateway(): void
    {
        $this->requireModules('Komerce');

        config([
            'komerce.payment_api_key' => 'payment-key',
            'komerce.payment_base_url' => 'https://payment.example.invalid',
            'shopper.payment.drivers.komerce.enabled' => true,
        ]);
        $payments = resolve(PaymentActions::class);
        $method = $this->method('komerce', ['payment_type' => 'bank_transfer', 'channel_code' => 'BCA']);

        $pending = $this->order($method, ['komerce' => ['provider' => 'payment_api', 'payment_type' => 'bank_transfer', 'payment_ref' => 'KOMPAY-OWN-1']]);
        $this->transaction($pending, 'komerce', 'KOMPAY-OWN-1');
        $this->assertTrue($payments->canRetry($pending), 'The control order is retriable.');

        $authorized = $this->order($method, ['komerce' => ['provider' => 'payment_api', 'payment_type' => 'bank_transfer', 'payment_ref' => 'KOMPAY-OWN-2']]);
        $this->transaction($authorized, 'komerce', 'KOMPAY-OWN-2');
        $authorized->forceFill(['payment_status' => PaymentStatus::Authorized])->save();
        $this->assertFalse($payments->canRetry($authorized));

        config(['shopper.payment.drivers.komerce.enabled' => false]);
        $this->assertFalse($payments->canRetry($pending->fresh()));
    }

    public function test_the_expiry_run_leaves_an_order_that_moved_to_another_gateway_to_that_gateway(): void
    {
        $this->requireModules('Komerce', 'Xendit');

        // Komerce keyless: its unpaid orders are cancelled locally a day past their expiry.
        config(['komerce.payment_api_key' => '', 'komerce.qrisly_api_key' => '', 'komerce.qrisly_qris_id' => '']);
        $method = $this->method('komerce');
        $expired = ['komerce' => ['payment_ref' => 'KOMPAY-EXP', 'expiry_date' => now()->subDays(2)->toDateTimeString()]];

        $moved = $this->order($method, $expired);
        $this->transaction($moved, 'komerce', 'KOMPAY-EXP-1', TransactionStatus::Failed);
        $this->transaction($moved, 'xendit', 'inv-moved-1');

        $stayed = $this->order($method, $expired);
        $this->transaction($stayed, 'komerce', 'KOMPAY-EXP-2');

        $this->artisan('orders:expire-unpaid')->assertSuccessful();

        // Its Xendit invoice is placed today: Xendit expires it, not Komerce.
        $this->assertSame(OrderStatus::New, $moved->fresh()->status);
        $this->assertSame(OrderStatus::Cancelled, $stayed->fresh()->status);
    }

    public function test_staff_cannot_mark_a_gateway_order_paid_by_hand(): void
    {
        $this->requireModules('Xendit');

        $staff = $this->admin();
        config(['xendit.secret_key' => '', 'shopper.payment.drivers.stripe.enabled' => true]);

        $cardOrder = $this->order($this->method('stripe'));
        $this->transaction($cardOrder, 'stripe', 'pi_owned_1');

        // A gateway whose key is gone offers no sync: it must not fall back to a hand confirmation.
        $keylessOrder = $this->order($this->method('xendit'));
        $this->transaction($keylessOrder, 'xendit', 'inv-keyless-1');

        foreach ([$cardOrder, $keylessOrder] as $order) {
            Livewire::actingAs($staff)->test(OrderDetail::class, ['order' => $order])
                ->assertActionHidden('markPaid');

            $this->assertSame(PaymentStatus::Pending, $order->fresh()->payment_status);
            $this->assertFalse(PaymentTransaction::query()->where('order_id', $order->id)->where('type', TransactionType::Capture)->exists());
        }

        $manualOrder = $this->order($this->method('manual'));
        Livewire::actingAs($staff)->test(OrderDetail::class, ['order' => $manualOrder])
            ->assertActionVisible('markPaid');
    }

    public function test_a_gateway_order_whose_method_was_edited_to_cash_on_delivery_is_not_confirmed_by_hand(): void
    {
        $staff = $this->admin();
        config(['shopper.payment.drivers.stripe.enabled' => true]);

        // The card method's metadata was edited to COD after the order was placed.
        $cardOrder = $this->order($this->method('stripe', ['payment_type' => 'cod']));
        $this->transaction($cardOrder, 'stripe', 'pi_cod_edit_1');

        $this->assertFalse(OrderPaymentType::isCod($cardOrder));
        $this->assertFalse(OrderPaymentType::canFulfill($cardOrder), 'An unpaid card order does not ship as cash on delivery.');

        Livewire::actingAs($staff)->test(OrderDetail::class, ['order' => $cardOrder])
            ->assertActionDisabled('markPaid')
            ->callAction('markPaid', data: ['reference' => 'COD-EDIT-1']);

        $this->assertSame(PaymentStatus::Pending, $cardOrder->fresh()->payment_status);
        $this->assertFalse(PaymentTransaction::query()->where('order_id', $cardOrder->id)->where('type', TransactionType::Capture)->exists());

        // Cash on delivery placed by hand is still confirmed by hand.
        $codOrder = $this->order($this->method('manual', ['payment_type' => 'cod']));
        $this->assertTrue(OrderPaymentType::isCod($codOrder));

        Livewire::actingAs($staff)->test(OrderDetail::class, ['order' => $codOrder])
            ->assertActionEnabled('markPaid')
            ->callAction('markPaid', data: ['reference' => 'COD-REMIT-1']);

        $this->assertSame(PaymentStatus::Paid, $codOrder->fresh()->payment_status);
    }

    public function test_a_refund_and_the_api_order_name_the_gateway_that_took_the_payment(): void
    {
        // Paid by card; its method row now names Komerce.
        $order = $this->order($this->method('komerce'));
        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'payment_method_id' => $order->payment_method_id,
            'driver' => 'stripe',
            'type' => TransactionType::Capture,
            'status' => TransactionStatus::Success,
            'amount' => 150000,
            'currency_code' => 'IDR',
            'reference' => 'pi_refund_owned_1',
        ]);
        $order->forceFill(['status' => OrderStatus::Processing, 'payment_status' => PaymentStatus::Paid])->save();

        $refund = resolve(RecordOrderRefund::class)->handle(
            order: $order,
            amount: 50000,
            reason: 'Sebagian barang kosong.',
            actor: User::factory()->create(),
            method: 'manual_bank_transfer',
        );

        $this->assertSame('stripe', $refund->driver);
        $this->actingAs($order->customer, 'sanctum')
            ->getJson('/api/v1/orders/'.$order->number)
            ->assertOk()
            ->assertJsonPath('data.payment_driver', 'stripe');
    }

    public function test_staff_cannot_move_a_payment_method_to_another_gateway(): void
    {
        $staff = $this->admin();
        $method = $this->method('xendit');

        Livewire::actingAs($staff)->test(PaymentMethods::class)
            ->callTableAction('edit', $method, data: ['title' => 'Kartu Kredit', 'driver' => 'manual'])
            ->assertHasNoTableActionErrors();

        $method->refresh();
        $this->assertSame('Kartu Kredit', $method->title);
        $this->assertSame('xendit', $method->driver);
    }

    public function test_a_gateway_order_with_cod_metadata_is_never_classified_as_cod_or_remittable_by_hand(): void
    {
        $method = $this->method('stripe', ['payment_type' => 'cod']);
        $order = $this->order($method, ['payment' => ['driver' => 'stripe', 'payment_type' => 'cod']]);

        $this->assertFalse(OrderPaymentType::isCod($order));
        $this->assertFalse(OrderPaymentType::canFulfill($order));

        $this->expectException(RuntimeException::class);
        resolve(RemitCodOrder::class)->handle($order, $this->admin(), 'Cash collected');
    }

    public function test_a_driver_that_only_services_issued_payments_cannot_retry_while_unconfigured(): void
    {
        $driver = new class extends Driver implements RetriesPayments, ServicesIssuedPayments
        {
            public bool $retried = false;

            public function code(): string
            {
                return 'serviceonly';
            }

            public function name(): string
            {
                return 'Service Only';
            }

            public function logo(): ?string
            {
                return null;
            }

            public function isConfigured(): bool
            {
                return false;
            }

            public function canServiceIssuedPayments(): bool
            {
                return true;
            }

            public function supportsWebhooks(): bool
            {
                return false;
            }

            public function supportsRefunds(): bool
            {
                return false;
            }

            public function initiatePayment(int $amount, string $currency, array $context = []): PaymentResult
            {
                return new PaymentResult(success: false, status: 'failed');
            }

            public function handleWebhook(array $payload, array $headers = []): WebhookResult
            {
                return WebhookResult::ignored();
            }

            public function canRetryPayment(Order $order): bool
            {
                return true;
            }

            public function retryPayment(Order $order): void
            {
                $this->retried = true;
            }
        };

        Payment::extend('serviceonly', static fn () => $driver);
        config()->set('shopper.payment.drivers.serviceonly.enabled', true);

        $order = $this->order($this->method('serviceonly'), ['payment' => ['driver' => 'serviceonly']]);

        $this->assertFalse(resolve(PaymentActions::class)->canRetry($order));

        try {
            resolve(RetryOrderPayment::class)->handle($order);
            $this->fail('An unconfigured driver that only services issued payments must not retry.');
        } catch (PaymentRetryRefused) {
            $this->assertFalse($driver->retried);
        }
    }

    /**
     * @param  array<string, string>  $metadata
     */
    private function method(string $driver, array $metadata = []): PaymentMethod
    {
        return PaymentMethod::factory()->create([
            'driver' => $driver,
            'slug' => $driver.'-'.uniqid(),
            'is_enabled' => true,
            'metadata' => json_encode($metadata),
        ]);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function order(?PaymentMethod $method, array $metadata = []): Order
    {
        return Order::factory()->create([
            'number' => 'ORD-OWN-'.uniqid(),
            'customer_id' => User::factory()->create()->id,
            'currency_code' => 'IDR',
            'price_amount' => 150000,
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
            'payment_method_id' => $method?->id,
            'metadata' => json_encode($metadata),
            'created_at' => now(),
        ]);
    }

    private function transaction(Order $order, string $driver, string $reference, TransactionStatus $status = TransactionStatus::Pending): void
    {
        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'payment_method_id' => $order->payment_method_id,
            'driver' => $driver,
            'type' => TransactionType::Initiate,
            'status' => $status,
            'amount' => (int) $order->price_amount,
            'currency_code' => 'IDR',
            'reference' => $reference,
        ]);
    }

    private function admin(): User
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }
}
