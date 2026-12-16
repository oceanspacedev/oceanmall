<?php

declare(strict_types=1);

use App\Actions\ZoneSessionManager;
use App\DTO\CountryByZoneData;
use App\Models\Channel;
use App\Support\CartOwner;
use App\Support\CatalogCache;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\TaxZone;

if (! function_exists('cartSession')) {
    /**
     * The web session's cart, created when there is none (CartOwner::web():
     * the owner held, the cart looked up or created, held and checked, in
     * one transaction). A signed-in customer's is the customer's one open
     * cart, the one the app shows, so web and app never hold two. A write
     * goes through CartOwner::web()->write() itself (AddToCart), so the line
     * lands in the same transaction.
     */
    function cartSession(): Cart
    {
        return CartOwner::web()->write(static fn (Cart $cart): Cart => $cart, create: newWebCartAttributes());
    }
}

if (! function_exists('newWebCartAttributes')) {
    /**
     * The zone, currency and channel of a cart the web session creates: the
     * ones the session selected.
     *
     * @return array{currency_code: string, channel_id: int|null, zone_id: int|null}
     */
    function newWebCartAttributes(): array
    {
        return [
            'currency_code' => current_currency(),
            'channel_id' => Channel::query()->scopes('default')->value('id'),
            'zone_id' => ZoneSessionManager::getSession()?->zoneId,
        ];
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

            return CatalogCache::remember(
                CatalogCache::TAX,
                'tax_label.'.strtoupper($zone->countryCode),
                3600,
                static function () use ($zone): string {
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
                },
            );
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
