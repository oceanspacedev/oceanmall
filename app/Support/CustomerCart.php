<?php

declare(strict_types=1);

namespace App\Support;

use App\Actions\Cart\ApplyCartCoupon;
use App\Actions\Cart\ChangeCartLines;
use App\Actions\Cart\CouponOutcome;
use App\Actions\GetCountriesByZone;
use App\CheckoutSession;
use App\Models\CartCheckout;
use App\Models\Channel;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Payment\ConfirmFirstAttempts;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Exceptions\InsufficientStockException;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Contracts\Priceable;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Models\Discount;
use Throwable;

/**
 * Resolve the open Shopper cart for a mobile customer without PHP session.
 *
 * Guests are keyed by X-Cart-Token (stored in cart metadata), matching the
 * web storefront's session cart. Login merges the guest cart into the
 * customer's one open cart (merge()).
 */
final class CustomerCart
{
    /** Upper bound for one cart line, shared by add, update and guest-cart merge. */
    public const MAX_LINE_QUANTITY = 10;

    /** How often a login merge picks the customer's cart again after the one it picked was ordered. */
    private const int MERGE_ATTEMPTS = 5;

    public static function unavailableReason(CartLine $line): ?string
    {
        $purchasable = $line->purchasable;

        if (! $purchasable instanceof Model) {
            return 'Produk dalam keranjang sudah tidak tersedia.';
        }

        if (method_exists($purchasable, 'trashed') && $purchasable->trashed()) {
            return 'Produk dalam keranjang sudah tidak tersedia.';
        }

        $product = $purchasable instanceof ProductVariant
            ? $purchasable->product
            : $purchasable;

        if (! $product instanceof Product) {
            return 'Produk dalam keranjang sudah tidak tersedia.';
        }

        if (method_exists($product, 'trashed') && $product->trashed()) {
            return 'Produk dalam keranjang sudah tidak tersedia.';
        }

        if ($product->type === ProductType::External) {
            return 'Produk eksternal tidak dapat dibeli melalui keranjang.';
        }

        if (! $product->isPublished()) {
            return 'Produk dalam keranjang sudah tidak dipublikasikan.';
        }

        return null;
    }

    /**
     * The customer's open cart; with a guest token, the guest cart merged
     * into it first (merge()). Without an open cart, one is created once the
     * customer is held and still has none: a login adopting a guest cart
     * meanwhile is waited for, and its cart returned.
     *
     * @param  array{currency_code?: string, channel_id?: int, zone_id?: int}  $newCart  The zone, currency and channel of a cart created here (the web session's); the store default otherwise. An existing cart keeps its own.
     *
     * @throws CustomerGone The account was deleted meanwhile
     */
    public function current(User $user, ?string $guestToken = null, array $newCart = []): Cart
    {
        $guest = is_string($guestToken) && $guestToken !== ''
            ? $this->findGuest($guestToken)
            : null;

        if ($guest instanceof Cart) {
            return $this->merge($user, $guest)[0];
        }

        return $this->open($user) ?? DB::transaction(function () use ($user, $newCart): Cart {
            CartLock::holdCustomer($user);

            return $this->open($user) ?? $this->create($user->id, attributes: $newCart);
        });
    }

    /**
     * The device's guest cart (X-Cart-Token), merged into the customer's
     * open cart when there is one (merge()): what a signed-in app request
     * does before it reaches the customer's cart (CartOwner).
     *
     * @throws CustomerGone
     */
    public function absorbGuest(User $user, ?string $guestToken): void
    {
        $guest = is_string($guestToken) && $guestToken !== '' ? $this->findGuest($guestToken) : null;

        if ($guest instanceof Cart) {
            $this->merge($user, $guest);
        }
    }

    /**
     * Merge a web storefront session guest cart into the newly logged-in
     * user's open cart (merge()); the session then holds that cart.
     *
     * @param  string|null  $checkoutVersion  The guest cart's checkout the request confirmed (CartCheckout::version()): checked again once the merge holds the carts
     * @return list<string> The products left on the guest cart: the customer's cart has no price for them
     *
     * @throws CheckoutChanged The guest cart's checkout is no longer $checkoutVersion: nothing merged
     */
    public function mergeSessionCart(User $user, ?Cart $sessionCart, ?string $checkoutVersion = null): array
    {
        if (! $sessionCart instanceof Cart || $sessionCart->completed_at !== null) {
            $this->useExistingCustomerCart($user);

            return [];
        }

        if ($sessionCart->customer_id !== null && (int) $sessionCart->customer_id !== (int) $user->id) {
            resolve(CartSessionManager::class)->forget();
            $this->useExistingCustomerCart($user);

            return [];
        }

        [$cart, $unpriced] = $this->merge($user, $sessionCart, $checkoutVersion);
        resolve(CartSessionManager::class)->use($cart);

        return $unpriced;
    }

