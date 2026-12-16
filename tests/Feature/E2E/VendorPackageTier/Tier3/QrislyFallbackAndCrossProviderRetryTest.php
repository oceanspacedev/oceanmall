<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier3;

use App\Actions\Orders\CancelOrderWithProviders;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Tests\Feature\E2E\VendorPackageTier\Support\KomerceHttpFakeBuilder;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;

final class QrislyFallbackAndCrossProviderRetryTest extends VendorPackageTierTestCase
{
    public function test_qrisly_401_and_403_fall_back_to_payment_api_down_to_1k_minimum(): void
    {
        $this->fixtures->manualOption->update(['price' => 0]);

        foreach ([401, 403] as $status) {
            $this->applyTier('payment_and_qrisly')
                ->withQrislyEntitled(false, $status, 'Invalid API Key')
                ->withPaymentCreate([
                    'payment_id' => "KOMPAY-QRIS-FB-{$status}",
                    'qris_string' => "000201-FB-{$status}",
                    'amount' => 25000,
                ])
                ->apply();

            $product25k = $this->fixtures->createStockedProduct(25000, 10, 500);

            // API Rp 25,000 QRIS order falls back seamlessly to Payment API
            $apiUser = $this->apiCustomerWithCart($product25k);
            $this->apiSaveShippingAddress($apiUser, ['destination_id' => null, 'destination_label' => null])->assertOk();
            $this->apiPickShippingOption($apiUser, $this->fixtures->manualOption->id)->assertOk();

            $this->apiPlaceOrder($apiUser, $this->fixtures->paymentMethods['qris']->id)
                ->assertCreated()
                ->assertJsonPath('data.payment_action.kind', 'qr')
                ->assertJsonPath('data.payment_action.data.provider', 'payment_api')
                ->assertJsonPath('data.payment_action.data.payment_id', "KOMPAY-QRIS-FB-{$status}");

            $this->assertFalse($this->komerceProductEnabled('qrisly'));
        }

        // Web Rp 25,000 QRIS order also falls back to Payment API on QRISLY 403
        $this->applyTier('payment_and_qrisly')
            ->withQrislyEntitled(false, 403, 'Invalid API Key')
            ->withPaymentCreate([
                'payment_id' => 'KOMPAY-QRIS-WEB-FB',
                'qris_string' => '000201-WEB-FB',
                'amount' => 25000,
            ])
            ->apply();

        $product25k = $this->fixtures->createStockedProduct(25000, 10, 500);
        ['user' => $webUser] = $this->webCustomerWithCart($product25k);
        $this->webSaveShippingAddress($webUser, ['destination_id' => null, 'destination_label' => null])->assertRedirect(route('shop.checkout.index'));
        $this->webPickShippingOption($webUser, $this->fixtures->manualOption->id)->assertRedirect(route('shop.checkout.index'));

        $this->webPlaceOrder($webUser, $this->fixtures->paymentMethods['qris']->id)->assertRedirect();
        $webOrder = Order::query()->where('customer_id', $webUser->id)->latest('id')->firstOrFail();

        $this->webCheckoutSuccess($webUser, $webOrder)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('paymentAction.kind', 'qr')
                ->where('paymentAction.data.provider', 'payment_api')
                ->where('paymentAction.data.payment_id', 'KOMPAY-QRIS-WEB-FB')
            );

        // Rp 5,000 order when QRISLY returns 401 during placeOrder seamlessly falls back
        // to Payment API QRIS (Komerce official QRIS minimum is Rp 1,000)
        $this->applyTier('payment_and_qrisly')
            ->withQrislyEntitled(false, 401, 'Invalid API Key')
            ->withPaymentCreate([
                'payment_id' => 'KOMPAY-QRIS-5K-API-FB',
                'qris_string' => '000201-QRIS-5K-API-FALLBACK',
                'amount' => 5000,
            ])
            ->apply();

        $product5k = $this->fixtures->createStockedProduct(5000, 10, 500);
        $lowApiUser = $this->apiCustomerWithCart($product5k);
        $this->apiSaveShippingAddress($lowApiUser, ['destination_id' => null, 'destination_label' => null])->assertOk();
        $this->apiPickShippingOption($lowApiUser, $this->fixtures->manualOption->id)->assertOk();

