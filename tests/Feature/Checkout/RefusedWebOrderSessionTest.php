<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\CheckoutSession;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * A refused web place order changes nothing in the session, as the app's
 * place order changes nothing: the payment method it named is not
 * remembered as picked.
 *
 * Before, the web submit remembered the method before the order was
 * refused: a Rp64.950 submit for a Rp65.000 checkout left "Transfer Bank"
 * picked on a checkout that had no payment.
 */
final class RefusedWebOrderSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_refused_web_order_leaves_no_payment_picked(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        $option = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $zone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);
        $payment = PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->paymentMethods()->attach($payment->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $currency->id]);
        Cache::flush();
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $product->mutateStock($inventory->id, 10);
        Price::query()->create(['priceable_type' => $product->getMorphClass(), 'priceable_id' => $product->id, 'amount' => 50000, 'currency_id' => $currency->id]);

        $this->actingAs(User::factory()->create())->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $product->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-address'), [
            'cart_id' => $this->shownCartId(),
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'phone_number' => '081234567890',
        ])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-option'), ['checkout_revision' => $this->checkoutRevision(), 'service_code' => (string) $option->id])->assertSessionHasNoErrors();
        $this->assertNull(session(CheckoutSession::PAYMENT), 'No payment is picked yet.');

        $this->post(route('shop.checkout.place-order'), ['checkout_revision' => $this->checkoutRevision(), 'payment_method_id' => $payment->id, 'expected_total' => 64950])
            ->assertSessionHasErrors('order');

        $this->assertSame(0, Order::query()->count());
        $this->assertNull(Cart::query()->sole()->completed_at);
        $this->assertNull(session(CheckoutSession::PAYMENT), 'The refused submit picked no payment.');
        $this->assertNull(session(CheckoutSession::PAYMENT_FOR));
    }
}
