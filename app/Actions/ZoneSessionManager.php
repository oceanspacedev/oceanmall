<?php

declare(strict_types=1);

namespace App\Actions;

use App\CheckoutSession;
use App\DTO\CountryByZoneData;
use App\Models\CartCheckout;
use App\Payment\ConfirmFirstAttempts;
use App\Support\CartLock;
use App\Support\StoreSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLineAdjustment;
use Shopper\Core\Models\Country;

final class ZoneSessionManager
{
    private const string KEY = 'zone_country_code';

    public static function checkSession(): bool
    {
        return session()->exists(self::KEY) && self::getSession() !== null;
    }

    public static function setSession(CountryByZoneData $zone): void
    {
        session()->put(self::KEY, $zone->countryCode);
    }

    public static function getSession(): ?CountryByZoneData
    {
        $countryCode = session()->get(self::KEY);

        if (! is_string($countryCode) || $countryCode === '') {
            return null;
        }

        return resolve(GetCountriesByZone::class)
            ->handle()
            ->firstWhere('countryCode', $countryCode);
    }

    /**
     * Ensure a shipping zone is selected. OceanMall is Indonesia-first — if the
     * visitor never picked a country, default to the store country (or ID).
     * A session holding a cart takes the cart's zone (followCart()).
     *
     * A read: it never moves or reprices the cart and does not wipe checkout
     * state. Only an explicit switch (setSessionForCountryCode()) moves a cart.
     */
    public static function ensureSession(?string $fallbackCountryCode = null): ?CountryByZoneData
    {
        if ($existing = self::getSession()) {
            return $existing;
        }

        self::followCart(resolve(CartSessionManager::class)->current());

        if ($followed = self::getSession()) {
            return $followed;
        }

        $countries = resolve(GetCountriesByZone::class)->handle();
        $fallbackCountryCode ??= self::defaultCountryCode();
        $zone = $countries->firstWhere('countryCode', $fallbackCountryCode) ?? $countries->first();

        if (! $zone instanceof CountryByZoneData) {
            return null;
        }

        self::setSession($zone);

        return $zone;
    }

    /**
     * The zone a page shows is the zone of the cart the session holds, so the
     * cart's money and the catalogue's prices are in one currency (the web
     * session is bound to the cart the app fills, whatever country the
     * browser selected before). The session's country is kept when it is in
     * the cart's zone; otherwise the store country, else the zone's first.
     * Browsing without a cart keeps the selected zone, and so does a cart in
     * a zone the store no longer sells in: the cart pages format its money
     * with its own currency_code until the buyer picks a country.
     *
     * Never writes the cart.
     */
    public static function followCart(?Cart $cart): void
    {
        if (! $cart instanceof Cart || $cart->isCompleted()) {
            return;
        }

        $current = self::getSession();

        if ($current instanceof CountryByZoneData && self::holds($cart, $current)) {
            return;
        }

        $countries = resolve(GetCountriesByZone::class)
            ->handle()
            ->filter(static fn (CountryByZoneData $country): bool => self::holds($cart, $country));
        $zone = $countries->firstWhere('countryCode', self::defaultCountryCode()) ?? $countries->first();

        if ($zone instanceof CountryByZoneData) {
            self::setSession($zone);
        }
    }

    /**
     * Whether the cart is priced in the zone, in the zone's currency.
     */
    private static function holds(Cart $cart, CountryByZoneData $zone): bool
    {
        return (int) $cart->zone_id === $zone->zoneId
            && strtoupper((string) $cart->currency_code) === strtoupper($zone->currencyCode);
    }

    private static function defaultCountryCode(): string
    {
        $countryId = resolve(StoreSettings::class)->get('country_id', ttl: 600);

        if ($countryId) {
            $code = Cache::remember(
                'oceanmall.country_cca2.'.(int) $countryId,
                86400,
                static fn (): ?string => Country::query()
                    ->whereKey($countryId)
                    ->value('cca2'),
            );

            if (is_string($code) && $code !== '') {
                return $code;
            }
        }

        return 'ID';
    }

    /**
     * The buyer picks a country: the session shows its zone and the cart
     * moves there (syncCartToZone()).
     *
     * @param  Cart|null  $cart  The cart the page showed (WebCart::shown()); the session's when not given
     */
    public static function setSessionForCountryCode(string $countryCode, ?Cart $cart = null): ?CountryByZoneData
    {
        $zone = resolve(GetCountriesByZone::class)
            ->handle()
            ->firstWhere('countryCode', $countryCode);

        if (! $zone) {
            return null;
        }

        $current = self::getSession();
        $cart ??= resolve(CartSessionManager::class)->current();

        // Selecting the country already shown is a no-op only when the
        // session's cart is held there too: otherwise it moves the cart.
        if ($current && $current->countryId === $zone->countryId && (! $cart instanceof Cart || self::holds($cart, $zone))) {
            return $zone;
        }

        $oldCurrency = current_currency();

        self::setSession($zone);

        ConfirmFirstAttempts::dropForm();
        session()->forget(CheckoutSession::KEY);

        if ($cart) {
            // An address in the previous country ships nowhere checkout quotes now.
            self::syncCartToZone($cart, $zone, forgetAddress: true);
        }

        Cache::forget("home_featured_products_{$oldCurrency}");
        Cache::forget("home_featured_products_{$zone->currencyCode}");

        return $zone;
    }

    /**
     * Moves the cart to the zone: its coupon and line adjustments go, and a
     * new currency reprices the lines (a line without a price there goes).
     * One transaction holds the cart first (CartLock), like every writer of
     * its coupon and adjustments, and reads it again: a cart ordered
     * meanwhile is left as its order priced it, and a cart a login merged
     * away meanwhile is not there to move.
     */
    private static function syncCartToZone(Cart $read, CountryByZoneData $zone, bool $forgetAddress = false): void
    {
        DB::transaction(static function () use ($read, $zone, $forgetAddress): void {
            if (! CartLock::holdIfPresent($read)) {
                return;
            }

            $cart = Cart::query()->find($read->getKey());

            if (! $cart instanceof Cart || $cart->isCompleted()) {
                return;
            }

            if ($forgetAddress) {
                CartCheckout::forget($cart);
            }

            $currencyChanged = strtoupper((string) $cart->currency_code) !== strtoupper($zone->currencyCode);

            $cart->update([
                'zone_id' => $zone->zoneId,
                'currency_code' => $zone->currencyCode,
                'coupon_code' => null,
            ]);

            CartLineAdjustment::query()
                ->whereIn('cart_line_id', $cart->lines()->select('id'))
                ->delete();

            if (! $currencyChanged) {
                return;
            }

            foreach ($cart->lines()->with('purchasable')->get() as $line) {
                $purchasable = $line->purchasable;
                $price = is_object($purchasable) && method_exists($purchasable, 'getPrice')
                    ? $purchasable->getPrice($zone->currencyCode)
                    : null;

                if (! $price || (int) $price->amount <= 0) {
                    $line->delete();

                    continue;
                }

                if ((int) $line->unit_price_amount !== (int) $price->amount) {
                    $line->update(['unit_price_amount' => (int) $price->amount]);
                }
            }
        });
    }
}
