<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\TaxRate;
use Shopper\Core\Models\TaxZone;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * D-FV-001: the checkout total says whether tax is in it. A computed tax is
 * always in the total (inclusive prices hold it, exclusive prices get it
 * added); before an address is known the store's price convention holds;
 * once it is known, a zero tax gets no qualifier; a store without a tax zone
 * says nothing about tax.
 */
final class TotalTaxLabelTest extends TestCase
{
    use RefreshDatabase;

    private const PRICE = 111000;

    /** @return array<string, array{?bool, int, string, int, int, string}> */
    public static function taxModes(): array
    {
        // zone inclusive?, rate, label before address, tax, total, label with address
        return [
            'PPN 11% inclusive' => [true, 11, 'termasuk pajak', 11000, 111000, 'termasuk pajak'],
            'PPN 11% exclusive' => [false, 11, 'belum pajak', 12210, 123210, 'termasuk pajak'],
            '0% exclusive' => [false, 0, 'belum pajak', 0, 111000, ''],
            'no tax zone' => [null, 11, '', 0, 111000, ''],
        ];
    }

    #[DataProvider('taxModes')]
    public function test_the_total_label_matches_the_tax_inside_the_total(
        ?bool $inclusive,
        int $rate,
        string $labelBeforeAddress,
        int $tax,
        int $total,
        string $labelWithAddress,
    ): void {
        $this->shopInIndonesia($inclusive, $rate);

        $this->get(route('shop.checkout.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('shop/checkout')
                ->where('cartContext.taxTotal', 0)
                ->where('totalTaxLabel', $labelBeforeAddress)
            );

        $this->post(route('shop.checkout.shipping-address'), [
            'cart_id' => $this->shownCartId(),
            'first_name' => 'Rina',
            'last_name' => 'Pratiwi',
            'street_address' => 'Jl. Sudirman 10',
            'postal_code' => '10110',
            'city' => 'Jakarta Pusat',
            'state' => 'DKI Jakarta',
            'phone_number' => '081298765432',
        ])->assertSessionHasNoErrors();

        $this->get(route('shop.checkout.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('shop/checkout')
                ->where('cartContext.taxTotal', $tax)
                ->where('cartContext.total', $total)
                ->where('totalTaxLabel', $labelWithAddress)
            );
    }

    private function shopInIndonesia(?bool $taxInclusive, int $rate): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $manifest = public_path('build/manifest.json');
        $this->withHeader('X-Inertia-Version', file_exists($manifest) ? hash_file('xxh128', $manifest) : '');

        $currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::query()->where('cca2', 'ID')->first()
            ?? Country::factory()->create(['cca2' => 'ID', 'name' => 'Indonesia']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        CarrierOption::query()->create([
            'carrier_id' => $carrier->id,
            'zone_id' => $zone->id,
            'name' => 'Reguler',
            'price' => 11000,
            'is_enabled' => true,
        ]);

        TaxZone::query()->delete();
        if ($taxInclusive !== null) {
            $taxZone = TaxZone::query()->create(['country_id' => $country->id, 'is_tax_inclusive' => $taxInclusive]);
            TaxRate::query()->create([
                'tax_zone_id' => $taxZone->id,
                'name' => "PPN {$rate}%",
                'code' => "PPN{$rate}",
                'rate' => $rate,
                'is_default' => true,
                'is_combinable' => false,
            ]);
        }

        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $product->mutateStock($inventory->id, 10);

        $customer = User::factory()->create();
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $customer->id]);
        CartLine::query()->create([
            'cart_id' => $cart->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'quantity' => 1,
            'unit_price_amount' => self::PRICE,
        ]);

        $this->actingAs($customer)->withSession([
            config('shopper.cart.session.key', 'shopper_cart') => $cart->id,
            'zone_country_code' => 'ID',
        ]);
    }
}
