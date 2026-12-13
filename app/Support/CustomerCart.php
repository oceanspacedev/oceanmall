<?php

declare(strict_types=1);

namespace App\Support;

use App\Actions\Cart\ApplyCartCoupon;
use App\Actions\Cart\ChangeCartLines;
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
 * web storefront's session cart. Login absorbs the guest cart into the user.
 */
final class CustomerCart
{
    /** Upper bound for one cart line, shared by add, update and guest-cart merge. */
    public const MAX_LINE_QUANTITY = 10;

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

    public function current(User $user, ?string $guestToken = null): Cart
    {
        $existing = $this->findCustomer($user);
        $guest = is_string($guestToken) && $guestToken !== ''
            ? $this->findGuest($guestToken)
            : null;

        if ($guest instanceof Cart && $existing instanceof Cart && $guest->id !== $existing->id) {
            $cart = $this->absorb($guest, $existing, $user);
            // The cart's contents changed: the courier quote, allocation and
            // payment picked for the old contents are stale (the checkout
            // outlives a logout).
            $this->forgetCheckout($user, $cart);

            return $cart;
        }

        if ($guest instanceof Cart && ! $existing instanceof Cart) {
            $this->adopt($guest, $user);
            // A payment still picked was picked for another cart.
            $this->forgetCheckout($user, $guest);

            return $guest->refresh();
        }

        if ($existing instanceof Cart) {
            return $existing;
        }

        return $this->createCart($user->id);
    }

    /**
     * Merge a web storefront session guest cart into the newly logged-in user's
     * open cart. Without a guest cart the session takes the user's open cart.
     */
    public function mergeSessionCart(User $user, ?Cart $sessionCart): void
    {
        if (! $sessionCart instanceof Cart || $sessionCart->completed_at !== null) {
            $this->useExistingCustomerCart($user);

            return;
        }

        if ($sessionCart->customer_id !== null && (int) $sessionCart->customer_id !== (int) $user->id) {
            resolve(CartSessionManager::class)->forget();
            $this->useExistingCustomerCart($user);

            return;
        }

        $sessionCart->loadMissing('lines.purchasable');
        $existing = $this->findCustomer($user);

        if ($sessionCart->lines->isEmpty()) {
            if ($existing instanceof Cart && (int) $existing->id !== (int) $sessionCart->id) {
                $sessionCart->addresses()->delete();
                $sessionCart->delete();
                resolve(CartSessionManager::class)->use($existing);
            }

            return;
        }

        if ($existing instanceof Cart && (int) $existing->id !== (int) $sessionCart->id) {
            $cart = $this->absorb($sessionCart, $existing, $user);
            resolve(CartSessionManager::class)->use($cart);
            $this->forgetCheckout($user, $cart);

            return;
        }

        if ($sessionCart->customer_id === null) {
            $this->adopt($sessionCart, $user);
            $this->forgetCheckout($user, $sessionCart);
        }
    }

    /**
     * The cart changed hands or contents: the delivery and payment picked
     * for it are void (AGENTS: absorbing / adopting a guest cart).
     */
    private function forgetCheckout(User $user, Cart $cart): void
    {
        CartCheckout::forgetDelivery($cart);
        resolve(CustomerCheckoutState::class)->forget($user);

        if (request()->hasSession()) {
            session()->forget(CheckoutSession::PAYMENT);
        }
    }

    public function forGuest(string $guestToken): Cart
    {
        return $this->findGuest($guestToken) ?? $this->createCart(null, $guestToken);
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

        $existing = $this->findCustomer($user);

        if ($existing instanceof Cart) {
            resolve(CartSessionManager::class)->use($existing);
        }
    }

    private function findCustomer(User $user): ?Cart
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

    private function createCart(?int $customerId, ?string $guestToken = null): Cart
    {
        $countries = resolve(GetCountriesByZone::class)->handle();
        $zone = $countries->firstWhere('countryCode', 'ID') ?? $countries->first();
        $defaultChannel = Channel::query()->scopes('default')->first();

        return Cart::query()->create([
            'currency_code' => shopper_currency(),
            'channel_id' => $defaultChannel?->id,
            'zone_id' => $zone?->zoneId,
            'customer_id' => $customerId,
            'metadata' => $guestToken ? ['guest_token' => $guestToken] : null,
        ]);
    }