        $this->apiPlaceOrder($lowApiUser, $this->fixtures->paymentMethods['qris']->id)
            ->assertCreated()
            ->assertJsonPath('data.payment_action.data.provider', 'payment_api')
            ->assertJsonPath('data.payment_action.data.payment_id', 'KOMPAY-QRIS-5K-API-FB');
    }

    public function test_cross_provider_qris_retry_both_directions_waits_for_the_old_qr_to_read_expired_then_settles_by_webhook(): void
    {
        $this->requireModules('Komerce');

        $this->fixtures->manualOption->update(['price' => 0]);
        $product25k = $this->fixtures->createStockedProduct(25000, 10, 500);

        // Direction 1 (Web): QRISLY -> Payment API once the old QR reads expired -> settled via signed Payment webhook
        $this->applyTier('payment_and_qrisly')
            ->withQrislyGenerate(['history_id' => 9101, 'final_amount' => 25001])
            ->withPaymentCreate([
                'payment_id' => 'KOMPAY-RETRY-1',
                'qris_string' => '000201-RETRY-PAYMENT-API',
                'amount' => 25000,
            ])
            ->withPaymentStatus('KOMPAY-RETRY-1', 'PAID', 25000)
            ->apply();

        ['user' => $webUser] = $this->webCustomerWithCart($product25k);
        $this->webSaveShippingAddress($webUser, ['destination_id' => null, 'destination_label' => null])->assertRedirect(route('shop.checkout.index'));
        $this->webPickShippingOption($webUser, $this->fixtures->manualOption->id)->assertRedirect(route('shop.checkout.index'));
        $this->webPlaceOrder($webUser, $this->fixtures->paymentMethods['qris']->id)->assertRedirect();

        $qrislyOrder = Order::query()->where('customer_id', $webUser->id)->latest('id')->firstOrFail();
        $qrislyMeta = json_decode((string) $qrislyOrder->metadata, true) ?: [];
        $this->assertSame('qrisly', data_get($qrislyMeta, 'komerce.provider'));

        // Revoke QRISLY mid-flight without flushing capability cache: the
        // old QR cannot be read, so no Payment API QR is opened next to it.
        $this->resetTierState(flushCache: false);
        $revokedQrisly = KomerceHttpFakeBuilder::forTier('payment_and_qrisly')
            ->withQrislyEntitled(false, 401, 'Invalid API Key')
            ->withPaymentCreate([
                'payment_id' => 'KOMPAY-RETRY-1',
                'qris_string' => '000201-RETRY-PAYMENT-API',
                'amount' => 25000,
            ])
            ->withPaymentStatus('KOMPAY-RETRY-1', 'PAID', 25000);
        $revokedQrisly->apply();

        $this->webRetryPayment($webUser, $qrislyOrder)->assertSessionHasErrors('payment');
        Http::assertNotSent(fn ($req): bool => str_contains($req->url(), '/api/v1/user/payment/create'));
        $this->assertSame('qrisly', data_get(json_decode((string) $qrislyOrder->fresh()->metadata, true), 'komerce.provider'));

        // The owner clears the QR id and keeps the QRISLY key: QRISLY reads
        // the old QR as expired, and the new QR comes from the Payment API.
        config(['komerce.qrisly_qris_id' => '']);
        $this->resetTierState(flushCache: false);
        $revokedQrisly->withQrislyStatus('9101', 'expired', 25001)->apply();

        $this->webRetryPayment($webUser, $qrislyOrder)
            ->assertRedirect(route('account.orders.show', $qrislyOrder))
            ->assertSessionHas('success');
        Http::assertSent(fn ($req): bool => str_contains($req->url(), '/qrisly/payment-status/9101'));

        $qrislyOrder->refresh();
        $retriedMeta = json_decode((string) $qrislyOrder->metadata, true) ?: [];
        $this->assertSame('payment_api', data_get($retriedMeta, 'komerce.provider'));
        $this->assertSame('KOMPAY-RETRY-1', data_get($retriedMeta, 'komerce.payment_ref'));

        $this->postSignedKomercePaymentWebhook([
            'payment_id' => 'KOMPAY-RETRY-1',
            'order_id' => $qrislyOrder->number,
            'status' => 'PAID',
            'amount' => 25000,
        ])->assertOk();
        $this->assertSame(PaymentStatus::Paid, $qrislyOrder->fresh()->payment_status);

        // Direction 2 (API): Payment API -> QRISLY on Payment API 401 -> settled via QRISLY webhook
        $this->applyTier('payment_and_qrisly')
            ->withQrislyGenerate(['history_id' => 9202, 'final_amount' => 25001])
            ->withQrislyStatus('9202', 'paid', 25001)
            ->apply();

        $apiUser = $this->fixtures->createVerifiedCustomer();
        ['order' => $paymentApiOrder] = $this->fixtures->createOrderWithShipment(
            $apiUser,
            [
                'status' => OrderStatus::New,
                'payment_status' => PaymentStatus::Pending,
                'payment_method_id' => $this->fixtures->paymentMethods['qris']->id,
                'price_amount' => 25000,
                'metadata' => [
                    'komerce' => [
                        'payment_type' => 'qris',
                        'provider' => 'payment_api',
                        'payment_ref' => 'KOMPAY-ORIG-QRIS',
                    ],
                ],
            ],
            [],
            ['amount' => 25000, 'reference' => 'KOMPAY-ORIG-QRIS'],
            $product25k,
        );

        // Revoke Payment API mid-flight while QRISLY remains active: the old
        // Payment API QR cannot be read, so no QRISLY QR is opened next to it.
        $this->resetTierState(flushCache: false);
        KomerceHttpFakeBuilder::forTier('payment_and_qrisly')
            ->withPaymentEntitled(false, 401, 'Invalid API key')
            ->withQrislyGenerate(['history_id' => 9202, 'final_amount' => 25001])
            ->withQrislyStatus('9202', 'paid', 25001)
            ->apply();

        $this->apiRetryPayment($apiUser, $paymentApiOrder->number)->assertStatus(422);
        Http::assertNotSent(fn ($req): bool => str_contains($req->url(), '/qrisly/generate-qris'));

        // The Payment API reads the old QR as expired: the new QR comes from QRISLY.
        $this->resetTierState(flushCache: false);
        KomerceHttpFakeBuilder::forTier('payment_and_qrisly')
            ->withPaymentStatus('KOMPAY-ORIG-QRIS', 'EXPIRED', 25000)
            ->withQrislyGenerate(['history_id' => 9202, 'final_amount' => 25001])
            ->withQrislyStatus('9202', 'paid', 25001)
            ->apply();

        $this->apiRetryPayment($apiUser, $paymentApiOrder->number)
            ->assertOk()
            ->assertJsonPath('data.payment_action.kind', 'qr')
            ->assertJsonPath('data.payment_action.data.provider', 'qrisly')
            ->assertJsonPath('data.payment_action.data.payment_id', '9202');

        $this->postQrislyWebhook([
            'event' => 'payment.success',
            'data' => ['history_id' => '9202', 'status' => 'paid'],
        ])->assertOk();

        $this->assertSame(PaymentStatus::Paid, $paymentApiOrder->fresh()->payment_status);
        Http::assertSent(fn ($req): bool => str_contains($req->url(), '/qrisly/payment-status/9202'));
    }

    public function test_staff_and_customer_cancel_unpaid_qrisly_order_locally_only_once_its_qr_cannot_be_read_at_all(): void
    {
        $this->requireModules('Komerce');

        // 1. Starter tier: Payment API enabled, QRISLY disabled (no key / unentitled)
        $this->applyTier('starter');

        $product = $this->fixtures->createStockedProduct(5000, 10, 500);
        $customer = $this->fixtures->createVerifiedCustomer();

        ['order' => $staffOrder] = $this->fixtures->createOrderWithShipment(
            $customer,
            [
                'status' => OrderStatus::New,
                'payment_status' => PaymentStatus::Pending,
                'payment_method_id' => $this->fixtures->paymentMethods['qris']->id,
                'price_amount' => 5000,
                'metadata' => [
                    'komerce' => [
                        'payment_type' => 'qris',
                        'provider' => 'qrisly',
                        'payment_ref' => '9404',
                        'payment_instructions' => [
                            'payment_id' => '9404',
                            'payment_type' => 'qris',
                            'provider' => 'qrisly',
                        ],
                    ],
                ],
            ],
            [],
            ['amount' => 5000, 'reference' => '9404'],
            $product,
        );
        $product->decreaseStock($this->fixtures->inventory->id, 1);

        ['order' => $customerOrder] = $this->fixtures->createOrderWithShipment(
            $customer,
            [
                'status' => OrderStatus::New,
                'payment_status' => PaymentStatus::Pending,
                'payment_method_id' => $this->fixtures->paymentMethods['qris']->id,
                'price_amount' => 5000,
                'metadata' => [
                    'komerce' => [
                        'payment_type' => 'qris',
                        'provider' => 'qrisly',
                        'payment_ref' => '9405',
                        'payment_instructions' => [
                            'payment_id' => '9405',
                            'payment_type' => 'qris',
                            'provider' => 'qrisly',
                        ],
                    ],
                ],
            ],
            [],
            ['amount' => 5000, 'reference' => '9405'],
            $product,
        );
        $product->decreaseStock($this->fixtures->inventory->id, 1);

        $cancelledByStaff = resolve(CancelOrderWithProviders::class)->handle($staffOrder);
        $this->assertSame(OrderStatus::Cancelled, $cancelledByStaff->status);
        $this->assertSame(PaymentStatus::Voided, $cancelledByStaff->payment_status);

        $this->apiCancelOrder($customer, $customerOrder->number, 'Ganti metode')
            ->assertOk()
            ->assertJsonPath('data.status', OrderStatus::Cancelled->value)
            ->assertJsonPath('data.payment_status', PaymentStatus::Voided->value);

        $this->assertSame(10, $product->fresh()->stockInventory($this->fixtures->inventory->id));
        Http::assertNothingSent();

        // 2. Fail-closed preserved when QRISLY IS enabled and status lookup fails (500)
        $this->applyTier('payment_and_qrisly')
            ->withQrislyStatus('9406', 'paid', 5001, 500)
            ->apply();

        ['order' => $activeQrislyOrder] = $this->fixtures->createOrderWithShipment(
            $customer,
            [
                'status' => OrderStatus::New,
                'payment_status' => PaymentStatus::Pending,
                'payment_method_id' => $this->fixtures->paymentMethods['qris']->id,
                'price_amount' => 5000,
                'metadata' => [
                    'komerce' => [
                        'payment_type' => 'qris',
                        'provider' => 'qrisly',
                        'payment_ref' => '9406',
                        'payment_instructions' => [
                            'payment_id' => '9406',
                            'payment_type' => 'qris',
                            'provider' => 'qrisly',
                        ],
                    ],
                ],
            ],
            [],
            ['amount' => 5000, 'reference' => '9406'],
            $product,
        );

        $this->apiCancelOrder($customer, $activeQrislyOrder->number)->assertStatus(422);
        $this->assertSame(OrderStatus::New, $activeQrislyOrder->fresh()->status);

        try {
            resolve(CancelOrderWithProviders::class)->handle($activeQrislyOrder);
            $this->fail('Expected RuntimeException when QRISLY is enabled and lookup fails.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(OrderStatus::New, $activeQrislyOrder->fresh()->status);

        // 3. Mid-flight passive 401 revocation on QRISLY while Payment API remains active:
        //    the QR may still be paid, so the cancel stays refused while its key is set.
        $this->applyTier('payment_and_qrisly')
            ->withQrislyEntitled(false, 401, 'Invalid API Key')
            ->apply();

        $this->apiCancelOrder($customer, $activeQrislyOrder->number)->assertStatus(422);
        $this->assertFalse($this->komerceProductEnabled('qrisly'));
        $this->assertTrue($this->komerceProductEnabled('payment'));

        $this->apiCancelOrder($customer, $activeQrislyOrder->number)->assertStatus(422);
        $this->assertSame(OrderStatus::New, $activeQrislyOrder->fresh()->status);

        // Once the owner removes the QRISLY key nothing can read the QR: the cancel is local.
        config(['komerce.qrisly_api_key' => '', 'komerce.qrisly_qris_id' => '']);

        $this->apiCancelOrder($customer, $activeQrislyOrder->number)
            ->assertOk()
            ->assertJsonPath('data.status', OrderStatus::Cancelled->value);
    }
}
