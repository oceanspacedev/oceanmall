<?php

declare(strict_types=1);

namespace App\Shipping;

use Shopper\Shipping\DataTransferObjects\Package;
use Shopper\Shipping\DataTransferObjects\ShippingRate;

/**
 * What the shipping providers answered for one parcel
 * (App\Actions\Checkout\FetchDeliveryRates::ask()). The store's own selling
 * terms (carriers switched on and in the zone, zone options and their
 * prices) are applied to it separately (offer()), so they can be read again
 * from the database for the same answers without asking a provider again.
 */
final readonly class ParcelQuote
{
    /**
     * @param  array<string, mixed>  $shippingAddress
     * @param  array<int, Package>  $packages
     * @param  int|null  $itemValue  The goods value the providers were asked to price
     * @param  int  $quoteChains  How many provider quote chains there are (0: zone options only)
     * @param  list<array{owner: string, driver: string, rates: list<ShippingRate>, details: array<string, array<string, mixed>>}>  $answers  Each provider asked, in the order asked
     * @param  string|null  $currency  The currency of the goods (the cart's): only rates in it are offered; null offers every rate (a quote for no cart)
     */
    public function __construct(
        public array $shippingAddress,
        public array $packages,
        public ?int $itemValue,
        public int $quoteChains,
        public array $answers,
        public ?string $currency = null,
    ) {}
}
