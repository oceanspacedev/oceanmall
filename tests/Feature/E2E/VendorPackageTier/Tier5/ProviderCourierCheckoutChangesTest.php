<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier5;

use App\CheckoutSession;
use App\Models\CartCheckout;
use App\Models\OrderShipment;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Events\Orders\OrderPaid;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Payment\Facades\Payment;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;
use Tests\Support\CardPayDriver;

/**
 * What changes after a Komerce courier was quoted for the buyer's address.
 * Staff stop delivering there (zone switched off, or the country taken out
 * of it) or withdraw the courier (switched off, or taken out of the zone):
 * no path writes an order for it, a card paid before the order included,
 * and the buyer picks a courier again. A card pays for the destination it was prepared for, and only
 * a real change of destination voids it.
 */
final class ProviderCourierCheckoutChangesTest extends VendorPackageTierTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireModules('Komerce');
    }

    #[DataProvider('withdrawals')]
    #[DataProvider('courierKinds')]
    public function test_a_card_return_places_no_order_for_a_delivery_staff_withdrew(string $withdrawal): void
    {
        [$card] = $this->cardPreparedForJne();

        $this->withdraw($withdrawal);
        Event::fake([OrderPaid::class]);

        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))
            ->assertSessionHasErrors('order');

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, OrderShipment::query()->count());
        $this->assertSame(['card_1' => 112000], $card->refunded);
    }

    /**
     * @param  array<string, string>  $change
     */
    #[DataProvider('otherDestinations')]
    public function test_a_card_prepared_for_one_destination_never_pays_for_another(array $change): void
    {
        [$card, $buyer] = $this->cardPreparedForJne();

        $this->webSaveShippingAddress($buyer, $change)->assertSessionHasNoErrors();
        $this->webPickShippingOption($buyer, 'jne:JNEFlat')->assertSessionHasNoErrors();
        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']));

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(['card_1' => 112000], $card->refunded);
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function otherDestinations(): array
    {
        return [
            'another district' => [['destination_id' => '17602', 'destination_label' => 'KEBON KELAPA, GAMBIR, JAKARTA PUSAT, DKI JAKARTA, 10120']],
            'another pin point' => [['pin_point' => '-6.2000,106.8166']],
        ];
    }

    public function test_a_saved_address_tapped_again_after_the_plan_gained_delivery_keeps_the_card(): void
    {
        // On the Starter plan RajaOngkir Cost picked the district.
        $this->applyTier('starter');
        ['user' => $buyer] = $this->webCustomerWithCart($this->fixtures->createStockedProduct(100000, 10, 500), 1, 100000);
        $this->webSaveShippingAddress($buyer)->assertSessionHasNoErrors();

        // A later visit, Komerce Delivery now quotes: checkout applies the saved address by itself.
        [$card, $method] = $this->sellWithCard();
        CartCheckout::query()->delete();
        session()->forget(CheckoutSession::KEY);
        $this->webLoadCheckout($buyer)->assertOk();
        $this->webPickShippingOption($buyer, 'jne:JNEFlat')->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.prepare-payment'), ['cart_id' => $this->shownCartId(), 'payment_method_id' => $method->id])->assertSessionHasNoErrors();

        // The buyer taps that address: the form posts its district and pin point back.
        $this->webSaveShippingAddress($buyer)->assertSessionHasNoErrors();
        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))->assertSessionHasNoErrors();

        $this->assertSame([], $card->refunded);
        $this->assertSame(PaymentStatus::Paid, Order::query()->sole()->payment_status);
    }

    #[DataProvider('courierWithdrawals')]
    public function test_web_places_no_order_for_a_courier_staff_withdrew(string $tier, string $service, string $withdrawal): void
    {
        $this->applyTier($tier);
        ['user' => $buyer] = $this->webCustomerWithCart($this->fixtures->createStockedProduct(100000, 10, 500), 1, 100000);
        $this->webSaveShippingAddress($buyer)->assertSessionHasNoErrors();
        $this->webPickShippingOption($buyer, $service)->assertSessionHasNoErrors();
        $this->webLoadCheckout($buyer, 3)->assertOk();

        $this->withdraw($withdrawal);

        $this->webPlaceOrder($buyer, $this->fixtures->paymentMethods['manual']->id)
            ->assertSessionHasErrors(['order' => 'Opsi pengiriman yang dipilih sudah tidak tersedia.']);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, OrderShipment::query()->count());

        $this->webLoadCheckout($buyer, 3)->assertOk();
        $this->assertNull(data_get($this->cartCheckout(), 'shipping_option'));
    }

    #[DataProvider('courierWithdrawals')]
    public function test_app_places_no_order_for_a_courier_staff_withdrew(string $tier, string $service, string $withdrawal): void
    {
        $this->applyTier($tier);
        $buyer = $this->apiCustomerWithCart($this->fixtures->createStockedProduct(100000, 10, 500));
        $this->apiSaveShippingAddress($buyer)->assertOk();
        $this->apiPickShippingOption($buyer, $service)->assertOk();
        $this->apiLoadCheckout($buyer)->assertOk()->assertJsonPath('data.shipping_option.service_code', $service);

        $this->withdraw($withdrawal);

        $this->apiPlaceOrder($buyer, $this->fixtures->paymentMethods['manual']->id)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Opsi pengiriman yang dipilih sudah tidak tersedia.');
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, OrderShipment::query()->count());

        $this->apiLoadCheckout($buyer)->assertOk()->assertJsonPath('data.shipping_option', null);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function courierWithdrawals(): array
    {
        $cases = [];

        foreach (['RajaOngkir Cost' => ['starter', 'jne:REG'], 'Komerce Delivery' => ['delivery_only', 'jne:JNEFlat']] as $plan => [$tier, $service]) {
            foreach (self::courierKinds() as $label => [$withdrawal]) {
                $cases["$plan, $label"] = [$tier, $service, $withdrawal];
            }
        }

        return $cases;
    }

    #[DataProvider('withdrawals')]
    public function test_web_places_no_order_for_a_courier_to_a_destination_the_zone_stopped_serving(string $withdrawal): void
    {
        $this->applyTier('delivery_only');
        ['user' => $buyer] = $this->webCustomerWithCart($this->fixtures->createStockedProduct(100000, 10, 500), 1, 100000);
        $this->webSaveShippingAddress($buyer)->assertSessionHasNoErrors();
        $this->webPickShippingOption($buyer, 'jne:JNEFlat')->assertSessionHasNoErrors();

        $this->withdraw($withdrawal);

        $this->webPlaceOrder($buyer, $this->fixtures->paymentMethods['manual']->id)->assertSessionHasErrors();
        $this->assertSame(0, Order::query()->count());
    }

    #[DataProvider('withdrawals')]
    public function test_app_places_no_order_for_a_courier_to_a_destination_the_zone_stopped_serving(string $withdrawal): void
    {
        $this->applyTier('delivery_only');
        $buyer = $this->apiCustomerWithCart($this->fixtures->createStockedProduct(100000, 10, 500));
        $this->apiSaveShippingAddress($buyer)->assertOk();
        $this->apiPickShippingOption($buyer, 'jne:JNEFlat')->assertOk();

        $this->withdraw($withdrawal);

        $this->apiPlaceOrder($buyer, $this->fixtures->paymentMethods['manual']->id)->assertUnprocessable();
        $this->assertSame(0, Order::query()->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function withdrawals(): array
    {
        return ['zone switched off' => ['disabled'], 'country taken out of the zone' => ['country-removed']];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function courierKinds(): array
    {
        return ['courier switched off' => ['courier-disabled'], 'courier taken out of the zone' => ['courier-detached']];
    }

    /**
     * Rp100.000 of goods plus the Rp12.000 JNE quote, paid in the embedded
     * card form before the order exists.
     *
     * @return array{CardPayDriver, User}
     */
    private function cardPreparedForJne(): array
    {
        [$card, $method] = $this->sellWithCard();

        ['user' => $buyer] = $this->webCustomerWithCart($this->fixtures->createStockedProduct(100000, 10, 500), 1, 100000);
        $this->webSaveShippingAddress($buyer)->assertSessionHasNoErrors();
        $this->webPickShippingOption($buyer, 'jne:JNEFlat')->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.prepare-payment'), ['cart_id' => $this->shownCartId(), 'payment_method_id' => $method->id])->assertSessionHasNoErrors();
        $this->assertSame([112000], $card->preparedAmounts);

        return [$card, $buyer];
    }

    /**
     * Komerce Delivery quotes, an embedded card gateway takes payments.
     *
     * @return array{CardPayDriver, PaymentMethod}
     */
    private function sellWithCard(): array
    {
        $this->applyTier('delivery_only', ['shopper.payment.provider' => 'cardpay', 'shopper.payment.drivers.cardpay.enabled' => true]);
        $card = new CardPayDriver;
        $card->refunds = true;
        Payment::extend('cardpay', static fn (): CardPayDriver => $card);
        $method = PaymentMethod::factory()->create(['driver' => 'cardpay', 'is_enabled' => true]);
        $this->fixtures->zone->paymentMethods()->attach($method->id);

        return [$card, $method];
    }

    private function withdraw(string $withdrawal): void
    {
        match ($withdrawal) {
            'disabled' => $this->fixtures->zone->update(['is_enabled' => false]),
            'country-removed' => $this->fixtures->zone->countries()->detach($this->fixtures->country->id),
            'courier-disabled' => $this->fixtures->carriers['jne']->update(['is_enabled' => false]),
            'courier-detached' => $this->fixtures->zone->carriers()->detach($this->fixtures->carriers['jne']->id),
        };
    }
}
