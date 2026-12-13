<?php

declare(strict_types=1);

use App\Actions\ZoneSessionManager;
use App\DTO\CountryByZoneData;
use App\Models\Channel;
use App\Models\User;
use App\Support\CustomerCart;
use App\Support\WebCart;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\TaxZone;

if (! function_exists('cartSession')) {
    /**
     * The web session's cart, for a write (WebCart): created when there is
     * none, in the zone and currency the session selected. A signed-in
     * customer's is created as the customer's one open cart, the one the app
     * shows (CustomerCart::current(), under the customer lock, only when
     * there is none), so web and app never hold two.
     */
    function cartSession(): Cart
    {
        $cart = resolve(WebCart::class)->current();

        if ($cart instanceof Cart) {
            return $cart;
        }

        $zone = ZoneSessionManager::getSession();
        $attributes = [
            'currency_code' => current_currency(),
            'channel_id' => Channel::query()->scopes('default')->value('id'),
            'zone_id' => $zone?->zoneId,
        ];
        $session = resolve(CartSessionManager::class);
        $user = auth()->user();

        if (! $user instanceof User) {
            return $session->create($attributes);
        }

        $cart = resolve(CustomerCart::class)->current($user, newCart: $attributes);
        $session->use($cart);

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