    /**
     * What the buyer is told about guest lines a merge left behind
     * (mergeSessionCart()).
     *
     * @param  list<string>  $products
     */
    public static function unpricedNotice(array $products, string $currency): string
    {
        return __(':products tidak dipindahkan ke keranjang akunmu karena belum punya harga dalam :currency.', [
            'products' => implode(', ', array_unique($products)),
            'currency' => $currency,
        ]);
    }

    /**
     * The guest token's open cart, created when it has none. Looked up and
     * created holding the token (CartLock::holdGuestToken()) until the
     * transaction commits: a Buy Now creating the token's cart meanwhile is
     * waited for and its cart returned, never a second one.
     */
    public function forGuest(string $guestToken): Cart
    {
        return DB::transaction(function () use ($guestToken): Cart {
            CartLock::holdGuestToken($guestToken);

            return $this->findGuest($guestToken) ?? $this->create(null, $guestToken);
        });
    }

    public function findGuest(string $guestToken): ?Cart
    {
        $cart = Cart::query()
            ->whereNull('customer_id')
            ->whereNull('completed_at')
            ->where('metadata->guest_token', $guestToken)
            ->latest('id')
            ->first();

        return $cart instanceof Cart ? $cart : null;
    }

    /**
     * The open guest cart a web guest's first add created for the browser
     * session (CartOwner::sessionKey()), for a request of that session that
     * started before the session saved the cart's id.
     */
    public function findForSession(string $sessionKey): ?Cart
    {
        $cart = Cart::query()
            ->whereNull('customer_id')
            ->whereNull('completed_at')
            ->where('metadata->session_key', $sessionKey)
            ->latest('id')
            ->first();

        return $cart instanceof Cart ? $cart : null;
    }

    public function tokenFrom(Request $request): ?string
    {
        $token = $request->header('X-Cart-Token');
        if (! is_string($token)) {
            return null;
        }

        $token = trim($token);

        return Str::isUuid($token) ? $token : null;
    }

    private function useExistingCustomerCart(User $user): void
    {
        // The checkout in this session was made for the cart it held before.
        ConfirmFirstAttempts::dropForm();
        session()->forget([CheckoutSession::KEY, 'checkout_cart_id']);

        $existing = $this->open($user);

        if ($existing instanceof Cart) {
            resolve(CartSessionManager::class)->use($existing);
        }
    }

    /**
     * The customer's one open cart, as the app and a signed-in browser show
     * it; null when there is none. Read only: it holds nothing.
     */
    public function open(User $user): ?Cart
    {
        // Prefer the newest open cart that still has lines: a stray empty cart
        // (e.g. created by a session-only code path) must not hide the real one.
        $cart = Cart::query()
            ->where('customer_id', $user->id)
            ->whereNull('completed_at')
            ->orderByRaw(sprintf(
                'exists (select 1 from %1$s where %1$s.cart_id = %2$s.id) desc',
                shopper_table('cart_lines'),
                shopper_table('carts'),
            ))
            ->latest('id')
            ->first();

        return $cart instanceof Cart ? $cart : null;
    }

    /**
     * A new open cart: the customer's, a guest token's or a browser
     * session's (its session key). Only a transaction that holds that
     * owner creates one (CartOwner, forGuest(), current()).
     *
     * @param  array{currency_code?: string, channel_id?: int, zone_id?: int}  $attributes  The zone, currency and channel to create it in; the store default for any not given
     */
    public function create(?int $customerId, ?string $guestToken = null, ?string $sessionKey = null, array $attributes = []): Cart
    {
        $attributes = array_filter($attributes, static fn (mixed $value): bool => $value !== null);

        if (! isset($attributes['zone_id'])) {
            $countries = resolve(GetCountriesByZone::class)->handle();
            $zone = $countries->firstWhere('countryCode', 'ID') ?? $countries->first();
            $attributes += ['zone_id' => $zone?->zoneId, 'currency_code' => shopper_currency()];
        }

        return Cart::query()->create([
            'currency_code' => $attributes['currency_code'] ?? shopper_currency(),
            'channel_id' => $attributes['channel_id'] ?? Channel::query()->scopes('default')->value('id'),
            'zone_id' => $attributes['zone_id'],
            'customer_id' => $customerId,
            'metadata' => array_filter(['guest_token' => $guestToken, 'session_key' => $sessionKey]) ?: null,
        ]);
    }

