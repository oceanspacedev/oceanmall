<?php

declare(strict_types=1);

use App\Actions\ZoneSessionManager;
use App\DTO\CountryByZoneData;
use App\Models\Channel;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\TaxZone;

if (! function_exists('cartSession')) {
    function cartSession(): Cart
    {
        $session = resolve(CartSessionManager::class);
        $cart = $session->current();

        if (! $cart) {
            $zone = ZoneSessionManager::getSession();
            $defaultChannel = Channel::query()->scopes('default')->first();

            $cart = $session->create([
                'currency_code' => current_currency(),
                'channel_id' => $defaultChannel?->id,
                'zone_id' => $zone?->zoneId,
                'customer_id' => auth()->id(),
            ]);
        }

        return $cart;
    }
}

if (! function_exists('current_currency')) {
    function current_currency(): string
    {
        return ZoneSessionManager::getSession()?->currencyCode ?? shopper_currency();
    }
}

if (! function_exists('current_tax_label')) {
    function current_tax_label(): string
    {
        return once(function (): string {
            $zone = ZoneSessionManager::getSession();

            if (! $zone instanceof CountryByZoneData) {
                return '';
            }

            $taxZone = TaxZone::query()
                ->whereHas('country', fn ($q) => $q->where('cca2', $zone->countryCode))
                ->whereNull('province_code')
                ->first();

            if (! $taxZone instanceof TaxZone) {
                return '';
            }

            return $taxZone->is_tax_inclusive
                ? 'termasuk pajak'
                : 'belum pajak';
        });
    }
}

if (! function_exists('total_tax_label')) {
    /**
     * What the checkout total says about tax. A computed tax is always inside
     * it: inclusive prices hold it, exclusive prices get it added. Before the
     * cart has a tax destination (CalculateTax needs its shipping country),
     * the store's price convention holds. After that a zero tax is the whole
     * tax, so the total gets no qualifier.
     */
    function total_tax_label(int $taxTotal, Cart $cart): string
    {
        if ($taxTotal > 0) {
            return 'termasuk pajak';
        }

        return $cart->shippingAddress()?->country?->cca2 ? '' : current_tax_label();
    }
}
