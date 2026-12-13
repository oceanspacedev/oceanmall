<?php

declare(strict_types=1);

namespace App\Actions\Cart;

use App\Models\DiscountRedemption;
use App\Models\ProductVariant;
use App\Support\CartLock;
use App\Support\CartPricing;
use App\Support\CustomerCart;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Cart\Models\CartLineAdjustment;
use Shopper\Core\Models\Discount;

/**
 * Run before the cart or checkout is shown, so the buyer sees what an order
 * would charge. A line whose product was deleted or unpublished is removed
 * (CreateOrder refuses it). A line keeps the price of the moment it was
 * added, while an order is charged the live price. A coupon that no longer
 * gives a discount is taken off.
 *
 * A page reads the cart before it gets here, and another tab or the app may
 * change it meanwhile (put another coupon on it, remove a line, order it).
 * So whether anything needs cleaning is decided on the cart as stored now,
 * priced in memory (CartPricing::quote(), which writes nothing), and the
 * cleanup is decided again, and written, in a transaction that holds the
 * cart first (CartLock) on the cart as stored then: it never takes off a
 * coupon this page read but another request already replaced. A cart that
 * needs nothing takes no lock and writes nothing.
 */
final readonly class RefreshCartLines
{
    public function __construct(
        private CartPricing $pricing,
    ) {}

    /**
     * @return list<string> What changed, for the buyer. $cart holds the cart
     *                      as stored afterwards, its lines with their purchasable.
     */
    public function handle(Cart $cart): array
    {
        if (! $this->outdated($cart)) {
            return [];
        }

        return DB::transaction(function () use ($cart): array {
            CartLock::hold($cart);
            $cart->unsetRelation('lines')->refresh()->load('lines.purchasable');

            return $cart->isCompleted() ? [] : $this->refresh($cart);
        });
    }

    /**
     * Take a coupon that gives no discount any more (ended, switched off,
     * run out, already used by this customer) off the cart, with the line
     * adjustments it left: Shopper's own pricing keeps those and taxes the
     * lines as if they were still discounted. Nothing is redeemed or
     * released here. Runs in a transaction that holds the cart (CartLock),
     * on the cart as stored once it held it.
     *
     * @return string|null The coupon taken off
     */
    public function dropLapsedCoupon(Cart $cart): ?string
    {
        CartLock::hold($cart);

        if (blank($cart->coupon_code)) {
            return null;
        }

        $discount = $this->discountOf($cart);

        // Shopper looks the coupon up by its exact code.
        if ($discount instanceof Discount && $discount->code !== $cart->coupon_code) {
            $cart->forceFill(['coupon_code' => $discount->code])->save();
        }

        if (! self::usedByCustomer($discount, $cart) && $this->pricing->quote($cart)->discountTotal > 0) {
            return null;
        }

        $code = (string) $cart->coupon_code;
        CartLineAdjustment::query()->whereIn('cart_line_id', $cart->lines()->select('id'))->delete();
        $cart->forceFill(['coupon_code' => null])->save();
        $cart->lines->load('adjustments');

        return $code;
    }

    /**
     * The customer already redeemed this once-per-customer coupon on another order.
     */
    public static function usedByCustomer(?Discount $discount, Cart $cart): bool
    {
        $email = $cart->customer?->email ?? Auth::user()?->email;

        return $discount instanceof Discount
            && (bool) $discount->usage_limit_per_user
            && is_string($email)
            && DiscountRedemption::hasActiveRedemption($discount->id, $email);
    }

    /**
     * @return list<string>
     */
    private function refresh(Cart $cart): array
    {
        $notices = [];

        [$gone, $lines] = $cart->lines->partition(static fn (CartLine $line): bool => CustomerCart::unavailableReason($line) !== null);

        if ($gone->isNotEmpty()) {
            $gone->each->delete();
            $cart->setRelation('lines', $lines->values());
            $notices[] = __('Produk yang sudah tidak tersedia dihapus dari keranjangmu.');
        }

        foreach ($cart->lines as $line) {
            $livePrice = $this->changedPrice($cart, $line);

            if ($livePrice === null) {
                continue;
            }

            $line->update(['unit_price_amount' => $livePrice]);

            $purchasable = $line->purchasable;
            $name = $purchasable instanceof ProductVariant ? $purchasable->product->name : $purchasable->name;
            $notices[] = __('Harga :product berubah menjadi :price.', [
                'product' => $name,
                'price' => 'Rp'.number_format($livePrice, 0, ',', '.'),
            ]);
        }

        $coupon = $cart->lines->isEmpty() ? null : $this->dropLapsedCoupon($cart);

        if ($coupon !== null) {
            $notices[] = __('Kode promo :code sudah tidak berlaku dan dilepas dari keranjangmu.', ['code' => $coupon]);
        }

        // New prices (or fewer lines) change what the coupon takes off each line.
        $this->pricing->persistAdjustments($cart);

        return $notices;
    }

    /**
     * Whether the cart as stored now (read into $cart) holds anything the
     * cleanup changes.
     */
    private function outdated(Cart $cart): bool
    {
        $priced = $this->pricing->quote($cart);

        if ($cart->lines->contains(fn (CartLine $line): bool => CustomerCart::unavailableReason($line) !== null || $this->changedPrice($cart, $line) !== null)) {
            return true;
        }

        if ($cart->lines->isEmpty() || blank($cart->coupon_code)) {
            return false;
        }

        $discount = $this->discountOf($cart);

        return ($discount instanceof Discount && $discount->code !== $cart->coupon_code)
            || self::usedByCustomer($discount, $cart)
            || $priced->discountTotal <= 0;
    }

    /**
     * The live price of an available line when it differs from the line's.
     */
    private function changedPrice(Cart $cart, CartLine $line): ?int
    {
        $livePrice = (int) $line->purchasable?->getPrice($cart->currency_code)?->amount;

        return $livePrice > 0 && $livePrice !== (int) $line->unit_price_amount ? $livePrice : null;
    }

    private function discountOf(Cart $cart): ?Discount
    {
        $discount = Discount::query()
            ->whereRaw('lower(code) = ?', [mb_strtolower(trim((string) $cart->coupon_code))])
            ->first();

        return $discount instanceof Discount ? $discount : null;
    }
}