    /**
     * Puts the guest cart's lines into the customer's one open cart and
     * returns that cart. One transaction holds the customer first
     * (CartLock::holdCustomer(): another merge, a first cart or an account
     * deletion of the same customer waits), picks the customer's open cart
     * (open()), then holds both carts, the lower id first
     * (CartLock), and reads them again:
     *
     *   - The customer's cart was ordered meanwhile: nothing is written; the
     *     merge starts over and picks the customer's open cart again (one
     *     another request created meanwhile, else none).
     *   - The customer has no other open cart: the guest cart becomes it, as
     *     it is (adopt()).
     *   - The guest cart was merged, adopted by someone else or ordered
     *     meanwhile: nothing moves.
     *   - Otherwise each line is added the way the storefront adds one
     *     (ChangeCartLines: the cart's adjustments written again and its
     *     delivery voided), clamped to the per-line limit and to the stock.
     *     A product without a price in the customer's cart currency stays
     *     on the guest cart, and is named in the result.
     *     The guest coupon follows when the customer's cart has none and it
     *     takes something off (ApplyCartCoupon, which voids the delivery).
     *     Only the lines that were copied (or had nothing left to buy) leave
     *     the guest cart, which goes once it is empty, also when it was
     *     empty to begin with.
     *
     * The delivery is voided only by what changed the customer's cart, in
     * that transaction: a merge that moves nothing keeps the courier picked.
     * After a change, the payment picked in the app or this web session is
     * forgotten too.
     *
     * With $checkoutVersion, the guest cart's checkout is compared once the
     * carts are held: another version merges nothing (CheckoutChanged).
     *
     * @return array{0: Cart, 1: list<string>} The customer's open cart, and the products left on the guest cart for want of a price
     *
     * @throws CheckoutChanged
     */
    private function merge(User $user, Cart $source, ?string $checkoutVersion = null): array
    {
        for ($attempt = 1; $attempt <= self::MERGE_ATTEMPTS; $attempt++) {
            $merged = DB::transaction(fn (): ?array => $this->mergeOnce($user, $source, $checkoutVersion));

            if ($merged === null) {
                continue;
            }

            [$cart, $changed, $unpriced] = $merged;

            if ($changed) {
                resolve(CustomerCheckoutState::class)->forget($user);

                if (request()->hasSession()) {
                    session()->forget(CheckoutSession::PAYMENT);
                }
            }

            return [$cart, $unpriced];
        }

        throw new RuntimeException("The customer's open cart kept being ordered while the login merge waited for it.");
    }

    /**
     * @return array{0: Cart, 1: bool, 2: list<string>}|null The customer's open cart, whether the merge changed it and the products left on the guest cart; null when the cart it picked was ordered before the merge held it
     *
     * @throws CheckoutChanged
     */
    private function mergeOnce(User $user, Cart $source, ?string $checkoutVersion): ?array
    {
        CartLock::holdCustomer($user);
        $target = $this->open($user);

        if (! $target instanceof Cart || $target->id === $source->id) {
            return [...$this->adopt($source, $user, $checkoutVersion), []];
        }

        // Either cart may be gone by now (ordered and pruned, deleted with
        // an account): it is read again below and the merge decides there.
        foreach ($source->id < $target->id ? [$source, $target] : [$target, $source] as $cart) {
            CartLock::holdIfPresent($cart);
        }

        $customer = Cart::query()->find($target->id);

        if (! $customer instanceof Cart || $customer->isCompleted() || (int) $customer->customer_id !== $user->id) {
            return null;
        }

        $guest = Cart::query()->find($source->id);
        self::confirmCheckout($guest, $checkoutVersion);

        if (! $this->mergeable($guest, $user)) {
            return [$customer, false, []];
        }

        $lines = resolve(ChangeCartLines::class);
        $leaving = [];
        $unpriced = [];
        $changed = false;

        foreach ($guest->lines()->with('purchasable')->get() as $line) {
            $purchasable = $line->purchasable;

            try {
                // A line with nothing left to buy is not carried over.
                $added = $purchasable instanceof Model && $purchasable instanceof Priceable
                    ? $this->copyLine($lines, $customer, $purchasable, (int) $line->quantity)
                    : 0;
            } catch (NoPriceInCartCurrency) {
                $unpriced[] = self::productName($purchasable);

                continue;
            }

            if ($added !== null) {
                $leaving[] = $line->id;
                $changed = $changed || $added > 0;
            }
        }

        $changed = $this->carryCoupon($guest, $customer) || $changed;

        CartLine::query()->whereIn('id', $leaving)->delete();

        if (! $guest->lines()->exists()) {
            $guest->addresses()->delete();
            $guest->delete();
        }

        return [$customer->refresh(), $changed, $unpriced];
    }

