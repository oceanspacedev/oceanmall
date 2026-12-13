<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;
use Shopper\Cart\Discounts\DiscountValidator;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Cart\Models\CartLineAdjustment;
use Shopper\Cart\Models\CartLineTaxLine;
use Shopper\Cart\Pipelines\ApplyDiscounts;
use Shopper\Cart\Pipelines\Calculate;
use Shopper\Cart\Pipelines\CalculateLines;
use Shopper\Cart\Pipelines\CalculateTax;
use Shopper\Cart\Pipelines\CartPipelineContext;
use Shopper\Cart\Taxes\CartLineTaxAdapter;
use Shopper\Core\Enum\DiscountApplyTo;
use Shopper\Core\Enum\DiscountCondition;
use Shopper\Core\Enum\DiscountType;
use Shopper\Core\Models\Contracts\Product;
use Shopper\Core\Models\Contracts\ProductVariant;
use Shopper\Core\Models\Discount;
use Shopper\Core\Taxes\TaxCalculationContext;
use Shopper\Core\Taxes\TaxCalculator;
use Shopper\Core\Taxes\TaxLine;

/**
 * What an order of a cart charges, priced in memory.
 *
 * Shopper's CartManager::calculate() writes while it prices: it deletes the
 * line adjustments and inserts new ones for the coupon of the cart model it
 * is handed, rewrites the tax lines, and taxes a cart without a valid coupon
 * with whatever adjustments are stored. Pages that priced the cart they had
 * read that way, without the cart lock, wrote a coupon another request had
 * just removed or replaced back onto the lines, and every later page priced
 * those rows. Pages, and anything else that only shows or checks a total,
 * call quote(): the steps of the store's cart pipeline
 * (config('shopper.cart.pipelines.cart'), in its order) on the cart as
 * stored now, each by a copy here that computes the adjustments and tax
 * lines and writes nothing. A configured step with no copy here, or a
 * pipeline that totals before it taxes, stops the quote (LogicException,
 * refusal()) rather than show a total the order does not charge or record;
 * CartPricingParityTest covers the published config.
 *
 * persistAdjustments() stores the adjustments of that pricing. Only writers
 * that hold the cart (CartLock) call it on the cart they hold: coupon
 * changes, line changes, the cleanup and the order. Shopper's own
 * calculate() then runs only where CreateOrderFromCartAction writes the
 * order, under the same lock, starting from the adjustments written here:
 * a step that reads the adjustments before the coupon step replaces them
 * (the tax ahead of the coupon) prices with those, and so does the quote.
 */