    /**
     * Moves the guest cart's lines into the customer's open cart, in one
     * transaction that holds both cart rows first (CartLock), the lower id
     * first, and reads both again once it holds them: an order or another
     * merge on either cart is waited for, holding nothing it needs.
     *
     *   - The guest cart was merged, adopted by someone else or ordered
     *     meanwhile: nothing moves.
     *   - The customer's cart was ordered meanwhile: the guest cart, as it
     *     is, becomes the customer's open cart.
     *   - Otherwise each line is added the way the storefront adds one
     *     (ChangeCartLines: the cart's adjustments written again and its
     *     delivery voided), clamped to the per-line limit and to the stock.
     *     The guest coupon follows when the customer's cart has none and it
     *     takes something off (ApplyCartCoupon). Only the lines that were
     *     copied leave the guest cart, which goes once it is empty.
     *
     * @return Cart The customer's open cart afterwards
     */
    private function absorb(Cart $source, Cart $target, User $user): Cart
    {
        return DB::transaction(function () use ($source, $target, $user): Cart {
            foreach ($source->id < $target->id ? [$source, $target] : [$target, $source] as $cart) {
                CartLock::hold($cart);
            }

            $guest = Cart::query()->find($source->id);
            $customer = Cart::query()->find($target->id);
            $customerOpen = $customer instanceof Cart && ! $customer->isCompleted() && (int) $customer->customer_id === $user->id;

            if (! $guest instanceof Cart || $guest->isCompleted() || ($guest->customer_id !== null && (int) $guest->customer_id !== $user->id)) {
                return $customerOpen ? $customer : ($this->findCustomer($user) ?? $this->createCart($user->id));
            }

            if (! $customerOpen) {
                $this->adopt($guest, $user);

                return $guest;
            }

            $lines = resolve(ChangeCartLines::class);
            $copied = [];

            foreach ($guest->lines()->with('purchasable')->get() as $line) {
                $purchasable = $line->purchasable;

                // A line with nothing left to buy is not carried over.
                if (! $purchasable instanceof Model || ! $purchasable instanceof Priceable || $this->copyLine($lines, $customer, $purchasable, (int) $line->quantity)) {
                    $copied[] = $line->id;
                }
            }

            $this->carryCoupon($guest, $customer);

            CartLine::query()->whereIn('id', $copied)->delete();

            if (! $guest->lines()->exists()) {
                $guest->addresses()->delete();
                $guest->delete();
            }

            return $customer->refresh();
        });
    }

    /**
     * Adds one guest line to the customer's cart, clamped to the per-line
     * limit and to the stock, so a merge never drops the whole line. False
     * when the copy failed: the guest line stays where it is.
     */
    private function copyLine(ChangeCartLines $lines, Cart $target, Model&Priceable $purchasable, int $quantity): bool
    {
        $existing = (int) $target->lines()
            ->where('purchasable_type', $purchasable->getMorphClass())
            ->where('purchasable_id', $purchasable->getKey())
            ->value('quantity');

        $quantity = min($quantity, self::MAX_LINE_QUANTITY - $existing);
        if ($quantity < 1) {
            return true;
        }

        try {
            $lines->add($target, $purchasable, $quantity);
        } catch (InsufficientStockException $e) {
            $room = $e->available - $existing;
            if ($room < 1) {
                return true;
            }

            try {
                $lines->add($target, $purchasable, min($quantity, $room));
            } catch (Throwable $retry) {
                report($retry);

                return false;
            }
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return true;
    }

    private function carryCoupon(Cart $guest, Cart $customer): void
    {
        if (blank($guest->coupon_code) || filled($customer->refresh()->coupon_code)) {
            return;
        }

        $discount = Discount::query()
            ->whereRaw('lower(code) = ?', [mb_strtolower(trim((string) $guest->coupon_code))])
            ->first();

        if (! $discount instanceof Discount) {
            return;
        }

        try {
            resolve(ApplyCartCoupon::class)->handle($customer, $discount);
        } catch (Throwable) {
            // Keep the customer's cart without the guest coupon.
        }
    }

    /**
     * The guest cart becomes the customer's: one statement.
     */
    private function adopt(Cart $guest, User $user): void
    {
        $guest->forceFill([
            'customer_id' => $user->id,
            'metadata' => $this->withoutGuestToken($guest->metadata),
        ])->save();
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     * @return array<string, mixed>|null
     */
    private function withoutGuestToken(mixed $metadata): ?array
    {
        $data = is_array($metadata) ? $metadata : [];
        unset($data['guest_token']);

        return $data === [] ? null : $data;
    }
}
