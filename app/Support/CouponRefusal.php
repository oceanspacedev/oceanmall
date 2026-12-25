<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\DiscountRedemption;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\DiscountCondition;
use Shopper\Core\Enum\DiscountEligibility;
use Shopper\Core\Enum\DiscountRequirement;
use Shopper\Core\Enum\DiscountStatus;
use Shopper\Core\Models\Discount;

/**
 * Why a coupon is not applied, in the words the web and the app both show.
 */
final class CouponRefusal
{
    /** What refuses the coupon whatever the cart holds; null when nothing does. */
    public static function of(?Discount $discount, ?string $email): ?string
    {
        // One switched off by staff reads like one that never existed.
        if (! $discount instanceof Discount || ! $discount->is_active) {
            return 'Kode kupon tidak valid.';
        }

        return match (true) {
            $discount->status === DiscountStatus::Scheduled => 'Kupon ini baru berlaku mulai '.$discount->start_at->timezone('Asia/Jakarta')->translatedFormat('d M Y H.i').' WIB.',
            $discount->status === DiscountStatus::Expired => 'Masa berlaku kupon ini sudah berakhir.',
            $discount->hasReachedLimit() => 'Kuota kupon sudah habis.',
            $discount->usage_limit_per_user && $email !== null && DiscountRedemption::hasActiveRedemption($discount->id, $email) => 'Kupon ini hanya dapat digunakan satu kali per akun/email.',
            $discount->status !== DiscountStatus::Active => 'Kode kupon tidak valid.',
            default => null,
        };
    }

    /** What to tell the buyer when the coupon took nothing off this cart. */
    public static function forCart(Discount $discount, Cart $cart): string
    {
        $eligibility = $discount->eligibility instanceof DiscountEligibility ? $discount->eligibility->value : $discount->eligibility;

        if ($cart->customer_id === null && ($discount->usage_limit_per_user || $eligibility === DiscountEligibility::Customers->value)) {
            return 'Masuk ke akunmu dulu untuk memakai kupon ini.';
        }

        // The same order as Shopper's DiscountValidator: a coupon of another
        // zone must not be refused for a minimum the buyer could reach.
        if ($discount->zone_id && $cart->zone_id !== $discount->zone_id) {
            return 'Kupon ini tidak berlaku di wilayah belanjamu.';
        }

        if ($eligibility === DiscountEligibility::Customers->value && ! self::isFor($discount, $cart)) {
            return 'Kupon ini tidak berlaku untuk akunmu.';
        }

        $minimum = (int) $discount->min_required_value;
        $requirement = $discount->min_required instanceof DiscountRequirement ? $discount->min_required->value : $discount->min_required;

        if ($requirement === DiscountRequirement::Price->value && (int) $cart->lines->sum(static fn ($line): int => (int) $line->unit_price_amount * (int) $line->quantity) < $minimum) {
            return 'Kupon ini berlaku untuk belanja minimal '.CustomerMoney::format($minimum, (string) $cart->currency_code).'.';
        }

        if ($requirement === DiscountRequirement::Quantity->value && (int) $cart->lines->sum('quantity') < $minimum) {
            return "Kupon ini berlaku untuk pembelian minimal {$minimum} barang.";
        }

        return 'Kupon tidak dapat digunakan untuk keranjang ini.';
    }

    private static function isFor(Discount $discount, Cart $cart): bool
    {
        return $discount->items()
            ->where('condition', DiscountCondition::Eligibility)
            ->where('discountable_type', config('auth.providers.users.model'))
            ->where('discountable_id', $cart->customer_id)
            ->exists();
    }
}