final readonly class CartPricing
{
    public function __construct(
        private DiscountValidator $validator,
        private TaxCalculator $taxes,
    ) {}

    /** The cart pipeline steps quote() has a read-only copy of. */
    private const array STEPS = [CalculateLines::class, ApplyDiscounts::class, CalculateTax::class, Calculate::class];

    /**
     * Why checkout cannot price with this cart pipeline; null when it can.
     * A step quote() has no read-only copy of would show a total the order
     * does not charge. A pipeline must start by pricing the lines and end by
     * totalling them, each step once: a tax step after the total records PPN
     * the order never charged, and the order's tax records (CreateOrder)
     * follow the pricing of the steps this allows (the coupon, the tax, or
     * both in either order, between the two).
     *
     * @param  array<array-key, mixed>  $pipeline
     */
    public static function refusal(array $pipeline): ?string
    {
        $pipeline = array_values($pipeline);
        $unsupported = array_filter($pipeline, static fn (mixed $step): bool => ! in_array($step, self::STEPS, true));

        if ($unsupported !== []) {
            return 'CartPricing has no read-only copy of the cart pipeline step '.implode(', ', array_map(static fn (mixed $step): string => is_string($step) ? $step : get_debug_type($step), $unsupported)).': checkout would show a total the order does not charge.';
        }

        if (($pipeline[0] ?? null) !== CalculateLines::class || end($pipeline) !== Calculate::class || count(array_unique($pipeline)) !== count($pipeline)) {
            return 'The cart pipeline starts with '.CalculateLines::class.', ends with '.Calculate::class.' and runs each step once: an order would record tax its total does not charge.';
        }

        return null;
    }

    /**
     * Reads the cart as stored now into $cart (its coupon, lines and
     * addresses) and prices it with the configured steps. The lines carry
     * the computed adjustments and tax lines, unsaved.
     *
     * @throws LogicException A configured step has no read-only copy here
     */
    public function quote(Cart $cart): CartPipelineContext
    {
        $steps = $this->steps();
        $this->reread($cart);

        // The order finds the adjustments this pricing ends with stored
        // (persistAdjustments()). A tax step that ran before the coupon step
        // replaced them taxed with none: price again from those.
        [$context, $taxedStored] = $this->run($cart, $steps, []);
        $stored = $cart->lines->mapWithKeys(static fn (CartLine $line): array => [$line->id => $line->adjustments->all()])->filter()->all();

        if ($taxedStored && $stored !== []) {
            [$context] = $this->run($cart, $steps, $stored);
        }

        return $context;
    }

    /**
     * Prices the cart as stored and stores exactly the line adjustments that
     * pricing found (none without a coupon that applies). Runs in the
     * transaction that holds the cart (CartLock).
     */
    public function persistAdjustments(Cart $cart): CartPipelineContext
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('CartPricing::persistAdjustments() runs in the transaction that holds the cart.');
        }

        $context = $this->quote($cart);
        $rows = $cart->lines
            ->flatMap(static fn (CartLine $line): Collection => $line->adjustments)
            ->map(static fn (CartLineAdjustment $adjustment): array => [
                ...$adjustment->getAttributes(),
                'created_at' => now(),
                'updated_at' => now(),
            ])
            ->all();

        CartLineAdjustment::query()->whereIn('cart_line_id', $cart->lines()->select('id'))->delete();

        if ($rows !== []) {
            CartLineAdjustment::query()->insert($rows);
        }

        $cart->lines->load('adjustments');

        return $context;
    }

    /**
     * @return list<class-string>
     */
    private function steps(): array
    {
        $pipeline = (array) config('shopper.cart.pipelines.cart', []);
        $refusal = self::refusal($pipeline);

        if ($refusal !== null) {
            throw new LogicException($refusal);
        }

        return array_values($pipeline);
    }

    private function reread(Cart $cart): void
    {
        $stored = $cart->exists ? $cart->newQuery()->whereKey($cart->getKey())->first() : null;

        if ($stored instanceof Cart) {
            $cart->setRawAttributes($stored->getAttributes(), true);
        }

        $cart->unsetRelation('lines')->unsetRelation('addresses')->load(['lines.purchasable', 'addresses.country']);
    }

    /**
     * One pass of the steps over the cart, starting from $stored as the
     * line adjustments Shopper would find loaded, and no tax lines.
     *
     * @param  list<class-string>  $steps
     * @param  array<int, list<CartLineAdjustment>>  $stored  line id => adjustments
     * @return array{0: CartPipelineContext, 1: bool} The pricing, and whether a tax step read the stored adjustments
     */
    private function run(Cart $cart, array $steps, array $stored): array
    {
        $context = new CartPipelineContext($cart);

        foreach ($cart->lines as $line) {
            $line->setRelation('adjustments', new Collection($stored[$line->id] ?? []));
            $line->setRelation('taxLines', new Collection);
        }

        $couponApplied = false;
        $taxedStored = false;

        foreach ($steps as $step) {
            if ($step === CalculateLines::class) {
                $this->priceLines($context);
            } elseif ($step === ApplyDiscounts::class) {
                $couponApplied = $this->applyCoupon($context) || $couponApplied;
            } elseif ($step === CalculateTax::class) {
                $taxedStored = $taxedStored || ! $couponApplied;
                $this->tax($context);
            } else {
                $this->total($context);
            }
        }

        return [$context, $taxedStored];
    }

    /** Shopper's CalculateLines. */
    private function priceLines(CartPipelineContext $context): void
    {
        foreach ($context->cart->lines as $line) {
            $subtotal = $line->unit_price_amount * $line->quantity;
            $context->lineSubtotals[$line->id] = $subtotal;
            $context->subtotal += $subtotal;
        }
    }

    /**
     * Shopper's ApplyDiscounts and DiscountCalculator, in memory. True when
     * it replaced the lines' adjustments: a valid coupon with lines it
     * applies to. Otherwise Shopper prices on with the adjustments it loaded.
     */
    private function applyCoupon(CartPipelineContext $context): bool
    {
        if (! $context->cart->coupon_code) {
            return false;
        }

        $discount = Discount::query()
            ->where('code', $context->cart->coupon_code)
            ->where('is_active', true)
            ->first();

        if (! $discount instanceof Discount || ! $this->validator->validate($discount, $context)->valid) {
            return false;
        }

        $lines = $this->applicableLines($discount, $context);

        if ($lines->isEmpty()) {
            return false;
        }

        $amounts = match ($discount->type) {
            DiscountType::Percentage => $this->percentage($discount, $lines, $context),
            DiscountType::FixedAmount => $this->fixedAmount($discount, $lines, $context),
            default => null,
        };

        if ($amounts !== null) {
            $context->discountTotal = array_sum($amounts);
        }

        foreach ($context->cart->lines as $line) {
            $line->setRelation('adjustments', new Collection(array_key_exists($line->id, $amounts ?? []) ? [(new CartLineAdjustment)->forceFill([
                'cart_line_id' => $line->id,
                'amount' => $amounts[$line->id],
                'code' => $discount->code,
                'discount_id' => $discount->id,
            ])] : []));
        }

        return true;
    }

    /**
     * @return Collection<int, CartLine>
     */
    private function applicableLines(Discount $discount, CartPipelineContext $context): Collection
    {
        if ($discount->apply_to === DiscountApplyTo::Order->value) {
            return $context->cart->lines;
        }

        $productIds = $discount->items()
            ->where('condition', DiscountCondition::ApplyTo)
            ->pluck('discountable_id')
            ->all();

        return $context->cart->lines->filter(static function (CartLine $line) use ($productIds): bool {
            $purchasable = $line->purchasable;
            $productId = match (true) {
                $purchasable instanceof ProductVariant => $purchasable->product_id,
                $purchasable instanceof Product => $purchasable->id,
                default => null,
            };

            return in_array($productId, $productIds, true);
        })->values();
    }

    /**
     * @param  Collection<int, CartLine>  $lines
     * @return array<int, int> line id => amount
     */
    private function percentage(Discount $discount, Collection $lines, CartPipelineContext $context): array
    {
        $amounts = [];

        foreach ($lines as $line) {
            $amounts[$line->id] = (int) round(($context->lineSubtotals[$line->id] ?? 0) * $discount->value / 100);
        }

        return $amounts;
    }

    /**
     * @param  Collection<int, CartLine>  $lines
     * @return array<int, int> line id => amount
     */
    private function fixedAmount(Discount $discount, Collection $lines, CartPipelineContext $context): array
    {
        $applicableSubtotal = $lines->sum(static fn (CartLine $line): int => $context->lineSubtotals[$line->id] ?? 0);

        if ($applicableSubtotal === 0) {
            return [];
        }

        $fixedAmount = min($discount->value, $applicableSubtotal);
        $remaining = $fixedAmount;
        $lastIndex = $lines->count() - 1;
        $amounts = [];

        foreach ($lines->values() as $index => $line) {
            if ($index === $lastIndex) {
                $amount = $remaining;
            } else {
                $amount = (int) round($fixedAmount * ($context->lineSubtotals[$line->id] ?? 0) / $applicableSubtotal);
                $remaining -= $amount;
            }

            $amounts[$line->id] = $amount;
        }

        return $amounts;
    }

    /** Shopper's CalculateTax, in memory. */
    private function tax(CartPipelineContext $context): void
    {
        $shippingAddress = $context->cart->shippingAddress();
        $countryCode = $shippingAddress?->country?->cca2;

        if (! $countryCode) {
            return;
        }

        $taxContext = new TaxCalculationContext(
            countryCode: $countryCode,
            provinceCode: $shippingAddress->state,
            customerId: $context->cart->customer_id,
        );

        foreach ($context->cart->lines as $line) {
            $taxableAmount = ($context->lineSubtotals[$line->id] ?? 0) - (int) $line->adjustments->sum('amount');

            if ($taxableAmount <= 0) {
                continue;
            }

            $taxLines = $this->taxes->calculate(new CartLineTaxAdapter($line, $taxableAmount), $taxContext);

            $line->setRelation('taxLines', new Collection(array_map(static fn (TaxLine $taxLine): CartLineTaxLine => (new CartLineTaxLine)->forceFill([
                'cart_line_id' => $line->id,
                'code' => $taxLine->code ?? $taxLine->name,
                'name' => $taxLine->name,
                'rate' => $taxLine->rate,
                'amount' => $taxLine->amount,
                'tax_rate_id' => $taxLine->taxRateId,
            ]), $taxLines)));

            foreach ($taxLines as $taxLine) {
                $context->taxTotal += $taxLine->amount;
            }
        }

        $zone = $this->taxes->resolveZone($taxContext);
        $context->taxInclusive = $zone->is_tax_inclusive ?? false;
    }

    /** Shopper's Calculate. */
    private function total(CartPipelineContext $context): void
    {
        $context->total = max(0, $context->taxInclusive
            ? $context->subtotal - $context->discountTotal
            : $context->subtotal - $context->discountTotal + $context->taxTotal);
    }
}
