<?php

declare(strict_types=1);

namespace App\Actions;

use App\CheckoutSession;
use App\DTO\CountryByZoneData;
use App\Models\CartCheckout;
use App\Payment\ConfirmFirstAttempts;
use App\Support\CartLock;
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
     * A cart the session already holds in an enabled zone (a signed-in
     * customer's, which the app shares) keeps it: the session takes that
     * zone. Only switching zone (setSessionForCountryCode()) moves a cart.
     *
     * Unlike setSessionForCountryCode(), this does not wipe checkout state.
     */
    public static function ensureSession(?string $fallbackCountryCode = null): ?CountryByZoneData
    {
        if ($existing = self::getSession()) {
            return $existing;
        }

        $countries = resolve(GetCountriesByZone::class)->handle();

        if ($countries->isEmpty()) {
            return null;
        }

        $fallbackCountryCode ??= self::defaultCountryCode();
        $cart = resolve(CartSessionManager::class)->current();
        $cartZone = $cart instanceof Cart
            ? $countries->filter(static fn (CountryByZoneData $country): bool => $country->zoneId === (int) $cart->zone_id
                && strtoupper($country->currencyCode) === strtoupper((string) $cart->currency_code))
            : collect();

        $zone = $cartZone->firstWhere('countryCode', $fallbackCountryCode)
            ?? $cartZone->first()
            ?? $countries->firstWhere('countryCode', $fallbackCountryCode)
            ?? $countries->first();

        if (! $zone instanceof CountryByZoneData) {
            return null;
        }

        self::setSession($zone);

        if ($cart && ($cart->zone_id !== $zone->zoneId || strtoupper((string) $cart->currency_code) !== strtoupper($zone->currencyCode))) {
            self::syncCartToZone($cart, $zone);
        }

        return $zone;
    }

    private static function defaultCountryCode(): string
    {
        $countryId = shopper_setting('country_id');

        if ($countryId) {
            $code = Country::query()
                ->whereKey($countryId)
                ->value('cca2');

            if (is_string($code) && $code !== '') {
                return $code;
            }
        }

        return 'ID';
    }

    public static function setSessionForCountryCode(string $countryCode): ?CountryByZoneData
    {
        $zone = resolve(GetCountriesByZone::class)
            ->handle()
            ->firstWhere('countryCode', $countryCode);

        if (! $zone) {
            return null;
        }

        $current = self::getSession();

        if ($current && $current->countryId === $zone->countryId) {
            return $zone;
        }

        $oldCurrency = current_currency();

        self::setSession($zone);

        ConfirmFirstAttempts::dropForm();
        session()->forget(CheckoutSession::KEY);

        $cart = resolve(CartSessionManager::class)->current();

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
            CartLock::hold($read);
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
