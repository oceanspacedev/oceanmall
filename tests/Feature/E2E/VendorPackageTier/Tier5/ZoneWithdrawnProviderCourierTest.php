<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier5;

use App\Models\OrderShipment;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Events\Orders\OrderPaid;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Payment\Facades\Payment;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;
use Tests\Support\CardPayDriver;

/**
 * Staff stop delivering to the buyer's destination (zone switched off, or the
 * country taken out of it) after a Komerce courier was quoted for it: no
 * path writes an order for it, a card paid before the order included.
 */
final class ZoneWithdrawnProviderCourierTest extends VendorPackageTierTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireModules('Komerce');
    }

    #[DataProvider('withdrawals')]
    public function test_a_card_return_places_no_order_to_a_destination_the_zone_stopped_serving(string $withdrawal): void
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
     * Rp100.000 of goods plus the Rp12.000 JNE quote, paid in the embedded
     * card form before the order exists.
     *
     * @return array{CardPayDriver, User}
     */
    private function cardPreparedForJne(): array
    {
        $this->applyTier('delivery_only', ['shopper.payment.provider' => 'cardpay', 'shopper.payment.drivers.cardpay.enabled' => true]);
        $card = new CardPayDriver;
        $card->refunds = true;
        Payment::extend('cardpay', static fn (): CardPayDriver => $card);
        $method = PaymentMethod::factory()->create(['driver' => 'cardpay', 'is_enabled' => true]);
        $this->fixtures->zone->paymentMethods()->attach($method->id);

        ['user' => $buyer] = $this->webCustomerWithCart($this->fixtures->createStockedProduct(100000, 10, 500), 1, 100000);
        $this->webSaveShippingAddress($buyer)->assertSessionHasNoErrors();
        $this->webPickShippingOption($buyer, 'jne:JNEFlat')->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $method->id])->assertSessionHasNoErrors();
        $this->assertSame([112000], $card->preparedAmounts);

        return [$card, $buyer];
    }

    private function withdraw(string $withdrawal): void
    {
        match ($withdrawal) {
            'disabled' => $this->fixtures->zone->update(['is_enabled' => false]),
            'country-removed' => $this->fixtures->zone->countries()->detach($this->fixtures->country->id),
        };
    }
}
