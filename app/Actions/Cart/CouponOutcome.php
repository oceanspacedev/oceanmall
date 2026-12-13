<?php

declare(strict_types=1);

namespace App\Actions\Cart;

/**
 * What putting a coupon on a cart did (ApplyCartCoupon).
 */
enum CouponOutcome
{
    /** The coupon now takes another amount off: the checkout picked for the old one is void. */
    case Applied;

    /** The cart already had this coupon for the same discount: nothing changed. */
    case Unchanged;

    /** The coupon takes nothing off this cart: the cart was left as it was. */
    case Refused;
}