    /**
     * @throws CheckoutChanged The cart's checkout is no longer at the version confirmed (or the cart is gone)
     */
    private static function confirmCheckout(?Cart $cart, ?string $checkoutVersion): void
    {
        if ($checkoutVersion !== null && (! $cart instanceof Cart || CartCheckout::of($cart)->version() !== $checkoutVersion)) {
            throw new CheckoutChanged;
        }
    }

    private static function productName(Model $purchasable): string
    {
        $product = $purchasable instanceof ProductVariant ? $purchasable->product : $purchasable;
        $name = (string) $product?->getAttribute('name');

        return $purchasable instanceof ProductVariant && filled($purchasable->name) ? $name.' ('.$purchasable->name.')' : $name;
    }

    /**
     * The customer has no open cart but $source, which becomes the
     * customer's as it is, its delivery voided. A source gone, ordered or
     * someone else's meanwhile leaves the customer a new cart.
     *
     * @return array{0: Cart, 1: bool}
     *
     * @throws CheckoutChanged
     */
    private function adopt(Cart $source, User $user, ?string $checkoutVersion = null): array
    {
        // A guest cart gone meanwhile is not mergeable: the customer gets a new one.
        CartLock::holdIfPresent($source);
        $guest = Cart::query()->find($source->id);
        self::confirmCheckout($guest, $checkoutVersion);

        if (! $this->mergeable($guest, $user)) {
            return [$this->create($user->id), false];
        }

        if ((int) $guest->customer_id === $user->id) {
            return [$guest, false];
        }

        $guest->forceFill([
            'customer_id' => $user->id,
            'metadata' => $this->withoutGuestToken($guest->metadata),
        ])->save();
        // A delivery or payment still picked was picked for a guest's cart.
        CartCheckout::forgetDelivery($guest);

        return [$guest, true];
    }

    /**
     * @phpstan-assert-if-true Cart $cart
     */
    private function mergeable(?Cart $cart, User $user): bool
    {
        return $cart instanceof Cart
            && ! $cart->isCompleted()
            && ($cart->customer_id === null || (int) $cart->customer_id === $user->id);
    }

    /**
     * Adds one guest line to the customer's cart, clamped to the per-line
     * limit and to the stock, so a merge never drops the whole line.
     *
     * @return int|null The quantity added (0: no room for it, the guest line goes anyway); null when the copy failed: the guest line stays where it is
     *
     * @throws NoPriceInCartCurrency The target cart cannot price it: the guest line stays where it is
     */
    private function copyLine(ChangeCartLines $lines, Cart $target, Model&Priceable $purchasable, int $quantity): ?int
    {
        $existing = (int) $target->lines()
            ->where('purchasable_type', $purchasable->getMorphClass())
            ->where('purchasable_id', $purchasable->getKey())
            ->value('quantity');

        $quantity = min($quantity, self::MAX_LINE_QUANTITY - $existing);
        if ($quantity < 1) {
            return 0;
        }

        try {
            $lines->add($target, $purchasable, $quantity);
        } catch (InsufficientStockException $e) {
            $room = $e->available - $existing;
            if ($room < 1) {
                return 0;
            }

            try {
                $lines->add($target, $purchasable, $quantity = min($quantity, $room));
            } catch (Throwable $retry) {
                report($retry);

                return null;
            }
        } catch (NoPriceInCartCurrency $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return $quantity;
    }

    /**
     * True when the guest coupon now discounts the customer's cart.
     */
    private function carryCoupon(Cart $guest, Cart $customer): bool
    {
        if (blank($guest->coupon_code) || filled($customer->refresh()->coupon_code)) {
            return false;
        }

        $discount = Discount::query()
            ->whereRaw('lower(code) = ?', [mb_strtolower(trim((string) $guest->coupon_code))])
            ->first();

        if (! $discount instanceof Discount) {
            return false;
        }

        try {
            return resolve(ApplyCartCoupon::class)->handle($customer, $discount) === CouponOutcome::Applied;
        } catch (Throwable) {
            // Keep the customer's cart without the guest coupon.
            return false;
        }
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     * @return array<string, mixed>|null
     */
    private function withoutGuestToken(mixed $metadata): ?array
    {
        $data = is_array($metadata) ? $metadata : [];
        unset($data['guest_token'], $data['session_key']);

        return $data === [] ? null : $data;
    }
}
