<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\CheckoutSession;
use App\Models\Product;
use App\Models\User;
use App\Payment\ConfirmFirstAttempts;
use App\Payment\Contracts\ConfirmsBeforeOrder;
use App\Payment\Drivers\ConfirmFirstStripeDriver;
use App\Support\OrderPaymentType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Events\Orders\OrderPaid;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Shopper\Payment\DataTransferObjects\PaymentResult;
use Shopper\Payment\DataTransferObjects\WebhookResult;
use Shopper\Payment\Drivers\Driver;
use Shopper\Payment\Facades\Payment;
use Shopper\Payment\Models\PaymentTransaction;
use Tests\TestCase;

/**
 * Goal (b) for embedded-form gateways: any driver implementing
 * ConfirmsBeforeOrder (Stripe through ConfirmFirstStripeDriver, or e.g. a
 * Xendit cards driver) gets the confirm-first web checkout with no edit to
 * the generic checkout controller.
 */
final class ConfirmBeforeOrderTest extends TestCase
{
    use RefreshDatabase;

    private const array ADDRESS = [
        'first_name' => 'Budi',
        'last_name' => 'Santoso',
        'street_address' => 'Jl. Merdeka 1',
        'postal_code' => '45153',
        'city' => 'Cirebon',
        'phone_number' => '081234567890',
    ];

    /** The session the release before frozen card attempts wrote for card_1. */
    private const array FORM_OF_THE_PREVIOUS_RELEASE = [
        'driver' => 'cardpay',
        'reference' => 'card_1',
        'amount' => 65000,
        'currency' => 'IDR',
        'data' => ['client_secret' => 'cs_card_1'],
    ];

    private CardPayDriver $driver;

    private PaymentMethod $card;

    private CarrierOption $option;

    private Inventory $inventory;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        $this->driver = new CardPayDriver;
        $driver = $this->driver;
        Payment::extend('cardpay', static fn (): CardPayDriver => $driver);
        config()->set('shopper.payment.drivers.cardpay.enabled', true);

        $manifest = public_path('build/manifest.json');
        $this->withHeader('X-Inertia-Version', file_exists($manifest) ? hash_file('xxh128', $manifest) : '');

