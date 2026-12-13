<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\Product;
use App\Support\CartPricing;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Cart\CartManager;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Cart\Pipelines\ApplyDiscounts;
use Shopper\Cart\Pipelines\Calculate;
use Shopper\Cart\Pipelines\CalculateLines;
use Shopper\Cart\Pipelines\CalculateTax;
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
 * (CartManager::calculate()) prices it when an order is written, without
 * writing a row: the subtotal, the coupon's amount on every line, the tax on
 * every line, and the total. The order writes the quote's adjustments
 * (persistAdjustments()) right before Shopper prices the cart, so that is
 * what this compares with. The quote copies Shopper's steps, so this pins it
 * to them, in the default pipeline and in the ones config/shopper/cart.php
 * allows (a step removed or moved): a Shopper upgrade that prices otherwise,
 * or a store pipeline the quote does not follow, fails here.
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

    /**
     * @return iterable<string, array{0: list<class-string>}>
     */
    public static function pipelines(): iterable
    {
        yield 'default pipeline' => [[CalculateLines::class, ApplyDiscounts::class, CalculateTax::class, Calculate::class]];
        yield 'tax step removed' => [[CalculateLines::class, ApplyDiscounts::class, Calculate::class]];
        yield 'tax before the coupon' => [[CalculateLines::class, CalculateTax::class, ApplyDiscounts::class, Calculate::class]];
        yield 'total before the tax' => [[CalculateLines::class, ApplyDiscounts::class, Calculate::class, CalculateTax::class]];
    }

    /**
     * @return iterable<string, array{0: string|null, 1: string|null, 2: list<class-string>}>
     */
    public static function cartsInPipelines(): iterable
    {
        foreach (self::pipelines() as $pipeline => [$steps]) {
            foreach (self::carts() as $cart => [$coupon, $tax]) {
                yield "{$cart}, {$pipeline}" => [$coupon, $tax, $steps];
            }
        }
    }

    /**
     * @param  list<class-string>  $pipeline
     */
    #[DataProvider('cartsInPipelines')]
    public function test_the_quote_prices_the_cart_as_shopper_does_and_writes_nothing(?string $coupon, ?string $tax, array $pipeline): void
    {
        config(['shopper.cart.pipelines.cart' => $pipeline]);
        $cart = $this->cart($coupon, $tax);
        $writes = [];
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$writes): void {
            if (preg_match('/^(insert|update|delete)/', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        $quoted = resolve(CartPricing::class)->quote(Cart::query()->findOrFail($cart->id));
        $this->assertSame([], $writes, 'The quote wrote a row.');

        // What the order does under the cart lock: the quote's adjustments
        // written, then Shopper's pipeline on the cart as stored.
        DB::transaction(static fn () => resolve(CartPricing::class)->persistAdjustments(Cart::query()->findOrFail($cart->id)));
        $calculated = resolve(CartManager::class)->calculate(Cart::query()->findOrFail($cart->id));
        // Shopper stores the tax lines without updating the relation it loaded.
        $calculated->cart->lines->load('taxLines');

        $this->assertSame($this->figures($calculated), $this->figures($quoted));
    }

    /**
     * The quote follows the store's pipeline step by step: a step it has no
     * read-only copy of would let checkout show one total while the order
     * charges another. The published config's pipeline is covered here, so
     * adding such a step fails this test before it reaches a buyer.
     */
    public function test_every_step_of_the_configured_cart_pipeline_has_a_read_only_counterpart(): void
    {
        $configured = (array) (require config_path('shopper/cart.php'))['pipelines']['cart'];

        $this->assertNotSame([], $configured);
        $this->assertSame([], CartPricing::unsupportedSteps($configured));
    }

    public function test_a_step_without_a_read_only_counterpart_stops_the_quote(): void
    {
        $cart = $this->cart('percent', 'exclusive');
        // A store's own step (a fee, a rounding rule) the quote cannot copy.
        $step = new class
        {
            public function handle(CartPipelineContext $context, Closure $next): mixed
            {
                $context->total += 1000;

                return $next($context);
            }
        };
        config(['shopper.cart.pipelines.cart' => [...config('shopper.cart.pipelines.cart'), $step::class]]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($step::class);

        resolve(CartPricing::class)->quote(Cart::query()->findOrFail($cart->id));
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
