<?php

declare(strict_types=1);

namespace App\Shipping;

/**
 * A picked delivery rate held against what checkout offers now
 * (App\Actions\Checkout\SelectedShipmentRates).
 */
enum PickedRateStatus
{
    /** Offered as picked: same service, driver, carrier, price and COD terms. */
    case Offered;

    /** The same service through the same carrier, at another price. */
    case Repriced;

    /** No longer offered as picked. */
    case Withdrawn;

    /** Priced in another currency than the goods: never added to them. */
    case OtherCurrency;
}