        $currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);

        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        $this->option = CarrierOption::query()->create([
            'carrier_id' => $carrier->id,
            'zone_id' => $zone->id,
            'name' => 'Reguler',
            'price' => 15000,
            'is_enabled' => true,
        ]);

        $this->card = PaymentMethod::factory()->create(['title' => 'Kartu', 'slug' => 'kartu', 'driver' => 'cardpay', 'is_enabled' => true]);
        $zone->paymentMethods()->attach($this->card->id);

        $this->inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
    }

    public function test_stripe_is_registered_with_the_confirm_first_contract(): void
    {
        $this->assertInstanceOf(ConfirmFirstStripeDriver::class, Payment::driver('stripe'));
        $this->assertInstanceOf(ConfirmsBeforeOrder::class, Payment::driver('stripe'));
        $this->assertSame('stripe', Payment::driver('stripe')->code());
    }

    public function test_any_confirm_first_driver_runs_the_embedded_flow_without_checkout_edits(): void
    {
        Event::fake([OrderPaid::class]);
        $this->checkoutUntilPayment();

        $this->get(route('shop.checkout.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('paymentOptions.0.driver', 'cardpay')
                ->where('paymentOptions.0.confirm_in_page', true)
                ->where('paymentAction', null));

        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('shop.checkout.index', ['step' => 3]));

        $this->assertSame([50000 + 15000], $this->driver->preparedAmounts);

        $this->get(route('shop.checkout.index', ['step' => 3]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('paymentAction.driver', 'cardpay')
                ->where('paymentAction.kind', 'client_secret')
                ->where('paymentAction.data.client_secret', 'cs_card_1')
                ->where('paymentAction.data.return_url', route('shop.checkout.confirm-return', ['driver' => 'cardpay'])));

        // The order is never created before the provider confirms.
        $this->post(route('shop.checkout.place-order'), ['payment_method_id' => $this->card->id, 'expected_total' => 65000])
            ->assertSessionHasErrors('payment');
        $this->assertSame(0, Order::query()->count());

        // A reference that is not the prepared one is refused.
        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_other']))
            ->assertRedirect(route('shop.checkout.index'))
            ->assertSessionHasErrors('payment');
        $this->assertSame(0, Order::query()->count());

        $response = $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']));

        $order = Order::query()->sole();
        $response->assertRedirect(route('shop.checkout.success', ['order' => $order->id]));
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame([$order->id => 'card_1'], $this->driver->attached);
        Event::assertDispatchedTimes(OrderPaid::class, 1);

        // The provider redirecting twice does not create a second order.
        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']));
        $this->assertSame(1, Order::query()->count());
    }

    public function test_a_prepared_payment_is_dropped_once_the_checkout_total_changes(): void
    {
        $this->checkoutUntilPayment();
        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id]);
        $this->assertSame([65000], $this->driver->preparedAmounts);

        $this->setLinePrice(40000);

        // The page totals Rp55.000: the card form prepared for Rp65.000 must not stay on it.
        $this->get(route('shop.checkout.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('cartContext.total', 40000)
                ->where('paymentAction', null)
                ->where('selectedPaymentMethod', null));

        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id]);
        $this->assertSame([65000, 55000], $this->driver->preparedAmounts);
    }

    public function test_a_card_payment_prepared_before_a_price_change_is_settled_when_it_returns(): void
    {
        $this->driver->refunds = true;
        $this->checkoutUntilPayment();

        // Tab A shows the card form for Rp65.000.
        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id]);
        $this->setLinePrice(40000);

        // Tab B opens checkout at Rp55.000 and prepares its own payment.
        $this->get(route('shop.checkout.index'))
            ->assertInertia(fn (Assert $page) => $page->where('paymentAction', null));
        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id]);
        $this->assertSame([65000, 55000], $this->driver->preparedAmounts);

        // Tab A's buyer had already paid Rp65.000: the provider is asked and
        // the payment made for the old total goes back.
        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))
            ->assertRedirect(route('shop.checkout.index', ['step' => 3]))
            ->assertSessionHasErrors('payment');
        $this->assertSame(['card_1'], $this->driver->read);
        $this->assertSame(['card_1' => 65000], $this->driver->refunded);
        $this->assertSame(0, Order::query()->count());

        // Settled once: a second return of it is refused without asking again.
        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))
            ->assertSessionHasErrors('payment');
        $this->assertSame(['card_1'], $this->driver->read);

        // Tab B's payment places the order.
        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_2']));
        $order = Order::query()->sole();
        $this->assertSame(55000, (int) $order->price_amount);
        $this->assertSame([$order->id => 'card_2'], $this->driver->attached);
    }

    public function test_an_order_refused_in_another_tab_does_not_change_what_the_card_pays_for(): void
    {
        Event::fake([OrderPaid::class]);
        $cod = PaymentMethod::factory()->create(['title' => 'COD', 'slug' => 'cod', 'driver' => 'manual', 'is_enabled' => true, 'metadata' => json_encode(['payment_type' => 'cod'])]);
        Zone::query()->sole()->paymentMethods()->attach($cod->id);
        $this->checkoutUntilPayment();

        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id])->assertSessionHasNoErrors();

        // An older tab still showing Rp55.000 tries cash on delivery.
        $this->post(route('shop.checkout.place-order'), ['payment_method_id' => $cod->id, 'expected_total' => 55000])
            ->assertSessionHasErrors('order');
        $this->assertSame(0, Order::query()->count());

        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']));

        $order = Order::query()->sole();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame($this->card->id, (int) $order->payment_method_id);
        $this->assertFalse(OrderPaymentType::isCod($order));
        Event::assertDispatchedTimes(OrderPaid::class, 1);
    }

    public function test_a_card_payment_never_pays_for_other_goods_or_another_receiver(): void
    {
        $this->driver->refunds = true;
        $this->checkoutUntilPayment();

        // Tab A: product A to Budi, Rp65.000.
        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id])->assertSessionHasNoErrors();

        // Tab B: product B to Sari, also Rp65.000, with its own card payment.
        $first = CartLine::query()->sole();
        $other = $this->product(50000);
        $this->post(route('shop.cart.add'), ['product_id' => $other->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $this->delete(route('shop.cart.destroy', ['line' => $first->id]))->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-address'), [...self::ADDRESS, 'first_name' => 'Sari', 'last_name' => 'Utama', 'street_address' => 'Jl. Lain 10'])
            ->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-option'), ['service_code' => (string) $this->option->id])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id])->assertSessionHasNoErrors();
        $this->assertSame([65000, 65000], $this->driver->preparedAmounts);

        // A's payment was for A to Budi: it goes back, it never pays for B.
        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))
            ->assertRedirect(route('shop.checkout.index', ['step' => 3]))
            ->assertSessionHasErrors(['payment' => 'Isi checkout berubah setelah pembayaran kartu ini disiapkan. Pembayaran Rp65.000 tidak dipakai untuk pesanan: sudah kami batalkan dan dananya kembali ke kartumu sesuai waktu proses bank. Periksa checkout lalu bayar lagi.']);
        $this->assertSame(['card_1' => 65000], $this->driver->refunded);
        $this->assertSame(0, Order::query()->count());

        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_2']));

        $order = Order::query()->sole();
        $this->assertSame($other->id, (int) $order->items()->sole()->product_id);
        $this->assertSame('Sari', $order->shippingAddress->first_name);
        $this->assertSame([$order->id => 'card_2'], $this->driver->attached);
        $this->assertSame(['card_1' => 65000], $this->driver->refunded);
    }

    public function test_saving_the_same_address_again_keeps_the_card_payment(): void
    {
        $this->driver->refunds = true;
        $this->checkoutUntilPayment();
        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id])->assertSessionHasNoErrors();

        // Another tab taps the same saved address.
        $this->post(route('shop.checkout.shipping-address'), self::ADDRESS)->assertSessionHasNoErrors();

        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))->assertSessionHasNoErrors();

        $this->assertSame(65000, (int) Order::query()->sole()->price_amount);
        $this->assertSame([], $this->driver->refunded);
    }

    public function test_a_form_prepared_before_this_release_is_still_read_after_a_price_change(): void
    {
        $this->driver->refunds = true;
        $this->checkoutUntilPayment();
        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id])->assertSessionHasNoErrors();
        $this->withSession(['confirm_payments_open' => [], 'confirm_payment' => self::FORM_OF_THE_PREVIOUS_RELEASE]);

        $this->setLinePrice(40000);
        $this->get(route('shop.checkout.index'))
            ->assertInertia(fn (Assert $page) => $page->where('cartContext.total', 40000)->where('paymentAction', null));

        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))
            ->assertSessionHasErrors('payment');
        $this->assertSame(['card_1'], $this->driver->read);
        $this->assertSame(['card_1' => 65000], $this->driver->refunded);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_form_prepared_before_this_release_still_places_its_order(): void
    {
        $this->checkoutUntilPayment();
        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id])->assertSessionHasNoErrors();
        $this->withSession(['confirm_payments_open' => [], 'confirm_payment' => self::FORM_OF_THE_PREVIOUS_RELEASE]);

        $this->get(route('shop.checkout.index'))
            ->assertInertia(fn (Assert $page) => $page->where('paymentAction.data.client_secret', 'cs_card_1'));
        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']));

        $order = Order::query()->sole();
        $this->assertSame(65000, (int) $order->price_amount);
        $this->assertSame($this->card->id, (int) $order->payment_method_id);
        $this->assertSame([$order->id => 'card_1'], $this->driver->attached);
    }

    public function test_no_card_payment_is_prepared_beyond_ten_open_ones_and_none_is_forgotten(): void
    {
        $this->checkoutUntilPayment();

        for ($i = 1; $i <= 10; $i++) {
            $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id])->assertSessionHasNoErrors();
            $this->travel(1)->minutes();
        }

        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id])
            ->assertSessionHasErrors(['payment' => 'Ada 10 pembayaran kartu yang belum selesai di sesi ini. Pilih metode pembayaran lain atau hubungi kami.']);
        $this->assertCount(10, $this->driver->preparedAmounts);

        // The oldest is still paid for this checkout: it places the order.
        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']));
        $this->assertSame(['card_1'], $this->driver->read);
        $this->assertSame([Order::query()->sole()->id => 'card_1'], $this->driver->attached);
    }

    public function test_a_card_payment_is_never_prepared_for_an_address_the_courier_cannot_book(): void
    {
        $this->checkoutUntilPayment();

        // A checkout saved before the receiver phone rule.
        $this->withSession(['checkout.shipping_address.phone_number' => null]);

        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id])
            ->assertRedirect(route('shop.checkout.index', ['step' => 1]))
            ->assertSessionHasErrors('phone_number');
        $this->assertSame([], $this->driver->preparedAmounts);

        $this->get(route('shop.checkout.index', ['step' => 3]))
            ->assertInertia(fn (Assert $page) => $page->where('step', 1)->where('paymentAction', null));
    }

    public function test_a_card_order_keeps_the_unit_prices_the_card_paid_for(): void
    {
        $this->driver->refunds = true;
        $this->checkoutUntilPayment();
        $first = CartLine::query()->sole()->purchasable;
        $second = $this->product(70000);
        $this->post(route('shop.cart.add'), ['product_id' => $second->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $this->get(route('shop.checkout.index'))->assertOk();
        $this->post(route('shop.checkout.shipping-option'), ['service_code' => (string) $this->option->id])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id])->assertSessionHasNoErrors();
        $this->assertSame([135000], $this->driver->preparedAmounts);

        // Staff reprice both items before the buyer returns: same Rp135.000 total.
        $this->setPrice($first, 40000);
        $this->setPrice($second, 80000);

        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))
            ->assertSessionHasErrors('order');

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(['card_1' => 135000], $this->driver->refunded);
    }

    public function test_tapping_the_saved_address_checkout_applied_keeps_the_card_payment(): void
    {
        $this->driver->refunds = true;
        $this->checkoutUntilPayment();

        // A later visit: checkout applies the default saved address by itself.
        session()->forget(CheckoutSession::KEY);
        $this->get(route('shop.checkout.index'))->assertOk();
        $applied = (array) session(CheckoutSession::SHIPPING_ADDRESS);
        $this->post(route('shop.checkout.shipping-option'), ['service_code' => (string) $this->option->id])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id])->assertSessionHasNoErrors();

        // The buyer taps that address in the list: the form posts every field, blanks as ''.
        $form = [];
        foreach (['first_name', 'last_name', 'street_address', 'street_address_plus', 'postal_code', 'city', 'state', 'phone_number', 'destination_id', 'destination_label', 'pin_point'] as $field) {
            $form[$field] = (string) ($applied[$field] ?? '');
        }
        $this->post(route('shop.checkout.shipping-address'), $form)->assertSessionHasNoErrors();

        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))->assertSessionHasNoErrors();

        $this->assertSame([], $this->driver->refunded);
        $this->assertSame(PaymentStatus::Paid, Order::query()->sole()->payment_status);
    }

    #[DataProvider('secondReturns')]
    public function test_two_returns_of_one_card_payment_have_one_outcome(string $meanwhile): void
    {
        Event::fake([OrderPaid::class]);
        $this->driver->refunds = true;
        $this->checkoutUntilPayment();
        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id])->assertSessionHasNoErrors();

        if ($meanwhile !== 'order placed') {
            $this->setLinePrice(40000);
            $this->get(route('shop.checkout.index'))->assertOk();
        }

        // Both returns loaded the session while the payment was still open.
        $open = session(ConfirmFirstAttempts::OPEN);
        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']));

        if ($meanwhile === 'checkout matches again') {
            $this->setLinePrice(50000);
            $this->get(route('shop.checkout.index'))->assertOk();
        }

        $this->withSession([ConfirmFirstAttempts::OPEN => $open]);
        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']));

        if ($meanwhile === 'order placed') {
            $this->assertSame(1, Order::query()->count());
            $this->assertSame(0, $this->driver->refundCalls);
            Event::assertDispatchedTimes(OrderPaid::class, 1);

            return;
        }

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(1, $this->driver->refundCalls);
        Event::assertNotDispatched(OrderPaid::class);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function secondReturns(): array
    {
        return [
            'the first return placed the order' => ['order placed'],
            'the checkout is still changed' => ['checkout changed'],
            'the checkout matches the card again' => ['checkout matches again'],
        ];
    }

    public function test_a_refund_without_an_answer_is_never_asked_again_nor_followed_by_an_order(): void
    {
        $this->driver->refunds = true;
        $this->driver->refundFails = true;
        $this->checkoutUntilPayment();
        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id])->assertSessionHasNoErrors();
        $this->setLinePrice(40000);
        $this->get(route('shop.checkout.index'))->assertOk();
        $open = session(ConfirmFirstAttempts::OPEN);

        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))
            ->assertSessionHasErrors(['payment' => 'Isi checkout berubah setelah pembayaran kartu ini disiapkan. Pembayaran Rp65.000 tidak dipakai untuk pesanan. Hubungi kami untuk pengembalian dananya.']);

        $this->setLinePrice(50000);
        $this->get(route('shop.checkout.index'))->assertOk();
        $this->withSession([ConfirmFirstAttempts::OPEN => $open]);
        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))
            ->assertSessionHasErrors('payment');

        $this->assertSame(1, $this->driver->refundCalls);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_card_still_processing_when_the_checkout_changed_is_returned_once_it_is_paid(): void
    {
        $this->driver->refunds = true;
        $this->checkoutUntilPayment();
        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id])->assertSessionHasNoErrors();
        $this->setLinePrice(40000);
        $this->get(route('shop.checkout.index'))->assertOk();

        $this->driver->status = PaymentStatus::Pending;
        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))
            ->assertSessionHasErrors('payment');
        $this->assertSame([], $this->driver->refunded);

        // Paid since: the next return still finds the payment and returns it.
        $this->driver->status = PaymentStatus::Paid;
        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))
            ->assertSessionHasErrors('payment');

        $this->assertSame(['card_1' => 65000], $this->driver->refunded);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_an_unconfirmed_payment_sends_the_customer_back_to_the_payment_step(): void
    {
        $this->driver->status = null;
        $this->checkoutUntilPayment();
        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->card->id]);

        $this->get(route('shop.checkout.confirm-return', ['driver' => 'cardpay', 'ref' => 'card_1']))
            ->assertRedirect(route('shop.checkout.index', ['step' => 3]))
            ->assertSessionHasErrors('payment');

        $this->assertSame(0, Order::query()->count());
    }

    private function setLinePrice(int $amount): void
    {
        $this->setPrice(CartLine::query()->sole()->purchasable, $amount);
    }

    private function setPrice(Product $product, int $amount): void
    {
        Price::query()->updateOrCreate(
            ['priceable_type' => $product->getMorphClass(), 'priceable_id' => $product->id, 'currency_id' => Currency::query()->where('code', 'IDR')->value('id')],
            ['amount' => $amount],
        );
    }

    private function product(int $amount): Product
    {
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $product->mutateStock($this->inventory->id, 10);
        Price::query()->create([
            'priceable_type' => $product->getMorphClass(),
            'priceable_id' => $product->id,
            'amount' => $amount,
            'currency_id' => Currency::query()->where('code', 'IDR')->value('id'),
        ]);

        return $product;
    }

    private function checkoutUntilPayment(): void
    {
        $user = User::factory()->create();
        $product = $this->product(50000);

        $cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $user->id]);
        CartLine::query()->create([
            'cart_id' => $cart->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'quantity' => 1,
            'unit_price_amount' => 50000,
        ]);

        $this->actingAs($user)->withSession([
            config('shopper.cart.session.key', 'shopper_cart') => $cart->id,
            'zone_country_code' => 'ID',
        ]);

        $this->post(route('shop.checkout.shipping-address'), self::ADDRESS)->assertSessionHasNoErrors();

        $this->post(route('shop.checkout.shipping-option'), ['service_code' => (string) $this->option->id])
            ->assertSessionHasNoErrors();
    }
}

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
