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
     * The checkout as the session store holds it now, not as this request
     * read it: another request of the same session (a second tab) may have
     * saved an address or a delivery option since, or the session may be
     * gone (expired, evicted, signed out), which leaves no checkout ([]).
     * A session this request opened is saved nowhere yet, so no other
     * request can have changed it: its checkout is this request's own.
     *
     * @return array<string, mixed>
     */
    public static function saved(): array
    {
        $store = session()->driver();

        // The store's own read (handler, serialization, encryption), without
        // touching this request's copy of the session.
        $saved = (fn (): array => $this->readFromHandler())->call($store);

        if ($saved === [] && request()->cookies->get($store->getName()) !== $store->getId()) {
            return (array) $store->get(self::KEY, []);
        }

        return (array) ($saved[self::KEY] ?? []);
    }

    /**
     * For a request that read the checkout before a slow call and ends
     * without an order: the session it saves holds the checkout as stored
     * now, with $changes (what this request set itself) on top, never the
     * address and picks it read over the ones another request saved
     * meanwhile, nor a checkout that is gone.
     *
     * @param  array<string, mixed>  $changes  Checkout keys this request set
     */
    public static function keepSaved(array $changes = []): void
    {
        $saved = self::saved();

        if ($saved === []) {
            session()->forget(self::KEY);

            return;
        }

        session()->put(self::KEY, [...$saved, ...$changes]);
    }

    /**
     * The allocation plan the rates page stored. The session is JSON
     * (config/session.php), so on any later request it is an array.
     */
    public static function allocationPlan(): ?AllocationPlan
    {
        return AllocationPlan::from(session()->get(self::ALLOCATION_PLAN));
    }
}
