<?php

declare(strict_types=1);

use App\Actions\ZoneSessionManager;
use App\DTO\CountryByZoneData;
use App\Models\Channel;
use App\Models\User;
use App\Support\CustomerCart;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\TaxZone;

if (! function_exists('cartSession')) {
    /**
     * The web session's open cart. A signed-in customer's session without one
     * takes the customer's open cart, the one the app shows
     * (CustomerCart::current(): created under the customer lock only when
     * there is none), so web and app never hold two.
     */
    function cartSession(): Cart
    {
        $session = resolve(CartSessionManager::class);
        $cart = $session->current();

        if ($cart) {
            return $cart;
        }

        $user = auth()->user();

        if ($user instanceof User) {
            $cart = resolve(CustomerCart::class)->current($user);
            $session->use($cart);

            return $cart;
        }

        $zone = ZoneSessionManager::getSession();
        $defaultChannel = Channel::query()->scopes('default')->first();

        return $session->create([
            'currency_code' => current_currency(),
            'channel_id' => $defaultChannel?->id,
            'zone_id' => $zone?->zoneId,
        ]);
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
