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
 * call quote(): the steps of Shopper's cart pipeline (CalculateLines,
 * ApplyDiscounts, CalculateTax, Calculate) on the cart as stored now, with
 * the adjustments and tax lines computed, never read, and nothing written.
 *
 * persistAdjustments() stores the adjustments of that pricing. Only writers
 * that hold the cart (CartLock) call it on the cart they hold: coupon
 * changes, line changes, the cleanup and the order. Shopper's own
 * calculate() then runs only where CreateOrderFromCartAction writes the
 * order, under the same lock, on the adjustments written here.
 */
final readonly class CartPricing
{
    public function __construct(
        private DiscountValidator $validator,
        private TaxCalculator $taxes,
    ) {}

    /**
     * Reads the cart as stored now into $cart (its coupon, lines and
     * addresses) and prices it. The lines carry the computed adjustments and
     * tax lines, unsaved.
     */
    public function quote(Cart $cart): CartPipelineContext
    {
        $this->reread($cart);

        $context = new CartPipelineContext($cart);
        $this->priceLines($context);
        $this->applyCoupon($context);
        $this->tax($context);
        $context->total = max(0, $context->taxInclusive
            ? $context->subtotal - $context->discountTotal
            : $context->subtotal - $context->discountTotal + $context->taxTotal);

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

    private function reread(Cart $cart): void
    {
        $stored = $cart->exists ? $cart->newQuery()->whereKey($cart->getKey())->first() : null;

        if ($stored instanceof Cart) {
            $cart->setRawAttributes($stored->getAttributes(), true);
        }

        $cart->unsetRelation('lines')->unsetRelation('addresses')->load(['lines.purchasable', 'addresses.country']);
    }

    /** Shopper's CalculateLines. */
    private function priceLines(CartPipelineContext $context): void
    {
        foreach ($context->cart->lines as $line) {
            $subtotal = $line->unit_price_amount * $line->quantity;
            $context->lineSubtotals[$line->id] = $subtotal;
            $context->subtotal += $subtotal;
            $line->setRelation('adjustments', new Collection);
            $line->setRelation('taxLines', new Collection);
        }
    }

    /** Shopper's ApplyDiscounts and DiscountCalculator, in memory. */
    private function applyCoupon(CartPipelineContext $context): void
    {
        if (! $context->cart->coupon_code) {
            return;
        }

        $discount = Discount::query()
            ->where('code', $context->cart->coupon_code)
            ->where('is_active', true)
            ->first();

        if (! $discount instanceof Discount || ! $this->validator->validate($discount, $context)->valid) {
            return;
        }

        $lines = $this->applicableLines($discount, $context);
        $amounts = match (true) {
            $lines->isEmpty() => [],
            $discount->type === DiscountType::Percentage => $this->percentage($discount, $lines, $context),
            $discount->type === DiscountType::FixedAmount => $this->fixedAmount($discount, $lines, $context),
            default => [],
        };

        foreach ($lines as $line) {
            if (! array_key_exists($line->id, $amounts)) {
                continue;
            }

            $line->setRelation('adjustments', new Collection([(new CartLineAdjustment)->forceFill([
                'cart_line_id' => $line->id,
                'amount' => $amounts[$line->id],
                'code' => $discount->code,
                'discount_id' => $discount->id,
            ])]));
        }

        $context->discountTotal = array_sum($amounts);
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
}
