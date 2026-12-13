<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\Product;
use App\Support\CartPricing;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Cart\CartManager;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Cart\Pipelines\CartPipelineContext;
use Shopper\Core\Enum\AddressType;
use Shopper\Core\Enum\DiscountApplyTo;
use Shopper\Core\Enum\DiscountCondition;
use Shopper\Core\Enum\DiscountEligibility;
use Shopper\Core\Enum\DiscountRequirement;
use Shopper\Core\Enum\DiscountType;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\TaxRate;
use Shopper\Core\Models\TaxZone;
use Tests\TestCase;

/**
 * CartPricing::quote() prices a cart exactly as Shopper's cart pipeline
 * (CartManager::calculate()) does on the same stored cart, without writing a
 * row: the subtotal, the coupon's amount on every line, the tax on every
 * line, and the total. It is a copy of Shopper's steps, so this pins it to
 * them: a Shopper upgrade that prices otherwise fails here.
 */
final class CartPricingParityTest extends TestCase
{
    use RefreshDatabase;

    private Country $country;

    /**
     * @return iterable<string, array{0: string|null, 1: string|null}>
     */
    public static function carts(): iterable
    {
        yield 'no coupon, no address' => [null, null];
        yield 'no coupon, PPN on top' => [null, 'exclusive'];
        yield 'percentage on the order, PPN on top' => ['percent', 'exclusive'];
        yield 'fixed amount split over the lines, PPN included' => ['fixed', 'inclusive'];
        yield 'fixed amount above the goods' => ['fixed-large', 'exclusive'];
        yield 'percentage on one product only' => ['one-product', 'exclusive'];
        yield 'coupon below its minimum amount' => ['minimum', 'exclusive'];
        yield 'once-per-customer coupon on a guest cart' => ['per-customer', 'exclusive'];
        yield 'switched-off coupon' => ['inactive', 'exclusive'];
        yield 'province rate over the country rate' => ['percent', 'province'];
    }

    #[DataProvider('carts')]
    public function test_the_quote_prices_the_cart_as_shopper_does_and_writes_nothing(?string $coupon, ?string $tax): void
    {
        $cart = $this->cart($coupon, $tax);
        $writes = [];
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$writes): void {
            if (preg_match('/^(insert|update|delete)/', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        $quoted = resolve(CartPricing::class)->quote(Cart::query()->findOrFail($cart->id));
        $this->assertSame([], $writes, 'The quote wrote a row.');

        $calculated = resolve(CartManager::class)->calculate(Cart::query()->findOrFail($cart->id));
        // Shopper stores the tax lines without updating the relation it loaded.
        $calculated->cart->lines->load('taxLines');

        $this->assertSame($this->figures($calculated), $this->figures($quoted));
    }

    /**
     * @return array<string, mixed>
     */
    private function figures(CartPipelineContext $context): array
    {
        return [
            'subtotal' => $context->subtotal,
            'discount' => $context->discountTotal,
            'tax' => $context->taxTotal,
            'total' => $context->total,
            'tax_inclusive' => $context->taxInclusive,
            'line_subtotals' => $context->lineSubtotals,
            'lines' => $context->cart->lines->mapWithKeys(static fn (CartLine $line): array => [$line->id => [
                'adjustments' => $line->adjustments->map(static fn ($adjustment): array => [(string) $adjustment->code, (int) $adjustment->amount])->values()->all(),
                'tax' => $line->taxLines->map(static fn ($taxLine): array => [(string) $taxLine->code, (int) $taxLine->amount])->values()->all(),
            ]])->all(),
        ];
    }

    private function cart(?string $coupon, ?string $tax): Cart
    {
        $code = shopper_currency();
        Currency::query()->where('code', $code)->first()
            ?? Currency::factory()->create(['code' => $code, 'name' => $code, 'symbol' => $code, 'format' => '1,234.56']);
        $this->country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);

        $products = [Product::factory()->standard()->create(), Product::factory()->standard()->create(), Product::factory()->standard()->create()];
        $cart = Cart::query()->create(['currency_code' => $code]);

        foreach ([[0, 33333, 1], [1, 25000, 3], [2, 9999, 2]] as [$index, $price, $quantity]) {
            $cart->lines()->create([
                'purchasable_type' => $products[$index]->getMorphClass(),
                'purchasable_id' => $products[$index]->id,
                'quantity' => $quantity,
                'unit_price_amount' => $price,
            ]);
        }

        if ($tax !== null) {
            $zone = TaxZone::query()->create(['country_id' => $this->country->id, 'is_tax_inclusive' => $tax === 'inclusive']);
            TaxRate::query()->create(['tax_zone_id' => $zone->id, 'name' => 'PPN', 'code' => 'PPN', 'rate' => 11, 'is_default' => true, 'is_combinable' => false]);

            if ($tax === 'province') {
                $province = TaxZone::query()->create(['country_id' => $this->country->id, 'province_code' => 'Jawa Barat', 'is_tax_inclusive' => false]);
                TaxRate::query()->create(['tax_zone_id' => $province->id, 'name' => 'PPN Jabar', 'code' => 'PPNJB', 'rate' => 12, 'is_default' => true, 'is_combinable' => false]);
            }

            $cart->addresses()->create([
                'type' => AddressType::Shipping, 'first_name' => 'Budi', 'last_name' => 'Santoso', 'address_1' => 'Jl. Merdeka 1',
                'postal_code' => '45153', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'country_id' => $this->country->id,
            ]);
        }

        if ($coupon !== null) {
            $discount = Discount::query()->create([
                'code' => 'PARITAS', 'is_active' => $coupon !== 'inactive',
                'type' => in_array($coupon, ['fixed', 'fixed-large'], true) ? DiscountType::FixedAmount : DiscountType::Percentage,
                'value' => match ($coupon) {
                    'fixed' => 17777,
                    'fixed-large' => 500000,
                    default => 15,
                },
                'apply_to' => $coupon === 'one-product' ? DiscountApplyTo::Products->value : DiscountApplyTo::Order->value,
                'min_required' => $coupon === 'minimum' ? DiscountRequirement::Price->value : DiscountRequirement::None->value,
                'min_required_value' => $coupon === 'minimum' ? 1000000 : null,
                'eligibility' => DiscountEligibility::Everyone->value,
                'usage_limit' => null, 'usage_limit_per_user' => $coupon === 'per-customer', 'total_use' => 0,
                'start_at' => now()->subDay(), 'end_at' => now()->addDay(),
            ]);

            if ($coupon === 'one-product') {
                $discount->items()->create(['condition' => DiscountCondition::ApplyTo, 'discountable_type' => $products[1]->getMorphClass(), 'discountable_id' => $products[1]->id]);
            }

            $cart->update(['coupon_code' => 'PARITAS']);
        }

        return $cart;
    }
}
