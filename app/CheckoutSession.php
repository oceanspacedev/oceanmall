<?php

declare(strict_types=1);

namespace App;

use App\DTO\AllocationPlan;

final class CheckoutSession
{
    public const string KEY = 'checkout';

    public const string SHIPPING_ADDRESS = 'checkout.shipping_address';

    public const string BILLING_ADDRESS = 'checkout.billing_address';

    public const string SAME_AS_SHIPPING = 'checkout.same_as_shipping';

    public const string SHIPPING_OPTION = 'checkout.shipping_option';

    public const string PAYMENT = 'checkout.payment';

    public const string ALLOCATION_PLAN = 'checkout.allocation_plan';

    public const string SHIPPING_OPTIONS_BY_SHIPMENT = 'checkout.shipping_options_by_shipment';

    /**
     * The allocation plan the rates page stored. The session is JSON
     * (config/session.php), so on any later request it is an array.
     */
    public static function allocationPlan(): ?AllocationPlan
    {
        return AllocationPlan::from(session()->get(self::ALLOCATION_PLAN));
    }
}
